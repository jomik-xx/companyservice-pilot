<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\node\Entity\Node;
use Psr\Log\LoggerInterface;

final class MyShopMailImportCommands extends DrushCommands {

  private const MAX_EMAIL_FILE_BYTES = 2_000_000;
  private const MAX_STORED_HTML_CHARS = 200_000;
  private const CUR_SCAN_COOLDOWN_SECONDS = 3600;

  // Quality gate thresholds (tuned to reduce false quarantines while staying strict).
  private const MIN_USABLE_TEXT_CHARS = 650;
  private const MIN_USABLE_WORDS = 130;
  private const PRESS_STRUCTURE_MIN_WORDS = 110;

  // Routing thresholds to avoid defaulting to BOTH.
  private const ROUTE_FO_MIN = 3;
  private const ROUTE_NO_MIN = 3;
  private const ROUTE_BOTH_DELTA = 1;
  private const ROUTE_MIN_TOTAL = 2;

  private const POSITIVE_ARTICLE_KEYWORDS = [
    'press release', 'announces', 'launches', 'reports', 'results', 'quarter', 'acquisition',
    'partnership', 'introduces', 'new product', 'available', 'conference', 'event',
    'registration', 'media contact', 'study', 'findings', 'market', 'industry',
  ];

  private const HARD_NEGATIVE_SUBJECT_KEYWORDS = [
    'invoice', 'receipt', 'payment', 'order', 'account', 'password', 'verify',
    'subscription', 'newsletter digest', 'promotion', 'sale', 'coupon', 'spam',
    'autoreply', 'out of office', 'oof',
  ];

  private const BOILERPLATE_KEYWORDS = [
    'view in browser', 'unsubscribe', 'privacy', 'impressum', 'manage preferences',
    'do not reply', 'noreply', 'all rights reserved', 'copyright',
  ];

  private const FO_SIGNAL_KEYWORDS = [
    'earnings', 'quarter', 'results', 'partnership', 'acquisition', 'supply chain',
    'manufacturing', 'regulation', 'enterprise', 'b2b', 'industry', 'market share',
    'revenue', 'margin', 'investment', 'merger', 'compliance',
  ];

  private const NO_SIGNAL_KEYWORDS = [
    'consumer', 'lifestyle', 'auto', 'travel', 'home', 'health', 'entertainment',
    'family', 'shopping', 'hotel', 'tourism', 'fitness', 'recipe', 'beauty',
    'festival', 'music', 'movie', 'game',
  ];

  private EntityTypeManagerInterface $entityTypeManager;
  private LoggerInterface $drupalLogger;

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerFactory
  ) {
    parent::__construct();
    $this->entityTypeManager = $entityTypeManager;
    $this->drupalLogger = $loggerFactory->get('myshop_pipeline');
  }

  /**
   * Import Maildir emails into RAW items (last N days) with dedup + filtering.
   *
   * @command myshop:import-maildir
   * @option days Only import files newer than N days (default 14)
   * @option limit Max emails to import per run (default 50)
   * @option maildirs Comma-separated Maildir paths
   * @option scan-cur Force cur/ scan even if new/ has files (0/1, default 0)
   * @option cur-limit Max cur/ candidates per run after cutoff (default 300)
   * @aliases ms-mail-import
   */
  public function importMaildir(array $options = [
    'days' => 14,
    'limit' => 50,
    'maildirs' => '',
    'scan-cur' => 0,
    'cur-limit' => 300,
  ]): void {

    $days = (int) ($options['days'] ?? 14);
    $limit = (int) ($options['limit'] ?? 50);
    $forceCurScan = (int) ($options['scan-cur'] ?? 0) === 1;
    $curLimit = max(0, (int) ($options['cur-limit'] ?? 300));

    $maildirs = trim((string) ($options['maildirs'] ?? ''));
    if ($maildirs === '') {
      $maildirs = implode(',', [
        '/var/vmail/newsonline24.com/pr/Maildir',
        '/var/vmail/fairsonline.org/info/Maildir',
        '/var/vmail/companyservice24.com/info/Maildir',
      ]);
    }
    $paths = array_values(array_filter(array_map('trim', explode(',', $maildirs))));

    $cutoff = time() - ($days * 86400);

    $this->io()->title('MyShop Maildir Import');
    $this->io()->writeln(" days=$days limit=$limit");
    $this->io()->writeln(" maildirs=" . implode(', ', $paths));

    $storage = $this->entityTypeManager->getStorage('node');

    $maildirTelemetry = [];
    $pathMissingCount = 0;
    $scanTelemetry = [];
    $candidates = $this->collectMailCandidates($paths, $cutoff, $maildirTelemetry, $pathMissingCount, $forceCurScan, $curLimit, $scanTelemetry);

    foreach ($maildirTelemetry as $row) {
      $existsText = !empty($row['exists']) ? 'yes' : 'no';
      $newCount = (int) ($row['new_count'] ?? 0);
      $curCount = (int) ($row['cur_count'] ?? 0);
      $newestMtime = (string) ($row['newest_mtime'] ?? 'n/a');
      $newestCurMtime = (string) ($row['newest_cur_mtime'] ?? 'n/a');
      $pathText = (string) ($row['maildir'] ?? '');
      $this->io()->writeln(" [notice] maildir_telemetry path={$pathText} exists={$existsText} new_count={$newCount} cur_count={$curCount} newest_mtime={$newestMtime} newest_cur_mtime={$newestCurMtime}");
    }

    $imported = 0;
    $imported_usable = 0;
    $imported_quarantined = 0;
    $skipped_old = 0;
    $skipped_dup = 0;
    $skipped_empty = 0;
    $skipped_large_email = 0;
    $skipped_non_article = 0;
    $scanned = 0;
    $scannedNew = 0;
    $scannedCur = 0;

    $usableByTarget = [
      'fo' => 0,
      'no' => 0,
      'both' => 0,
      'ignore' => 0,
    ];

    $skipReasonCounts = [];
    $quarantineReasonCounts = [];
    $topSkippedSenders = [];
    $topSkippedSubjects = [];
    $qualityFailExamples = [];

    foreach ($candidates as $candidate) {
      if ($imported >= $limit) {
        break;
      }

      $scanned++;
      $source = (string) ($candidate['source'] ?? '');
      if ($source === 'new') {
        $scannedNew++;
      }
      elseif ($source === 'cur') {
        $scannedCur++;
      }

      $mtime = (int) ($candidate['mtime'] ?? 0);
      if ($mtime < $cutoff) {
        $skipped_old++;
        $this->incrementReason($skipReasonCounts, 'old_by_days');
        continue;
      }

      $path = (string) ($candidate['path'] ?? '');
      $mailbox = (string) ($candidate['mailbox'] ?? 'unknown');

      $filesize = @filesize($path);
      if (!is_int($filesize) || $filesize <= 0) {
        $skipped_empty++;
        $this->incrementReason($skipReasonCounts, 'empty_file');
        continue;
      }
      if ($filesize > self::MAX_EMAIL_FILE_BYTES) {
        $skipped_large_email++;
        $this->incrementReason($skipReasonCounts, 'email_too_large');
        continue;
      }

      $raw = @file_get_contents($path);
      if ($raw === FALSE || trim($raw) === '') {
        $skipped_empty++;
        $this->incrementReason($skipReasonCounts, 'empty_raw');
        continue;
      }

      [$headers, $body] = $this->splitHeadersBody($raw);
      $h = $this->parseHeaders($headers);

      $msgid = $this->pickHeader($h, 'message-id');
      $subject = $this->decodeHeader($this->pickHeader($h, 'subject'));
      $from = $this->decodeHeader($this->pickHeader($h, 'from'));
      $date = $this->decodeHeader($this->pickHeader($h, 'date'));
      $fromEmail = $this->extractEmail($from);

      $html = $this->extractHtmlBody($h, $body);
      $text = trim($this->extractTextBody($h, $body));

      if (trim($html) === '' && $text !== '') {
        $html = '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
      }
      if (trim($html) === '') {
        $skipped_empty++;
        $this->incrementReason($skipReasonCounts, 'no_html_or_text');
        continue;
      }

      $plainText = $this->buildCleanText($html, $text);
      if ($plainText === '') {
        $skipped_empty++;
        $this->incrementReason($skipReasonCounts, 'no_usable_text');
        continue;
      }

      $subjectNorm = $this->normalizeSubject($subject);
      $dedupeKey = $this->buildDedupeKey($msgid, $subjectNorm, $date, $plainText);

      $dupReason = $this->findDupReason($storage, $msgid, $dedupeKey);
      if ($dupReason !== NULL) {
        $skipped_dup++;
        $this->incrementReason($skipReasonCounts, $dupReason);
        continue;
      }

      $quality = $this->evaluateQualityGate($subjectNorm, $plainText, $text !== '' ? $text : strip_tags($html));

      if (($quality['decision'] ?? '') === 'skip') {
        $skipped_non_article++;
        $reason = (string) ($quality['reason'] ?? 'non_article');
        $this->incrementReason($skipReasonCounts, $reason);
        $this->incrementReason($topSkippedSenders, $fromEmail !== '' ? $fromEmail : '(unknown)');
        $this->incrementReason($topSkippedSubjects, $subjectNorm !== '' ? mb_substr($subjectNorm, 0, 120) : '(no-subject)');
        continue;
      }

      $routing = $this->decideRoute($subjectNorm, $plainText, $quality);
      $route = (string) ($routing['route'] ?? 'both');
      $routingReason = (string) ($routing['reason'] ?? 'route=both;reason=default');

      $quarantineReasons = [];
      if (($quality['decision'] ?? '') === 'quarantine') {
        $qReason = (string) ($quality['reason'] ?? 'quality_gate_fail');
        $quarantineReasons[] = $qReason;
        if ($qReason === 'quality_gate_fail' && count($qualityFailExamples) < 5) {
          $qualityFailExamples[] = [
            'subject' => mb_substr($subjectNorm !== '' ? $subjectNorm : '(no-subject)', 0, 120),
            'evidence' => (string) ($quality['evidence'] ?? ''),
            'sender' => $fromEmail,
          ];
        }
      }

      $isQuarantined = !empty($quarantineReasons);
      $title = $subject !== '' ? $subject : 'Imported email';
      $htmlForStore = $this->clampHtmlForStorage($html, self::MAX_STORED_HTML_CHARS);

      $node = Node::create([
        'type' => 'raw_item',
        'title' => $title,
        'status' => 1,
      ]);

      if ($node->hasField('field_source_type')) {
        $node->set('field_source_type', 'email');
      }
      if ($node->hasField('field_source_mailbox')) {
        $node->set('field_source_mailbox', $mailbox);
      }
      if ($node->hasField('field_source_email_subject')) {
        $node->set('field_source_email_subject', $subject);
      }
      if ($node->hasField('field_source_email_message_id')) {
        $node->set('field_source_email_message_id', $msgid);
      }
      if ($node->hasField('field_source_fingerprint')) {
        $node->set('field_source_fingerprint', $dedupeKey);
      }
      if ($node->hasField('field_dedupe_hash')) {
        $node->set('field_dedupe_hash', $dedupeKey);
      }
      if ($node->hasField('field_original_title')) {
        $node->set('field_original_title', $title);
      }
      if ($node->hasField('field_original_html')) {
        $node->set('field_original_html', $htmlForStore);
      }
      if ($node->hasField('field_ai_target')) {
        // Keep route decision visible even for quarantined items.
        $node->set('field_ai_target', $route);
      }
      if ($node->hasField('field_routing_reason')) {
        $reasonText = $routingReason . ';quality=' . ($quality['reason'] ?? 'ok') . ';chars=' . mb_strlen($plainText);
        $node->set('field_routing_reason', $reasonText);
      }

      $node->save();
      $imported++;

      if ($isQuarantined) {
        $imported_quarantined++;
        foreach ($quarantineReasons as $reason) {
          $this->incrementReason($quarantineReasonCounts, $reason);
        }
      }
      else {
        $imported_usable++;
        if (!isset($usableByTarget[$route])) {
          $usableByTarget[$route] = 0;
        }
        $usableByTarget[$route]++;
      }

      $this->drupalLogger->notice("Imported RAW {$node->id()} mailbox={$mailbox} route={$route} quality=" . ($quality['reason'] ?? 'unknown') . " subject=\"{$title}\" msgid=\"{$msgid}\"");
      $this->io()->writeln(" [notice] Imported RAW {$node->id()} mailbox={$mailbox} route={$route} quality=" . ($quality['reason'] ?? 'unknown') . " subject=\"{$title}\"");
    }

    $quarantineRate = $imported > 0 ? round(($imported_quarantined / $imported) * 100, 2) : 0.0;
    $usableTargetSum = (int) array_sum($usableByTarget);

    $consistencyImported = $imported === ($imported_usable + $imported_quarantined);
    $consistencyUsable = $imported_usable === $usableTargetSum;

    $usableByTargetLine = 'fo=' . (int) ($usableByTarget['fo'] ?? 0)
      . ' no=' . (int) ($usableByTarget['no'] ?? 0)
      . ' both=' . (int) ($usableByTarget['both'] ?? 0)
      . ' ignore=' . (int) ($usableByTarget['ignore'] ?? 0)
      . ' sum=' . $usableTargetSum;

    $candidatesCurTotal = (int) ($scanTelemetry['candidates_cur_total'] ?? 0);
    $candidatesCurUsed = (int) ($scanTelemetry['candidates_cur_used'] ?? 0);
    $curScanEnabled = (int) ($scanTelemetry['cur_scan_enabled'] ?? 0);
    $cooldownMinutes = (int) ($scanTelemetry['cooldown_minutes'] ?? 60);
    $curScanLastTs = (int) ($scanTelemetry['cur_scan_last_ts'] ?? 0);
    $curScanNextAllowedInS = (int) ($scanTelemetry['cur_scan_next_allowed_in_s'] ?? 0);
    $ingestReason = (string) ($scanTelemetry['ingest_reason'] ?? 'cur_scan_enabled');
    $summary = "import-maildir summary: imported={$imported} usable={$imported_usable} quarantined={$imported_quarantined} quarantine_rate_pct={$quarantineRate} scanned={$scanned} scanned_new={$scannedNew} scanned_cur={$scannedCur} candidates_cur_total={$candidatesCurTotal} candidates_cur_used={$candidatesCurUsed} cur_scan_enabled={$curScanEnabled} cooldown_minutes={$cooldownMinutes} cur_scan_last_ts={$curScanLastTs} cur_scan_next_allowed_in_s={$curScanNextAllowedInS} ingest_reason={$ingestReason} skipped_old={$skipped_old} skipped_dup={$skipped_dup} skipped_empty={$skipped_empty} skipped_large_email={$skipped_large_email} skipped_non_article={$skipped_non_article}";

    $skipTop = $this->formatTopReasons($skipReasonCounts, 10);
    $quarantineTop = $this->formatTopReasons($quarantineReasonCounts, 10);
    $sendersTop = $this->formatTopReasons($topSkippedSenders, 5);
    $subjectsTop = $this->formatTopReasons($topSkippedSubjects, 5);

    $consistencyLine = 'consistency imported_eq=' . ($consistencyImported ? '1' : '0')
      . ' usable_eq=' . ($consistencyUsable ? '1' : '0')
      . ' calc_imported=' . ($imported_usable + $imported_quarantined)
      . ' calc_usable=' . $usableTargetSum;

    $qualityExamplesLine = '(none)';
    if (!empty($qualityFailExamples)) {
      $chunks = [];
      foreach ($qualityFailExamples as $example) {
        $chunks[] = 'subject="' . ($example['subject'] ?? '') . '" sender=' . ($example['sender'] ?? '') . ' ' . ($example['evidence'] ?? '');
      }
      $qualityExamplesLine = implode(' | ', $chunks);
    }

    $this->drupalLogger->notice($summary);
    $this->drupalLogger->notice('import-maildir ' . $consistencyLine);
    $this->drupalLogger->notice('import-maildir usable_by_target ' . $usableByTargetLine);
    $this->drupalLogger->notice('import-maildir skip_reason_counts top=' . $skipTop);
    $this->drupalLogger->notice('import-maildir quarantine_reason_counts top=' . $quarantineTop);
    $this->drupalLogger->notice('import-maildir top_senders_skipped top=' . $sendersTop);
    $this->drupalLogger->notice('import-maildir top_subjects_skipped top=' . $subjectsTop);
    $this->drupalLogger->notice('import-maildir quality_fail_examples ' . $qualityExamplesLine);

    $this->io()->writeln(' [notice] ' . $consistencyLine);
    $this->io()->writeln(' [notice] usable_by_target ' . $usableByTargetLine);
    $this->io()->writeln(' [notice] skip_reason_counts top=' . $skipTop);
    $this->io()->writeln(' [notice] quarantine_reason_counts top=' . $quarantineTop);
    $this->io()->writeln(' [notice] top_senders_skipped top=' . $sendersTop);
    $this->io()->writeln(' [notice] top_subjects_skipped top=' . $subjectsTop);
    $this->io()->writeln(' [notice] quality_fail_examples ' . $qualityExamplesLine);
    $this->io()->writeln(' [notice] ingest_reason=' . $ingestReason);
    $this->io()->success($summary);

    $this->writeRunStatsJson([
      'ts' => date('c'),
      'summary' => [
        'imported' => $imported,
        'usable' => $imported_usable,
        'quarantined' => $imported_quarantined,
        'quarantine_rate_pct' => $quarantineRate,
        'scanned' => $scanned,
        'scanned_new' => $scannedNew,
        'scanned_cur' => $scannedCur,
        'candidates_cur_total' => $candidatesCurTotal,
        'candidates_cur_used' => $candidatesCurUsed,
        'cur_scan_enabled' => $curScanEnabled,
        'cooldown_minutes' => $cooldownMinutes,
        'cur_scan_last_ts' => $curScanLastTs,
        'cur_scan_next_allowed_in_s' => $curScanNextAllowedInS,
        'ingest_reason' => $ingestReason,
        'skipped_old' => $skipped_old,
        'skipped_dup' => $skipped_dup,
        'skipped_empty' => $skipped_empty,
        'skipped_large_email' => $skipped_large_email,
        'skipped_non_article' => $skipped_non_article,
      ],
      'consistency' => [
        'imported_eq' => $consistencyImported,
        'usable_eq' => $consistencyUsable,
      ],
      'usable_by_target' => $usableByTarget,
      'skip_reason_counts' => $skipReasonCounts,
      'quarantine_reason_counts' => $quarantineReasonCounts,
      'top_senders_skipped' => $topSkippedSenders,
      'top_subjects_skipped' => $topSkippedSubjects,
      'quality_fail_examples' => $qualityFailExamples,
      'ingest_reason' => $ingestReason,
      'maildir_telemetry' => $maildirTelemetry,
      'scan_telemetry' => $scanTelemetry,
      'path_missing_count' => $pathMissingCount,
    ]);
  }

  private function collectMailCandidates(array $maildirs, int $cutoff, array &$telemetry = [], int &$pathMissingCount = 0, bool $forceCurScan = FALSE, int $curLimit = 300, array &$scanTelemetry = []): array {
    $newItems = [];
    $curItems = [];
    $telemetry = [];
    $pathMissingCount = 0;
    $scanTelemetry = [];
    $totalNewCount = 0;

    foreach ($maildirs as $maildir) {
      $maildir = rtrim($maildir, '/');
      $newDir = $maildir . '/new';
      $curDir = $maildir . '/cur';
      $mailbox = $this->mailboxLabelFromPath($maildir);

      if (!is_dir($maildir) || (!is_dir($newDir) && !is_dir($curDir))) {
        $pathMissingCount++;
        $telemetry[] = [
          'maildir' => $maildir,
          'mailbox' => $mailbox,
          'exists' => FALSE,
          'new_count' => 0,
          'cur_count' => 0,
          'newest_mtime' => 'n/a',
          'newest_cur_mtime' => 'n/a',
        ];
        continue;
      }

      $newCount = 0;
      $curCount = 0;
      $newestNew = 0;
      $newestCur = 0;

      if (is_dir($newDir)) {
        $it = new \FilesystemIterator($newDir, \FilesystemIterator::SKIP_DOTS);
        foreach ($it as $fileinfo) {
          if (!$fileinfo->isFile()) {
            continue;
          }
          $mtime = (int) $fileinfo->getMTime();
          $newCount++;
          if ($mtime > $newestNew) {
            $newestNew = $mtime;
          }
          $newItems[] = [
            'path' => $fileinfo->getPathname(),
            'mtime' => $mtime,
            'mailbox' => $mailbox,
            'source' => 'new',
          ];
        }
      }

      if (is_dir($curDir)) {
        $it = new \FilesystemIterator($curDir, \FilesystemIterator::SKIP_DOTS);
        foreach ($it as $fileinfo) {
          if (!$fileinfo->isFile()) {
            continue;
          }
          $mtime = (int) $fileinfo->getMTime();
          $curCount++;
          if ($mtime > $newestCur) {
            $newestCur = $mtime;
          }
          if ($mtime < $cutoff) {
            continue;
          }
          $curItems[] = [
            'path' => $fileinfo->getPathname(),
            'mtime' => $mtime,
            'mailbox' => $mailbox,
            'source' => 'cur',
          ];
        }
      }

      $totalNewCount += $newCount;

      $telemetry[] = [
        'maildir' => $maildir,
        'mailbox' => $mailbox,
        'exists' => TRUE,
        'new_count' => $newCount,
        'cur_count' => $curCount,
        'newest_mtime' => $newestNew > 0 ? gmdate('c', $newestNew) : 'n/a',
        'newest_cur_mtime' => $newestCur > 0 ? gmdate('c', $newestCur) : 'n/a',
      ];
    }

    usort($newItems, static function(array $a, array $b): int {
      $cmp = ((int) $b['mtime']) <=> ((int) $a['mtime']);
      if ($cmp !== 0) {
        return $cmp;
      }
      return strcmp((string) $a['path'], (string) $b['path']);
    });

    usort($curItems, static function(array $a, array $b): int {
      $cmp = ((int) $b['mtime']) <=> ((int) $a['mtime']);
      if ($cmp !== 0) {
        return $cmp;
      }
      return strcmp((string) $a['path'], (string) $b['path']);
    });

    $cooldownSeconds = self::CUR_SCAN_COOLDOWN_SECONDS;
    $cooldownMinutes = (int) floor($cooldownSeconds / 60);
    $state = \Drupal::state();
    $lastTs = (int) $state->get('myshop_maildir_cur_scan_last_ts', 0);
    $now = time();
    $nextAllowedTs = $lastTs > 0 ? ($lastTs + $cooldownSeconds) : 0;
    $nextAllowedInS = $nextAllowedTs > $now ? ($nextAllowedTs - $now) : 0;

    $curScanEnabled = FALSE;
    $ingestReason = 'new_present';

    if ($forceCurScan) {
      $curScanEnabled = TRUE;
      $ingestReason = 'cur_scan_enabled';
      if ($totalNewCount === 0) {
        $state->set('myshop_maildir_cur_scan_last_ts', $now);
        $lastTs = $now;
        $nextAllowedTs = $now + $cooldownSeconds;
        $nextAllowedInS = $cooldownSeconds;
      }
    }
    elseif ($totalNewCount > 0) {
      $curScanEnabled = FALSE;
      $ingestReason = 'new_present';
    }
    elseif ($nextAllowedInS > 0) {
      $curScanEnabled = FALSE;
      $ingestReason = 'cur_scan_cooldown_skip';
    }
    else {
      $curScanEnabled = TRUE;
      $ingestReason = 'cur_scan_enabled';
      $state->set('myshop_maildir_cur_scan_last_ts', $now);
      $lastTs = $now;
      $nextAllowedTs = $now + $cooldownSeconds;
      $nextAllowedInS = $cooldownSeconds;
    }

    $candidatesCurTotal = count($curItems);
    $selectedCurItems = [];

    if ($curScanEnabled) {
      if ($curLimit > 0) {
        $selectedCurItems = array_slice($curItems, 0, $curLimit);
      }
      else {
        $selectedCurItems = $curItems;
      }
    }

    $items = array_merge($newItems, $selectedCurItems);
    usort($items, static function(array $a, array $b): int {
      $cmp = ((int) $b['mtime']) <=> ((int) $a['mtime']);
      if ($cmp !== 0) {
        return $cmp;
      }
      return strcmp((string) $a['path'], (string) $b['path']);
    });

    $scanTelemetry = [
      'force_cur_scan' => $forceCurScan ? 1 : 0,
      'cur_scan_enabled' => $curScanEnabled ? 1 : 0,
      'cur_limit' => $curLimit,
      'cooldown_minutes' => $cooldownMinutes,
      'cur_scan_last_ts' => $lastTs,
      'cur_scan_next_allowed_ts' => $nextAllowedTs,
      'cur_scan_next_allowed_in_s' => $nextAllowedInS,
      'ingest_reason' => $ingestReason,
      'new_count_total' => $totalNewCount,
      'candidates_new_total' => count($newItems),
      'candidates_cur_total' => $candidatesCurTotal,
      'candidates_cur_used' => count($selectedCurItems),
    ];

    return $items;
  }

  private function buildCleanText(string $html, string $textFallback): string {
    $base = $textFallback !== '' ? $textFallback : strip_tags($html);
    $base = html_entity_decode($base, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $base = str_replace(["\r\n", "\r"], "\n", $base);
    $base = preg_replace('/\n{3,}/', "\n\n", $base) ?? $base;
    $base = preg_replace('/[\t ]+/', ' ', $base) ?? $base;
    return trim($base);
  }

  private function evaluateQualityGate(string $subjectNorm, string $plainText, string $structureText): array {
    $chars = mb_strlen($plainText);
    $words = $this->countWords($plainText);
    $paragraphs = $this->countParagraphs($structureText);
    $sentences = $this->countSentences($plainText);

    $lowerSubject = mb_strtolower($subjectNorm);
    $lowerText = mb_strtolower($plainText);

    $negativeHits = $this->countKeywordHits($lowerSubject, self::HARD_NEGATIVE_SUBJECT_KEYWORDS);
    if ($negativeHits > 0) {
      return [
        'decision' => 'skip',
        'reason' => 'non_article_subject_hard',
        'evidence' => "chars={$chars};words={$words};negative_hits={$negativeHits}",
      ];
    }

    $boilerHits = $this->countKeywordHits($lowerText, self::BOILERPLATE_KEYWORDS);
    if ($this->looksBoilerplateHeavy($plainText)) {
      return [
        'decision' => 'skip',
        'reason' => 'boilerplate_footer_heavy',
        'evidence' => "chars={$chars};words={$words};boiler_hits={$boilerHits}",
      ];
    }

    $positiveHits = $this->countKeywordHits($lowerSubject . ' ' . $lowerText, self::POSITIVE_ARTICLE_KEYWORDS);

    $criteria = 0;
    if ($chars >= self::MIN_USABLE_TEXT_CHARS || $words >= self::MIN_USABLE_WORDS) {
      $criteria++;
    }
    if ($paragraphs >= 2 || $sentences >= 4) {
      $criteria++;
    }
    if ($positiveHits >= 1) {
      $criteria++;
    }

    $looksPressStructure = $this->looksLikePressStructure($plainText, $subjectNorm);
    if ($looksPressStructure && $positiveHits >= 1 && $words >= self::PRESS_STRUCTURE_MIN_WORDS) {
      return [
        'decision' => 'usable',
        'reason' => 'quality_press_structure',
        'evidence' => "chars={$chars};words={$words};paragraphs={$paragraphs};positive_hits={$positiveHits}",
      ];
    }

    if ($criteria >= 2 && $positiveHits >= 1) {
      return [
        'decision' => 'usable',
        'reason' => 'quality_pass',
        'evidence' => "chars={$chars};words={$words};paragraphs={$paragraphs};sentences={$sentences};positive_hits={$positiveHits}",
      ];
    }

    return [
      'decision' => 'quarantine',
      'reason' => 'quality_gate_fail',
      'evidence' => "chars={$chars};words={$words};paragraphs={$paragraphs};sentences={$sentences};positive_hits={$positiveHits};negative_hits={$negativeHits};boiler_hits={$boilerHits}",
    ];
  }

  private function decideRoute(string $subjectNorm, string $plainText, array $quality): array {
    $subjectLower = mb_strtolower($subjectNorm);
    $textLower = mb_strtolower($plainText);

    $fo = $this->countKeywordHits($subjectLower . ' ' . $textLower, self::FO_SIGNAL_KEYWORDS);
    $no = $this->countKeywordHits($subjectLower . ' ' . $textLower, self::NO_SIGNAL_KEYWORDS);

    // Weight subject hits to avoid weak body noise dominating.
    $fo += $this->countKeywordHits($subjectLower, self::FO_SIGNAL_KEYWORDS);
    $no += $this->countKeywordHits($subjectLower, self::NO_SIGNAL_KEYWORDS);

    $total = $fo + $no;

    if (($quality['decision'] ?? '') !== 'usable') {
      return [
        'route' => 'ignore',
        'reason' => 'route=ignore;reason=non_usable_quality;fo=' . $fo . ';no=' . $no . ';total=' . $total,
      ];
    }

    if ($total < self::ROUTE_MIN_TOTAL) {
      return [
        'route' => 'ignore',
        'reason' => 'route=ignore;reason=low_signal;fo=' . $fo . ';no=' . $no . ';total=' . $total,
      ];
    }

    if (
      $fo >= self::ROUTE_FO_MIN
      && $no >= self::ROUTE_NO_MIN
      && abs($fo - $no) <= self::ROUTE_BOTH_DELTA
    ) {
      return [
        'route' => 'both',
        'reason' => 'route=both;reason=balanced_high_scores;fo=' . $fo . ';no=' . $no . ';total=' . $total,
      ];
    }

    if ($fo > $no) {
      return [
        'route' => 'fo',
        'reason' => 'route=fo;reason=score_gt;fo=' . $fo . ';no=' . $no . ';total=' . $total,
      ];
    }

    if ($no > $fo) {
      return [
        'route' => 'no',
        'reason' => 'route=no;reason=score_gt;fo=' . $fo . ';no=' . $no . ';total=' . $total,
      ];
    }

    return [
      'route' => 'both',
      'reason' => 'route=both;reason=score_tie;fo=' . $fo . ';no=' . $no . ';total=' . $total,
    ];
  }

  private function looksLikePressStructure(string $plainText, string $subjectNorm): bool {
    $lowerText = mb_strtolower($plainText);
    $lowerSubject = mb_strtolower($subjectNorm);

    $hasDateline = (bool) preg_match('/\b([a-zäöüß\- ]+),\s*\d{1,2}\.?\s*[a-zäöüß]+\s*\d{4}\b/iu', $plainText);
    $hasContact = strpos($lowerText, 'media contact') !== FALSE || strpos($lowerText, 'press contact') !== FALSE;
    $hasReleaseWord = strpos($lowerSubject, 'press') !== FALSE || strpos($lowerSubject, 'presse') !== FALSE || strpos($lowerText, 'press release') !== FALSE;

    return $hasDateline || $hasContact || $hasReleaseWord;
  }

  private function buildDedupeKey(string $msgid, string $subjectNorm, string $date, string $normalizedText): string {
    if ($msgid !== '') {
      return 'mid:' . hash('sha256', strtolower(trim($msgid)));
    }
    $bodyHash = hash('sha256', mb_substr($normalizedText, 0, 16000));
    return 'fallback:' . hash('sha256', $subjectNorm . '|' . $date . '|' . $bodyHash);
  }

  private function findDupReason($storage, string $msgid, string $dedupeKey): ?string {
    if ($msgid !== '') {
      $existsByMsgid = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'raw_item')
        ->condition('field_source_email_message_id', $msgid)
        ->range(0, 1)
        ->execute();
      if (!empty($existsByMsgid)) {
        return 'dup_by_message_id';
      }
    }

    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'raw_item')
      ->range(0, 1);

    $or = $query->orConditionGroup()
      ->condition('field_source_fingerprint', $dedupeKey)
      ->condition('field_dedupe_hash', $dedupeKey);

    $existsByFingerprint = $query->condition($or)->execute();
    if (!empty($existsByFingerprint)) {
      return 'dup_by_fingerprint';
    }

    return NULL;
  }

  private function countKeywordHits(string $haystack, array $keywords): int {
    $hits = 0;
    foreach ($keywords as $keyword) {
      if (strpos($haystack, $keyword) !== FALSE) {
        $hits++;
      }
    }
    return $hits;
  }

  private function looksBoilerplateHeavy(string $plainText): bool {
    $lower = mb_strtolower($plainText);
    $boilerHits = $this->countKeywordHits($lower, self::BOILERPLATE_KEYWORDS);
    $wordCount = $this->countWords($plainText);
    return $boilerHits >= 3 && $wordCount < 260;
  }

  private function countWords(string $text): int {
    $normalized = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text) ?? $text;
    $normalized = preg_replace('/\s+/', ' ', trim($normalized)) ?? $normalized;
    if ($normalized === '') {
      return 0;
    }
    return count(explode(' ', $normalized));
  }

  private function countParagraphs(string $text): int {
    $normalized = str_replace(["\r\n", "\r"], "\n", $text);
    $parts = preg_split('/\n\s*\n/', $normalized) ?: [];
    $parts = array_filter(array_map('trim', $parts), static fn(string $v): bool => $v !== '');
    return count($parts);
  }

  private function countSentences(string $text): int {
    preg_match_all('/[.!?]+/u', $text, $m);
    return count($m[0] ?? []);
  }

  private function incrementReason(array &$map, string $reason): void {
    $map[$reason] = (int) ($map[$reason] ?? 0) + 1;
  }

  private function formatTopReasons(array $map, int $limit): string {
    if (empty($map)) {
      return '(none)';
    }
    arsort($map);
    $out = [];
    $i = 0;
    foreach ($map as $k => $v) {
      $out[] = $k . ':' . $v;
      $i++;
      if ($i >= $limit) {
        break;
      }
    }
    return implode(', ', $out);
  }

  private function clampHtmlForStorage(string $html, int $maxChars): string {
    $html = str_replace("\0", '', $html);
    if (mb_strlen($html) <= $maxChars) {
      return $html;
    }
    return mb_substr($html, 0, $maxChars) . "\n<!-- TRIMMED_FOR_STORAGE -->";
  }

  private function resolveStatsFilePath(): string {
    $preferredDir = '/var/log/myshop';
    if (is_dir($preferredDir) && is_writable($preferredDir)) {
      return $preferredDir . '/import-maildir-last.json';
    }
    $fallbackDir = '/tmp/myshop';
    if (!is_dir($fallbackDir)) {
      @mkdir($fallbackDir, 0775, TRUE);
    }
    return $fallbackDir . '/import-maildir-last.json';
  }

  private function writeRunStatsJson(array $payload): void {
    $path = $this->resolveStatsFilePath();
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) {
      return;
    }
    @file_put_contents($path, $json . "\n", LOCK_EX);
  }

  private function splitHeadersBody(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    if ($pos === FALSE) {
      return [$raw, ''];
    }
    return [substr($raw, 0, $pos), substr($raw, $pos + 2)];
  }

  private function parseHeaders(string $headers): array {
    $lines = preg_split("/\n/", $headers) ?: [];
    $out = [];
    $current = '';
    foreach ($lines as $line) {
      if ($line === '') {
        continue;
      }
      if (preg_match('/^\s+/', $line) && $current !== '') {
        $out[$current] .= ' ' . trim($line);
        continue;
      }
      if (strpos($line, ':') !== FALSE) {
        [$k, $v] = explode(':', $line, 2);
        $current = strtolower(trim($k));
        $out[$current] = trim($v);
      }
    }
    return $out;
  }

  private function pickHeader(array $h, string $key): string {
    return isset($h[$key]) ? trim((string) $h[$key]) : '';
  }

  private function decodeHeader(string $v): string {
    $v = trim($v);
    if ($v === '') {
      return '';
    }
    if (function_exists('iconv_mime_decode')) {
      $decoded = @iconv_mime_decode($v, 0, 'UTF-8');
      if (is_string($decoded) && $decoded !== '') {
        $v = $decoded;
      }
    }
    $v = preg_replace('/\s+/', ' ', $v) ?? $v;
    return trim($v);
  }

  private function extractEmail(string $from): string {
    if (preg_match('/<([^>]+)>/', $from, $m)) {
      return strtolower(trim($m[1]));
    }
    return strtolower(trim($from));
  }

  private function normalizeSubject(string $s): string {
    $s = trim($s);
    $s = preg_replace('/^(re|fwd|fw)\s*:\s*/i', '', $s) ?? $s;
    $s = strtolower($s);
    return $this->normalizeText($s);
  }

  private function normalizeText(string $s): string {
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return trim($s);
  }

  private function mailboxLabelFromPath(string $maildir): string {
    $p = preg_replace('#^/var/vmail/#', '', rtrim($maildir, '/')) ?? $maildir;
    $p = preg_replace('#/Maildir$#', '', $p) ?? $p;
    return $p;
  }

  private function extractHtmlBody(array $h, string $body): string {
    $ct = strtolower($this->pickHeader($h, 'content-type'));
    if (strpos($ct, 'text/html') !== FALSE && strpos($ct, 'multipart/') === FALSE) {
      return trim($body);
    }
    if (preg_match('/boundary="?([^";]+)"?/i', $ct, $m)) {
      $boundary = $m[1];
      $parts = preg_split('/--' . preg_quote($boundary, '/') . '/', $body) ?: [];
      foreach ($parts as $p) {
        if (stripos($p, 'content-type: text/html') !== FALSE) {
          [, $pb] = $this->splitHeadersBody(trim($p));
          return trim($pb);
        }
      }
    }
    return '';
  }

  private function extractTextBody(array $h, string $body): string {
    $ct = strtolower($this->pickHeader($h, 'content-type'));
    if (strpos($ct, 'text/plain') !== FALSE && strpos($ct, 'multipart/') === FALSE) {
      return trim($body);
    }
    if (preg_match('/boundary="?([^";]+)"?/i', $ct, $m)) {
      $boundary = $m[1];
      $parts = preg_split('/--' . preg_quote($boundary, '/') . '/', $body) ?: [];
      foreach ($parts as $p) {
        if (stripos($p, 'content-type: text/plain') !== FALSE) {
          [, $pb] = $this->splitHeadersBody(trim($p));
          return trim($pb);
        }
      }
    }
    return '';
  }

}
