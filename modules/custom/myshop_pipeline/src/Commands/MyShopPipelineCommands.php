<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\node\Entity\Node;
use Drupal\media\Entity\Media;
use Drupal\file\Entity\File;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Drush commands for MyShop pipeline: promote RAW -> READY, generate, dispatch.
 */
final class MyShopPipelineCommands extends DrushCommands {

  private const WORD_LIMITS = [
    'no' => ['min' => 550, 'max' => 900],
    'fo' => ['min' => 500, 'max' => 1200],
  ];
  private const TRANSIENT_MAX_RETRIES = 4;
  private const TRANSIENT_BACKOFF_BASE_MIN = 10;

  protected EntityTypeManagerInterface $entityTypeManager;

  /** Drupal logger channel (do NOT overwrite Drush logger). */
  private LoggerInterface $drupalLogger;

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct();
    $this->entityTypeManager = $entityTypeManager;
    $this->drupalLogger = $loggerFactory->get('myshop_pipeline');
  }

  // ---------------------------------------------------------------------------
  // INTERNAL HELPERS (STABILITY GUARDS)
  // ---------------------------------------------------------------------------

  /**
   * Get per-target word limits (Ruleset B).
   */
  private function getWordLimits(bool $isNo): array {
    return $isNo ? self::WORD_LIMITS['no'] : self::WORD_LIMITS['fo'];
  }

  /**
   * Dynamic wordcount limits based on source depth.
   */
  private function getDynamicWordLimits(bool $isFo, int $sourceWords): array {
    if ($sourceWords < 200) {
      return ['min' => 350, 'max' => 550];
    }
    if ($sourceWords < 450) {
      return ['min' => 450, 'max' => 700];
    }
    return ['min' => 550, 'max' => 900];
  }

  /**
   * Checks whether source has enough substance for generation.
   */
  private function assessSourceSubstance(bool $isFo, string $sourceHtml): array {
    $sourceWords = str_word_count(trim(strip_tags($sourceHtml)));
    $cleanedChars = strlen(trim(preg_replace('/\s+/', ' ', strip_tags($sourceHtml)) ?? ''));

    $minWords = $isFo ? 220 : 180;
    $minChars = $isFo ? 1400 : 1100;
    $ok = ($sourceWords >= $minWords) && ($cleanedChars >= $minChars);

    return [
      'ok' => $ok,
      'source_words' => $sourceWords,
      'cleaned_chars' => $cleanedChars,
      'min_words' => $minWords,
      'min_chars' => $minChars,
    ];
  }

  /**
   * Returns preferred editor uid from env; fallback to 1.
   */
  private function getPreferredEditorUid(): int {
    $uid = (int) (getenv('MYSHOP_EDITOR_UID') ?: 0);
    if ($uid > 0) {
      return $uid;
    }
    return 1;
  }

  /**
   * Editorial style profile instructions for freedom-first generation.
   */
  private function getStyleProfileInstructions(bool $isFo): string {
    $root = \Drupal::root();
    $profilePath = $root . '/ops/prompts/' . ($isFo ? 'FO_B2B_prompt.extracted.txt' : 'NO_B2C_prompt.extracted.txt');
    $title = $isFo ? 'FO STYLE PROFILE:' : 'NO STYLE PROFILE:';
    $sectionHeader = $isFo ? '2) Editorial voice (B2B):' : '2) Editorial voice (B2C):';
    $sectionStop = '3) SEO guidelines:';

    if (is_readable($profilePath)) {
      $raw = (string) file_get_contents($profilePath);
      $section = $this->extractPromptSection($raw, $sectionHeader, $sectionStop);
      if ($section !== '') {
        return $title . "\n" . $section;
      }
    }

    // Fallback profile if extracted prompt files are unavailable.
    return $isFo
      ? implode("\n", [
        $title,
        "- Professional, analytical, and industry-aware.",
        "- Emphasize ROI, operations, workflow, and market context.",
        "- Keep claims source-grounded and avoid promotional phrasing.",
      ])
      : implode("\n", [
        $title,
        "- Friendly, relatable, and consumer-focused.",
        "- Prioritize practical benefits and everyday use-cases.",
        "- Add one light editorial extra based on source facts.",
      ]);
  }

  /**
   * Extracts a named section from prompt source text.
   */
  private function extractPromptSection(string $raw, string $startLabel, string $endLabel): string {
    $start = strpos($raw, $startLabel);
    if ($start === FALSE) {
      return '';
    }
    $start += strlen($startLabel);
    $end = strpos($raw, $endLabel, $start);
    if ($end === FALSE) {
      $end = strlen($raw);
    }
    $chunk = trim(substr($raw, $start, $end - $start));
    if ($chunk === '') {
      return '';
    }

    $lines = preg_split('/\R+/', $chunk) ?: [];
    $normalized = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      if (str_starts_with($line, '-')) {
        $normalized[] = $line;
      }
      else {
        $normalized[] = '- ' . $line;
      }
    }
    return implode("\n", $normalized);
  }

  /**
   * Resolve OpenAI API key via Drupal Key first, env fallback second.
   */
  private function getOpenAiApiKey(): string {
    $key = '';
    try {
      /** @var \Drupal\key\KeyRepositoryInterface $keyRepo */
      $keyRepo = \Drupal::service('key.repository');
      $keyEntity = $keyRepo->getKey('openai_api_key');
      if ($keyEntity) {
        $key = (string) $keyEntity->getKeyValue();
      }
    }
    catch (\Throwable $e) {
      $key = '';
    }
    $key = trim($key);
    if ($key === '') {
      $key = trim((string) (getenv('OPENAI_API_KEY') ?: ''));
    }
    return $key;
  }

  /**
   * Promotional phrases tracked for tone remediation.
   *
   * @return array<int,string>
   */
  private function getPromotionalPhraseList(): array {
    return [
      'is excited to announce',
      'proud to announce',
      'leading provider',
      'cutting-edge',
      'best-in-class',
      'world-class',
      'groundbreaking',
      'revolutionary',
      'game-changing',
      'this exciting development',
      'redefining the future',
      'notable surge',
      'industry observers',
    ];
  }

  /**
   * Count promotional phrase hits in plain text.
   */
  private function countPromotionalPhraseHits(string $text): int {
    $plain = strtolower(trim(strip_tags($text)));
    if ($plain === '') {
      return 0;
    }
    $hits = 0;
    foreach ($this->getPromotionalPhraseList() as $phrase) {
      if (str_contains($plain, strtolower($phrase))) {
        $hits++;
      }
    }
    return $hits;
  }

  /**
   * Extract direct quotes that must stay verbatim if reused.
   *
   * @return array<int,string>
   */
  private function extractProtectedQuotes(string $text, int $limit = 8): array {
    $quotes = [];
    if ($text === '') {
      return $quotes;
    }
    $patterns = [
      '/"([^"\n]{12,220})"/u',
      '/“([^”\n]{12,220})”/u',
    ];
    foreach ($patterns as $rx) {
      if (preg_match_all($rx, $text, $m)) {
        foreach (($m[1] ?? []) as $q) {
          $q = trim((string) $q);
          if ($q !== '' && !in_array($q, $quotes, TRUE)) {
            $quotes[] = $q;
          }
          if (count($quotes) >= $limit) {
            return $quotes;
          }
        }
      }
    }
    return $quotes;
  }

  /**
   * Should tone remediation run for these gate codes?
   */
  private function shouldRunToneRemediation(array $codes): bool {
    foreach ($codes as $code) {
      if ((string) $code === 'press_release_tone') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Count words in body, excluding taxonomy/keyword lines.
   */
  private function countBodyWords(string $bodyHtml): int {
    $text = strip_tags($bodyHtml);
    $text = preg_replace('/^\\s*(tags?|keywords?|seo keywords?|taxonomy)\\s*:\\s*.*$/im', '', $text);
    return str_word_count(trim($text));
  }

  /**
   * Feature flag for semantic RAW deduplication.
   *
   * Backout switch:
   * - drush php:eval "\\Drupal::state()->set('myshop_pipeline.dedup_enabled', FALSE);"
   * - optional env override: MYSHOP_DEDUP_ENABLED=0
   */
  private function isSemanticDedupEnabled(): bool {
    $env = getenv('MYSHOP_DEDUP_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.dedup_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Normalizes text for semantic fingerprinting.
   */
  private function normalizeFingerprintText(string $text): string {
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = mb_strtolower($text);
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
    return $text;
  }

  /**
   * Canonical URL normalization for fingerprinting.
   */
  private function normalizeFingerprintUrl(string $url): string {
    $url = trim($url);
    if ($url === '') {
      return '';
    }
    $parts = @parse_url($url);
    if (!is_array($parts)) {
      return '';
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if ($host === '' && $path === '') {
      return '';
    }
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    $path = rtrim($path, '/');
    if ($path === '') {
      $path = '/';
    }
    return $host . $path;
  }

  /**
   * Build strong/soft semantic fingerprints for a RAW node.
   */
  private function buildRawSemanticFingerprint(Node $raw, array $src): array {
    $url = '';
    if ($raw->hasField('field_original_link') && !$raw->get('field_original_link')->isEmpty()) {
      $url = (string) ($raw->get('field_original_link')->uri ?? '');
    }
    if ($url === '' && $raw->hasField('field_source_url') && !$raw->get('field_source_url')->isEmpty()) {
      $url = (string) ($raw->get('field_source_url')->uri ?? '');
    }

    $normUrl = $this->normalizeFingerprintUrl($url);
    $normTitle = $this->normalizeFingerprintText((string) ($src['title'] ?? ''));
    $plain = trim(strip_tags((string) ($src['html'] ?? '')));
    $normExcerpt = $this->normalizeFingerprintText(mb_substr($plain, 0, 1200));

    $strongBase = 'u:' . $normUrl . '|t:' . $normTitle . '|e:' . mb_substr($normExcerpt, 0, 220);
    $softBase = 't:' . $normTitle . '|e:' . mb_substr($normExcerpt, 0, 420);

    return [
      'strong' => 'sem:' . hash('sha256', $strongBase),
      'soft' => hash('sha256', $softBase),
      'url_norm' => $normUrl,
      'title_norm' => $normTitle,
    ];
  }

  /**
   * Find an existing RAW duplicate by semantic fingerprint fields.
   */
  private function findRawDuplicateByFingerprint(int $currentNid, string $strong, string $soft): int {
    if ($strong === '' && $soft === '') {
      return 0;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'raw_item')
      ->condition('nid', $currentNid, '<>')
      ->range(0, 1)
      ->sort('nid', 'ASC');

    $or = $query->orConditionGroup();
    $hasCond = FALSE;
    if ($strong !== '') {
      $or->condition('field_dedupe_hash', $strong);
      $hasCond = TRUE;
    }
    if ($soft !== '') {
      $or->condition('field_source_fingerprint', $soft);
      $hasCond = TRUE;
    }
    if (!$hasCond) {
      return 0;
    }
    $ids = $query->condition($or)->execute();
    if (empty($ids)) {
      // Fallback for legacy RAW nodes that do not yet have semantic hashes saved:
      // compute semantic fingerprints on a bounded candidate window.
      $scanIds = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'raw_item')
        ->condition('nid', $currentNid, '<>')
        ->sort('nid', 'DESC')
        ->range(0, 600)
        ->execute();
      $best = 0;
      foreach ($scanIds as $nid) {
        $cand = $storage->load((int) $nid);
        if (!$cand instanceof Node) {
          continue;
        }
        $src = $this->getRawSource($cand);
        if (trim((string) ($src['html'] ?? '')) === '') {
          continue;
        }
        $candFp = $this->buildRawSemanticFingerprint($cand, $src);
        $match = ($strong !== '' && $candFp['strong'] === $strong)
          || ($soft !== '' && $candFp['soft'] === $soft);
        if ($match) {
          $candId = (int) $cand->id();
          if ($best === 0 || $candId < $best) {
            $best = $candId;
          }
        }
      }
      return $best;
    }
    return (int) reset($ids);
  }

  /**
   * Persist duplicate marker and disable promotion target.
   */
  private function markRawDuplicate(Node $raw, int $originalNid, array $fp): void {
    $prevTarget = $raw->hasField('field_ai_target') ? (string) ($raw->get('field_ai_target')->value ?? '') : '';
    if ($raw->hasField('field_ai_target_prior')) {
      $raw->set('field_ai_target_prior', $prevTarget);
    }
    if ($raw->hasField('field_ai_target')) {
      $raw->set('field_ai_target', 'ignore');
    }
    if ($raw->hasField('field_status')) {
      $raw->set('field_status', 'error');
    }
    if ($raw->hasField('field_routing_conflict')) {
      $raw->set('field_routing_conflict', 1);
    }
    if ($raw->hasField('field_routing_reason')) {
      $raw->set(
        'field_routing_reason',
        "duplicate;duplicate_of_nid={$originalNid};reason=semantic_fingerprint;strong={$fp['strong']};soft={$fp['soft']}"
      );
    }
    if ($raw->hasField('field_source_fingerprint')) {
      $raw->set('field_source_fingerprint', $fp['soft']);
    }
    if ($raw->hasField('field_dedupe_hash')) {
      $current = trim((string) ($raw->get('field_dedupe_hash')->value ?? ''));
      if ($current === '' || !str_starts_with($current, 'mid:')) {
        $raw->set('field_dedupe_hash', $fp['strong']);
      }
    }
    if ($raw->hasField('field_field_ready_fo')) {
      $raw->set('field_field_ready_fo', NULL);
    }
    if ($raw->hasField('field_ready_no')) {
      $raw->set('field_ready_no', NULL);
    }
    $raw->save();
  }

  /**
   * Feature flag for stuck-state auto recovery.
   */
  private function isRecoveryEnabled(): bool {
    $env = getenv('MYSHOP_RECOVERY_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.recovery_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Feature flag for taxonomy preflight sync before dispatch.
   */
  private function isTaxonomyPreflightEnabled(): bool {
    $env = getenv('MYSHOP_TAXONOMY_PREFLIGHT_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.taxonomy_preflight_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Dispatch taxonomy field map per target site.
   *
   * @return array<string,array<string,string>>
   */
  private function getDispatchTaxonomyFieldMap(bool $isNo): array {
    return $isNo
      ? [
        'field_topics' => ['remote_field' => 'field_topics', 'remote_vid' => 'topics'],
        'field_markets' => ['remote_field' => 'field_markets', 'remote_vid' => 'markets'],
        'field_companies' => ['remote_field' => 'field_companies', 'remote_vid' => 'companies'],
        'field_location' => ['remote_field' => 'field_location', 'remote_vid' => 'locations'],
      ]
      : [
        'field_industries' => ['remote_field' => 'field_industries', 'remote_vid' => 'industries'],
        'field_news_type' => ['remote_field' => 'field_news_type', 'remote_vid' => 'news_type'],
        'field_target_market_s' => ['remote_field' => 'field_markets', 'remote_vid' => 'markets'],
        'field_companies' => ['remote_field' => 'field_companies', 'remote_vid' => 'companies'],
        'field_themes' => ['remote_field' => 'field_themes', 'remote_vid' => 'themes'],
        'field_events' => ['remote_field' => 'field_trade_fair', 'remote_vid' => 'trade_fairs'],
      ];
  }

  /**
   * Ensure taxonomy terms used by READY exist remotely (exact name only).
   *
   * @return array{checked:int,existing:int,created:int,failed:int,failed_terms:array<int,string>}
   */
  private function preflightSyncReadyTaxonomy(Node $ready, bool $isNo, string $base, string $host, string $user, string $pass): array {
    $res = ['checked' => 0, 'existing' => 0, 'created' => 0, 'failed' => 0, 'failed_terms' => []];
    $seen = [];
    $fieldMap = $this->getDispatchTaxonomyFieldMap($isNo);

    foreach ($fieldMap as $localField => $cfg) {
      if (!$ready->hasField($localField) || $ready->get($localField)->isEmpty()) {
        continue;
      }
      $vid = (string) ($cfg['remote_vid'] ?? '');
      if ($vid === '') {
        continue;
      }
      foreach ($ready->get($localField) as $item) {
        $term = $item->entity;
        if (!$term) {
          continue;
        }
        $name = trim((string) $term->label());
        if ($name === '') {
          continue;
        }
        $dedupe = strtolower($vid . '|' . $name);
        if (isset($seen[$dedupe])) {
          continue;
        }
        $seen[$dedupe] = TRUE;
        $res['checked']++;

        $uuid = $this->lookupRemoteTermUuid($base, $host, $user, $pass, $vid, $name);
        if ($uuid !== '') {
          $res['existing']++;
          continue;
        }

        $createdUuid = $this->createRemoteTerm($base, $host, $user, $pass, $vid, $name);
        if ($createdUuid !== '') {
          $res['created']++;
          continue;
        }

        $res['failed']++;
        $res['failed_terms'][] = $vid . '/' . $name;
      }
    }

    return $res;
  }

  /**
   * True when an OpenAI error text indicates billing/quota exhaustion.
   */
  private function isQuotaExhaustedReason(string $reason): bool {
    $r = strtolower(trim($reason));
    if ($r === '') {
      return FALSE;
    }
    $needles = [
      'insufficient_quota',
      'exceeded your current quota',
      'check your plan and billing',
      'billing details',
      'quota exceeded',
      'quota limit',
    ];
    foreach ($needles as $n) {
      if (str_contains($r, $n)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns true for failures that should be retried automatically.
   */
  private function isTransientFailureReason(string $reason): bool {
    $r = strtolower(trim($reason));
    if ($r === '') {
      return FALSE;
    }
    // Billing/plan exhaustion is not transient at runtime; avoid retry storms.
    if ($this->isQuotaExhaustedReason($r)) {
      return FALSE;
    }
    $needles = [
      'openai request failed',
      'timeout',
      'timed out',
      '429',
      '503',
      '502',
      '500',
      'connection reset',
      'service unavailable',
      'could not extract json text',
      'model did not return valid json object',
      'circuit breaker',
    ];
    foreach ($needles as $n) {
      if (str_contains($r, $n)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Resolve integer knob from env/state with hard bounds.
   */
  private function getIntKnob(string $stateKey, string $envKey, int $default, int $min = 0, int $max = 100000): int {
    $val = NULL;
    $env = getenv($envKey);
    if ($env !== FALSE && trim((string) $env) !== '') {
      $val = (int) trim((string) $env);
    }
    else {
      try {
        $raw = \Drupal::state()->get($stateKey, $default);
        $val = is_numeric($raw) ? (int) $raw : $default;
      }
      catch (\Throwable $e) {
        $val = $default;
      }
    }
    if ($val < $min) {
      $val = $min;
    }
    if ($val > $max) {
      $val = $max;
    }
    return $val;
  }

  /**
   * Budget knob: max generations per run-cycle.
   */
  private function getMaxGenerationsPerCycle(): int {
    return $this->getIntKnob('myshop_pipeline.max_generations_per_cycle', 'MYSHOP_MAX_GENERATIONS_PER_CYCLE', 10, 0, 1000);
  }

  /**
   * Budget knob: max dispatch per run-cycle.
   */
  private function getMaxDispatchPerCycle(): int {
    return $this->getIntKnob('myshop_pipeline.max_dispatch_per_cycle', 'MYSHOP_MAX_DISPATCH_PER_CYCLE', 50, 0, 5000);
  }

  /**
   * Budget knob: max retry generations per hour.
   */
  private function getOpenaiMaxRetriesHourly(): int {
    return $this->getIntKnob('myshop_pipeline.openai_max_retries_hourly', 'MYSHOP_OPENAI_MAX_RETRIES_HOURLY', 8, 1, 5000);
  }

  /**
   * Circuit breaker cooldown minutes for 429/5xx.
   */
  private function getOpenaiCircuitBreakerMinutes(): int {
    return $this->getIntKnob('myshop_pipeline.openai_circuit_breaker_minutes', 'MYSHOP_OPENAI_CIRCUIT_BREAKER_MINUTES', 60, 1, 240);
  }

  /**
   * Retry backoff base minutes for transient generation failures.
   */
  private function getTransientBackoffBaseMinutes(): int {
    return $this->getIntKnob('myshop_pipeline.openai_retry_base_minutes', 'MYSHOP_OPENAI_RETRY_BASE_MINUTES', self::TRANSIENT_BACKOFF_BASE_MIN, 1, 240);
  }

  /**
   * Retry backoff max minutes for transient generation failures.
   */
  private function getTransientBackoffMaxMinutes(): int {
    return $this->getIntKnob('myshop_pipeline.openai_retry_max_minutes', 'MYSHOP_OPENAI_RETRY_MAX_MINUTES', 240, 1, 720);
  }

  /**
   * OpenAI retry budget snapshot for the current UTC hour.
   *
   * @return array{window:int,used:int,cap:int}
   */
  private function getRetryBudgetSnapshot(): array {
    $window = (int) floor(time() / 3600) * 3600;
    $cap = $this->getOpenaiMaxRetriesHourly();
    $state = ['window' => $window, 'used' => 0];
    try {
      $raw = \Drupal::state()->get('myshop_pipeline.openai_retry_budget', []);
      if (is_array($raw) && isset($raw['window'], $raw['used'])) {
        $state['window'] = (int) $raw['window'];
        $state['used'] = (int) $raw['used'];
      }
    }
    catch (\Throwable $e) {
      // keep defaults
    }
    if ($state['window'] !== $window) {
      $state['window'] = $window;
      $state['used'] = 0;
    }
    return ['window' => $state['window'], 'used' => max(0, $state['used']), 'cap' => $cap];
  }

  /**
   * Consume one retry budget slot for the current UTC hour.
   */
  private function consumeRetryBudgetSlot(): bool {
    $snap = $this->getRetryBudgetSnapshot();
    if ($snap['used'] >= $snap['cap']) {
      return FALSE;
    }
    $snap['used']++;
    try {
      \Drupal::state()->set('myshop_pipeline.openai_retry_budget', [
        'window' => $snap['window'],
        'used' => $snap['used'],
      ]);
    }
    catch (\Throwable $e) {
      // ignore persistence issue, allow current run to continue
    }
    return TRUE;
  }

  /**
   * Get current OpenAI circuit breaker state.
   *
   * @return array{until:int,reason:string}
   */
  private function getOpenaiCircuitBreakerState(): array {
    $out = ['until' => 0, 'reason' => ''];
    try {
      $raw = \Drupal::state()->get('myshop_pipeline.openai_circuit_breaker', []);
      if (is_array($raw)) {
        $out['until'] = (int) ($raw['until'] ?? 0);
        $out['reason'] = trim((string) ($raw['reason'] ?? ''));
      }
    }
    catch (\Throwable $e) {
      // keep defaults
    }
    return $out;
  }

  /**
   * True when OpenAI circuit breaker is currently open.
   */
  private function isOpenaiCircuitBreakerOpen(): bool {
    $state = $this->getOpenaiCircuitBreakerState();
    return ((int) $state['until']) > time();
  }

  /**
   * Open circuit breaker for configured cooldown window.
   *
   * @return array{until:int,reason:string}
   */
  private function tripOpenaiCircuitBreaker(string $reason): array {
    $minutes = $this->getOpenaiCircuitBreakerMinutes();
    $until = time() + ($minutes * 60);
    $data = ['until' => $until, 'reason' => trim($reason)];
    try {
      \Drupal::state()->set('myshop_pipeline.openai_circuit_breaker', $data);
    }
    catch (\Throwable $e) {
      // ignore
    }
    return $data;
  }

  /**
   * Get persisted billing/quota block state.
   *
   * @return array{blocked:int,reason:string,updated_at:int}
   */
  private function getOpenaiBillingBlockState(): array {
    $out = ['blocked' => 0, 'reason' => '', 'updated_at' => 0];
    try {
      $raw = \Drupal::state()->get('myshop_pipeline.openai_billing_blocked', []);
      if (is_array($raw)) {
        $out['blocked'] = !empty($raw['blocked']) ? 1 : 0;
        $out['reason'] = trim((string) ($raw['reason'] ?? ''));
        $out['updated_at'] = (int) ($raw['updated_at'] ?? 0);
      }
    }
    catch (\Throwable $e) {
      // keep defaults
    }
    return $out;
  }

  /**
   * Persist billing/quota block state (No-OpenAI mode switch).
   */
  private function setOpenaiBillingBlocked(bool $blocked, string $reason = ''): void {
    try {
      \Drupal::state()->set('myshop_pipeline.openai_billing_blocked', [
        'blocked' => $blocked ? 1 : 0,
        'reason' => trim($reason),
        'updated_at' => time(),
      ]);
    }
    catch (\Throwable $e) {
      // ignore
    }
  }

  /**
   * True when No-OpenAI mode is active due to billing/quota.
   */
  private function isOpenaiBillingBlocked(): bool {
    $state = $this->getOpenaiBillingBlockState();
    if (!empty($state['blocked'])) {
      return TRUE;
    }
    $cb = $this->getOpenaiCircuitBreakerState();
    return $this->isQuotaExhaustedReason((string) ($cb['reason'] ?? ''));
  }

  /**
   * Approximate token estimate from rendered body content.
   */
  private function estimateTokensFromBody(string $bodyHtml): int {
    $words = max(0, $this->countBodyWords($bodyHtml));
    return (int) ceil($words * 1.35);
  }

  /**
   * Returns true for permanent guardrail blocks (no auto retry spam).
   */
  private function isPermanentBlockedReason(string $reason): bool {
    $r = strtolower(trim($reason));
    if ($r === '') {
      return FALSE;
    }
    $needles = [
      'below_min_words',
      'lead media',
      'missing required taxonomy',
      'duplicate_of_nid',
      'duplicate;',
      'minimum_facts_not_met',
      'generated body violates strict word count',
      'source thin signal',
      'insufficient_quota',
      'exceeded your current quota',
      'billing details',
    ];
    foreach ($needles as $n) {
      if (str_contains($r, $n)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Emit repair hooks for blocked items (media/taxonomy follow-up channels).
   */
  private function emitRepairHook(Node $ready, string $reason): void {
    $r = strtolower($reason);
    if (str_contains($r, 'lead media')) {
      $this->drupalLogger->notice("repair_hook=media_repair nid={$ready->id()}");
      return;
    }
    if (str_contains($r, 'missing required taxonomy')) {
      $this->drupalLogger->notice("repair_hook=taxonomy_sync nid={$ready->id()}");
      return;
    }
  }

  /**
   * Recover stuck READY items that made no progress.
   *
   * - in_progress older than threshold => reset batch_status=new
   * - imported older than threshold without dispatch => reset batch_status=new
   * - permanent blocked reasons are not reset (no retry spam)
   */
  private function recoverStuckReadyItems(
    int $minutesInProgress = 45,
    int $minutesImported = 120,
    int $limit = 200,
    bool $dryRun = FALSE,
  ): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $oldestCutoff = time() - (max(1, min($minutesInProgress, $minutesImported)) * 60);
    $nids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', ['ready_article_fo', 'ready_article_no'], 'IN')
      ->condition('field_openai_batch_status', ['in_progress', 'imported'], 'IN')
      ->condition('changed', $oldestCutoff, '<=')
      ->sort('changed', 'ASC')
      ->range(0, max(1, $limit))
      ->execute();

    $now = time();
    $recovered = 0;
    $skippedBlocked = 0;
    $inspected = 0;

    foreach ($nids as $nid) {
      /** @var \Drupal\node\Entity\Node|null $n */
      $n = $storage->load((int) $nid);
      if (!$n) {
        continue;
      }
      $inspected++;
      $status = trim((string) ($n->get('field_openai_batch_status')->value ?? ''));
      $ageSec = max(0, $now - (int) $n->getChangedTime());
      $ageMin = (int) floor($ageSec / 60);

      $reason = '';
      if ($n->hasField('field_openai_batch_error')) {
        $reason .= (string) ($n->get('field_openai_batch_error')->value ?? '');
      }
      if ($n->hasField('field_dispatch_note')) {
        $note = (string) ($n->get('field_dispatch_note')->value ?? '');
        if ($note !== '') {
          $reason = trim($reason . ' ' . $note);
        }
      }

      if ($this->isPermanentBlockedReason($reason)) {
        $skippedBlocked++;
        $alreadyBlocked = $n->hasField('field_dispatch_status')
          && (string) ($n->get('field_dispatch_status')->value ?? '') === 'blocked';
        if (!$alreadyBlocked && !$dryRun) {
          if ($n->hasField('field_dispatch_status')) {
            $n->set('field_dispatch_status', 'blocked');
          }
          if ($status === 'in_progress' && $n->hasField('field_openai_batch_status')) {
            $n->set('field_openai_batch_status', 'imported');
          }
          $n->save();
          $this->emitRepairHook($n, $reason);
        }
        continue;
      }

      $isStuck = FALSE;
      if ($status === 'in_progress' && $ageMin >= $minutesInProgress) {
        $isStuck = TRUE;
      }
      elseif ($status === 'imported' && $ageMin >= $minutesImported) {
        $isDispatched = $n->hasField('field_dispatched_at') && !$n->get('field_dispatched_at')->isEmpty();
        if (!$isDispatched) {
          $isStuck = TRUE;
        }
      }

      if (!$isStuck) {
        continue;
      }

      if (!$dryRun) {
        if ($n->hasField('field_openai_batch_status')) {
          $n->set('field_openai_batch_status', 'new');
        }
        if ($n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'needs_review');
        }
        if ($n->hasField('field_openai_batch_error')) {
          $n->set('field_openai_batch_error', "auto_recovery_reset:stuck_status={$status};age_min={$ageMin}");
        }
        $n->save();
      }
      $recovered++;
      $this->drupalLogger->notice("auto_recovery reset nid={$nid} from={$status} age_min={$ageMin}");
    }

    return [
      'inspected' => $inspected,
      'recovered' => $recovered,
      'skipped_blocked' => $skippedBlocked,
    ];
  }

  /**
   * Returns best-effort RAW source title/html used for generation.
   *
   * - Primary: field_original_title / field_original_html
   * - Fallback: node label / body
   */
  private function getRawSource(Node $raw): array {
    $title = '';
    if ($raw->hasField('field_original_title')) {
      $title = trim((string) ($raw->get('field_original_title')->value ?? ''));
    }
    if ($title === '') {
      $title = trim((string) $raw->label());
    }

    $html = '';
    if ($raw->hasField('field_original_html')) {
      $html = (string) ($raw->get('field_original_html')->value ?? '');
    }
    if (trim($html) === '' && $raw->hasField('body')) {
      $html = (string) ($raw->get('body')->value ?? '');
    }

    return [
      'title' => $title,
      'html' => $html,
    ];
  }

  /**
   * Quarantine RAW that has no usable source content:
   * - set field_ai_target = ignore
   * - delete referenced READY nodes (if any)
   * - clear ready refs
   */
  private function quarantineEmptyRaw(Node $raw, string $reason = 'RAW source empty'): void {
    $storage = $this->entityTypeManager->getStorage('node');

    $fo = ($raw->hasField('field_field_ready_fo') && !$raw->get('field_field_ready_fo')->isEmpty())
      ? (int) $raw->get('field_field_ready_fo')->target_id
      : 0;

    $no = ($raw->hasField('field_ready_no') && !$raw->get('field_ready_no')->isEmpty())
      ? (int) $raw->get('field_ready_no')->target_id
      : 0;

    // Delete READY nodes to avoid “ready-leichen”.
    foreach ([$fo, $no] as $rid) {
      if ($rid > 0) {
        $n = $storage->load($rid);
        if ($n) {
          try {
            $n->delete();
          }
          catch (\Throwable $e) {
            $this->drupalLogger->warning("Failed deleting Ready {$rid} during quarantine: {$e->getMessage()}");
          }
        }
      }
    }

    if ($raw->hasField('field_field_ready_fo')) {
      $raw->set('field_field_ready_fo', NULL);
    }
    if ($raw->hasField('field_ready_no')) {
      $raw->set('field_ready_no', NULL);
    }

    if ($raw->hasField('field_ai_target')) {
      $raw->set('field_ai_target', 'ignore');
    }

    try {
      $raw->save();
    }
    catch (\Throwable $e) {
      $this->drupalLogger->error("quarantineEmptyRaw failed for Raw {$raw->id()}: {$e->getMessage()}");
    }

    $this->drupalLogger->notice("Quarantined Raw {$raw->id()}: {$reason}");
    $this->io()->note("Quarantined Raw {$raw->id()}: {$reason}");
  }

  // ---------------------------------------------------------------------------
  // DISPATCH READY -> FO/NO (JSON:API)
  // ---------------------------------------------------------------------------

  /**
   * Dispatch a Ready node to FO/NO via JSON:API.
   *
   * @command myshop:dispatch-ready
   * @aliases ms-dispatch
   * @param int $nid Ready node ID.
   * @option redispatch Force re-dispatch even if already dispatched
   * @option force-new Force creating a new remote node (debug only).
   *
   * @return bool TRUE if dispatched successfully.
   */
  public function dispatchReady(int $nid, array $options = ['redispatch' => FALSE, 'force-new' => FALSE]): bool {
    if ($this->isReleaseSafeModeEnabled()) {
      $this->io()->warning('Safe mode enabled (myshop_pipeline.safe_mode / MYSHOP_PIPELINE_SAFE_MODE). Dispatch blocked.');
      return FALSE;
    }
    /** @var \Drupal\node\Entity\Node|null $ready */
    $ready = Node::load($nid);
    if (!$ready || !in_array($ready->bundle(), ['ready_article_no', 'ready_article_fo'], TRUE)) {
      $this->io()->error("Node $nid is not a Ready Article (NO/FO) or does not exist.");
      return FALSE;
    }

    $redispatch = !empty($options['redispatch']);
    $forceNew = !empty($options['force-new']);
    $priorDispatchNote = $ready->hasField('field_dispatch_note')
      ? trim((string) ($ready->get('field_dispatch_note')->value ?? ''))
      : '';
    $leadSourceMarker = $this->isSourceDerivedLeadMedia($ready);

    // IMG-LOCK: a READY is not dispatch-ready if lead media had to be repaired.
    $leadLock = $this->enforceLeadMediaLock($ready);
    if (!empty($leadLock['was_missing'])) {
      if (empty($leadLock['has_media'])) {
        $this->markDispatch($ready, 'needs_review', 'Lead media missing. Copied from RAW/placeholder failed. Review required.');
        $this->io()->warning("Blocked: Lead media is missing for nid=$nid. Set needs_review.");
      }
      else {
        $src = (string) ($leadLock['source'] ?? 'unknown');
        $this->markDispatch($ready, 'needs_review', "Lead media was missing and was repaired ({$src}). Review required before dispatch.");
        $this->io()->warning("Blocked: Lead media was repaired ({$src}) for nid=$nid. Set needs_review.");
      }
      return FALSE;
    }

    $is_no = ($ready->bundle() === 'ready_article_no');

    // ---- 1) BODY GUARDRAILS ----
    $body_html = (string) ($ready->get('body')->value ?? '');
    $body_plain = trim(strip_tags($body_html));

    if ($body_plain === '') {
      $this->markDispatch($ready, 'blocked', 'Body is empty.');
      $this->io()->warning('Blocked: Body is empty.');
      return FALSE;
    }

    $limits = $this->getWordLimits($is_no);
    $hard_min = (int) $limits['min'];
    $hard_max = (int) $limits['max'];
    $site_label = $is_no ? 'NO' : 'FO';

    $word_count = $this->countBodyWords($body_html);
    $wordcountIssue = '';

    // Soft limits in freedom-first mode: mark needs_review, but do not block dispatch.
    if ($word_count < $hard_min) {
      $wordcountIssue = "Body too short ({$word_count} words). Minimum is {$hard_min} for {$site_label}.";
      $this->io()->warning("Proceeding with warning: {$wordcountIssue}");
    }
    elseif ($word_count > $hard_max) {
      $wordcountIssue = "Body too long ({$word_count} words). Maximum is {$hard_max} for {$site_label}.";
      $this->io()->warning("Proceeding with warning: {$wordcountIssue}");
    }


// ---- 2) TITLE ----
    $ai_title = '';
    if ($ready->hasField('field_ai_title') && !$ready->get('field_ai_title')->isEmpty()) {
      $ai_title = trim((string) $ready->get('field_ai_title')->value);
    }

    $orig_title = '';
    if ($ready->hasField('field_original_title') && !$ready->get('field_original_title')->isEmpty()) {
      $orig_title = trim((string) $ready->get('field_original_title')->value);
    }

    $final_title = $ai_title !== '' ? $ai_title : ($orig_title !== '' ? $orig_title : trim((string) $ready->label()));
    if ($final_title === '') {
      $final_title = 'Ready Article ' . $nid;
    }

    // ---- 3) TARGET SETTINGS ----
    $default_no = 'https://www.newsonline24.com';
    $default_fo = 'https://fairsonline.org';
    $base = $is_no ? (getenv('NO_BASE') ?: $default_no) : (getenv('FO_BASE') ?: $default_fo);
    $host = $is_no ? 'newsonline24.com' : 'fairsonline.org';
    $endpoint_path = $is_no ? '/jsonapi/node/new_article' : '/jsonapi/node/article';
    $endpoint = $base . $endpoint_path;

    $resource_type = $is_no ? 'node--new_article' : 'node--article';

    // Per-target credentials and author uid.
    $user = $is_no ? (getenv('NO_API_USER') ?: '') : (getenv('FO_API_USER') ?: '');
    $pass = $is_no ? (getenv('NO_API_PASS') ?: '') : (getenv('FO_API_PASS') ?: '');
    $author_id = $is_no
      ? (getenv('NO_TARGET_AUTHOR_UUID') ?: (getenv('NO_TARGET_AUTHOR_UID') ?: ''))
      : (getenv('FO_TARGET_AUTHOR_UUID') ?: (getenv('FO_TARGET_AUTHOR_UID') ?: ''));

    if ($user === '' || $pass === '') {
      $this->markDispatch($ready, 'failed', 'Missing per-target API credentials env vars.');
      $this->io()->error('Missing per-target API credentials env vars (FO_API_* or NO_API_*).');
      return FALSE;
    }

    $author_id = trim((string) $author_id);
    if ($author_id === '') {
      $this->markDispatch($ready, 'failed', 'Missing target author id env var.');
      $this->io()->error('Missing target author id env var (FO_TARGET_AUTHOR_UUID/NO_TARGET_AUTHOR_UUID, fallback: *_UID).');
      return FALSE;
    }

    $author_uuid = $this->resolveRemoteAuthorUuid($base, $host, $user, $pass, $author_id);
    if ($author_uuid === '') {
      $this->markDispatch($ready, 'failed', "Could not resolve remote author UUID from '{$author_id}'.");
      $this->io()->error("Could not resolve remote author UUID from '{$author_id}'. Set NO/FO_TARGET_AUTHOR_UUID or a valid *_UID.");
      return FALSE;
    }

    $remoteNidField = $is_no ? 'field_remote_no_nid' : 'field_remote_fo_nid';
    $remoteUrlField = $is_no ? 'field_remote_no_url' : 'field_remote_fo_url';
    $remoteUuidField = $is_no ? 'field_remote_no_uuid' : 'field_remote_fo_uuid';

    $existingRemoteNid = 0;
    if (!$forceNew && $ready->hasField($remoteNidField) && !$ready->get($remoteNidField)->isEmpty()) {
      $existingRemoteNid = (int) $ready->get($remoteNidField)->value;
    }

    $dispatchMode = $existingRemoteNid > 0 ? 'update' : 'create';
    if ($forceNew) {
      $dispatchMode = 'create';
    }

    // ---- 4) TAXONOMY PREFLIGHT SYNC (required before dispatch) ----
    $taxonomyPreflightNote = '';
    if ($this->isTaxonomyPreflightEnabled()) {
      $tx = $this->preflightSyncReadyTaxonomy($ready, $is_no, $base, $host, $user, $pass);
      $taxonomyPreflightNote = 'Taxonomy preflight: checked=' . (int) $tx['checked']
        . ' existing=' . (int) $tx['existing']
        . ' created=' . (int) $tx['created']
        . ' failed=' . (int) $tx['failed'] . '.';
      $this->drupalLogger->notice('dispatch-taxonomy-preflight nid=' . $nid . ' target=' . ($is_no ? 'NO' : 'FO') . ' ' . $taxonomyPreflightNote);
      if ((int) $tx['failed'] > 0) {
        $failedTerms = implode(', ', array_slice($tx['failed_terms'] ?? [], 0, 10));
        $failMsg = trim($taxonomyPreflightNote . ' failed_terms=' . $failedTerms);
        $this->markDispatch($ready, 'failed', $failMsg);
        $this->io()->error($failMsg);
        return FALSE;
      }
    }
    else {
      $taxonomyPreflightNote = 'Taxonomy preflight disabled by feature flag.';
    }

    // ---- 5) PREPARE LEAD MEDIA SYNC ----
    $mediaSync = $this->syncLeadMediaToRemote($ready, $is_no, $base, $host, $user, $pass);

    // ---- 6) BUILD JSON:API PAYLOAD ----
    $learnMoreUrl = '';
    $sourceUrlForLearnMore = '';
    if ($ready->hasField('field_original_link') && !$ready->get('field_original_link')->isEmpty()) {
      $sourceUrlForLearnMore = trim((string) ($ready->get('field_original_link')->uri ?? ''));
    }
    if ($ready->hasField('field_learn_more') && !$ready->get('field_learn_more')->isEmpty()) {
      $lmVal = $ready->get('field_learn_more')->first();
      if ($lmVal) {
        $learnMoreUrl = trim((string) ($lmVal->uri ?? ''));
      }
    }
    $learnMoreUrl = $this->sanitizeLearnMoreUrl($learnMoreUrl, $sourceUrlForLearnMore);
    $remoteReviewCodes = $this->extractRemoteReviewCodes($ready);
    $remoteReviewNote = $this->buildRemoteReviewNote($ready);
    $remotePipelineSource = 'hub_ready:' . (int) $ready->id();

    $payload = [
      'data' => [
        'type' => $resource_type,
        'attributes' => [
          'title' => $final_title,
          'status' => FALSE,
          'field_pipeline_source' => $remotePipelineSource,
          'field_review_codes' => $remoteReviewCodes,
          'field_review_note' => $remoteReviewNote,
          'body' => [
            'value' => $body_html,
            'format' => 'basic_html',
          ],
        ],
        'relationships' => [
          'uid' => [
            'data' => [
              'type' => 'user--user',
              'id' => $author_uuid,
            ],
          ],
        ],
      ],
    ];
    if ($learnMoreUrl !== '') {
      $payload['data']['attributes']['field_learn_more'] = [
        'uri' => $learnMoreUrl,
        'title' => 'Learn more',
        'options' => [],
      ];
    }
    if (!empty($mediaSync['media_uuid'])) {
      $payload['data']['relationships']['field_lead_media'] = [
        'data' => [
          'type' => 'media--image',
          'id' => (string) $mediaSync['media_uuid'],
        ],
      ];
    }
    $taxonomyDispatchNotes = [];
    $this->appendRemoteTaxonomyRelationships($ready, $is_no, $base, $host, $user, $pass, $payload, $taxonomyDispatchNotes);

    // ---- 7) CREATE/UPDATE (with one safe retry) ----
    $attempts = 0;
    $last_error = '';
    $targetEndpoint = $endpoint;
    $requestMethod = 'POST';
    $knownRemoteNid = $existingRemoteNid;
    $knownRemoteUuid = '';
    $responseCode = 0;

    if ($dispatchMode === 'update' && $existingRemoteNid > 0) {
      if ($ready->hasField($remoteUuidField) && !$ready->get($remoteUuidField)->isEmpty()) {
        $knownRemoteUuid = (string) $ready->get($remoteUuidField)->value;
      }
      if ($knownRemoteUuid === '') {
        $knownRemoteUuid = $this->resolveRemoteNodeUuidByNid($base, $host, $user, $pass, $is_no, $existingRemoteNid);
      }
      if ($knownRemoteUuid === '') {
        $dispatchMode = 'create';
        $knownRemoteNid = 0;
      }
      else {
        $requestMethod = 'PATCH';
        $targetEndpoint = $endpoint . '/' . $knownRemoteUuid;
        $payload['data']['id'] = $knownRemoteUuid;
      }
    }

    while ($attempts < 2) {
      $attempts++;

      try {
        $client = \Drupal::httpClient();
        $res = $client->request($requestMethod, $targetEndpoint, [
          'auth' => [$user, $pass],
          'headers' => [
            'Accept' => 'application/vnd.api+json',
            'Content-Type' => 'application/vnd.api+json',
            'Host' => $host,
            'X-Forwarded-Proto' => 'https',
          ],
          'json' => $payload,
          'timeout' => 45,
        ]);

        $code = (int) $res->getStatusCode();
        $responseCode = $code;

        $okCodes = $dispatchMode === 'update' ? [200, 204] : [201];
        if (in_array($code, $okCodes, TRUE)) {
          $target_url = '';
          $new_nid = $knownRemoteNid > 0 ? $knownRemoteNid : NULL;
          $new_uuid = $knownRemoteUuid;

          try {
            $json = json_decode((string) $res->getBody(), TRUE);
            if (!empty($json['data']['attributes']['drupal_internal__nid'])) {
              $new_nid = (int) $json['data']['attributes']['drupal_internal__nid'];
            }
            if (!empty($json['data']['id'])) {
              $new_uuid = (string) $json['data']['id'];
            }
            if ($new_nid) {
              $target_url = rtrim($base, '/') . '/node/' . $new_nid;
            }
          }
          catch (\Throwable $e) {
            // ignore parse errors
          }

          if ($new_nid) {
            if ($ready->hasField($remoteNidField)) {
              $ready->set($remoteNidField, (int) $new_nid);
            }
            if ($ready->hasField($remoteUrlField) && $target_url) {
              $ready->set($remoteUrlField, ['uri' => $target_url]);
            }
            if ($ready->hasField($remoteUuidField) && $new_uuid !== '') {
              $ready->set($remoteUuidField, $new_uuid);
            }
          }

          if ($ready->hasField('field_dispatched_at')) {
            $ready->set('field_dispatched_at', gmdate('Y-m-d\TH:i:s', \Drupal::time()->getRequestTime()));
          }

          $note = $dispatchMode === 'update' ? 'Dispatched successfully (mode=update).' : 'Dispatched successfully (mode=create).';
          if (($leadSourceMarker || ($priorDispatchNote !== '' && stripos($priorDispatchNote, 'source_image') !== FALSE)) && stripos($note, 'source_image') === FALSE) {
            $note = trim($note . ' Lead media source: source_image.');
          }
          if ($taxonomyPreflightNote !== '') {
            $note = trim($note . ' ' . $taxonomyPreflightNote);
          }
          if (!empty($taxonomyDispatchNotes)) {
            $note = trim($note . ' ' . implode(' ', $taxonomyDispatchNotes));
          }
          if (!empty($mediaSync['pending'])) {
            $note = trim(($mediaSync['note'] ?? 'Lead media pending.') . ' Remote node created as draft.');
            if (($leadSourceMarker || ($priorDispatchNote !== '' && stripos($priorDispatchNote, 'source_image') !== FALSE)) && stripos($note, 'source_image') === FALSE) {
              $note = trim($note . ' Lead media source: source_image.');
            }
            if ($taxonomyPreflightNote !== '') {
              $note = trim($note . ' ' . $taxonomyPreflightNote);
            }
            if ($wordcountIssue !== '') {
              $note = trim($note . ' ' . $wordcountIssue);
            }
            $this->markDispatch($ready, 'needs_review', $note);
            if ($ready->hasField('field_image_status')) {
              $ready->set('field_image_status', 'image_pending');
              try {
                $ready->save();
              }
              catch (\Throwable $e) {
                // ignore
              }
            }
          }
          else {
            if ($wordcountIssue !== '') {
              $note = trim($note . ' ' . $wordcountIssue);
              $this->markDispatch($ready, 'needs_review', $note);
            }
            elseif (!empty($taxonomyDispatchNotes)) {
              $this->markDispatch($ready, 'needs_review', $note);
            }
            else {
              $this->markDispatch($ready, 'dispatched', $note);
            }
          }

          $this->drupalLogger->notice("dispatch-ready nid={$nid} target=" . ($is_no ? 'NO' : 'FO') . " mode={$dispatchMode} code={$responseCode} remote_nid=" . ((int) ($new_nid ?? 0)));
          $this->io()->success("Dispatched Ready $nid to " . ($is_no ? 'NO' : 'FO') . " (mode={$dispatchMode}, code={$responseCode}, remote_nid=" . ((int) ($new_nid ?? 0)) . ")");
          return TRUE;
        }

        if ($dispatchMode === 'update' && $code === 404) {
          $dispatchMode = 'create';
          $requestMethod = 'POST';
          $targetEndpoint = $endpoint;
          $knownRemoteNid = 0;
          $knownRemoteUuid = '';
          $last_error = "Remote target missing (404). Falling back to create.";
          continue;
        }
        $last_error = "Unexpected HTTP status: $code (mode={$dispatchMode})";
      }
      catch (RequestException $e) {
        $last_error = $e->getMessage();
      }
      catch (\Throwable $e) {
        $last_error = $e->getMessage();
      }
    }

    $this->markDispatch($ready, 'failed', "Dispatch failed after $attempts attempts: " . $last_error);
    $this->io()->error("Dispatch failed: $last_error");
    return FALSE;
  }

  /**
   * Resolve remote JSON:API UUID by remote drupal_internal__nid.
   */
  private function resolveRemoteNodeUuidByNid(string $base, string $host, string $user, string $pass, bool $isNo, int $remoteNid): string {
    if ($remoteNid <= 0) {
      return '';
    }
    $endpointPath = $isNo ? '/jsonapi/node/new_article' : '/jsonapi/node/article';
    $url = rtrim($base, '/') . $endpointPath . '?filter[drupal_internal__nid]=' . rawurlencode((string) $remoteNid) . '&page[limit]=1';
    try {
      $res = \Drupal::httpClient()->get($url, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'timeout' => 20,
      ]);
      if ((int) $res->getStatusCode() !== 200) {
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      return (string) ($json['data'][0]['id'] ?? '');
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Dispatch imported Ready nodes automatically to FO/NO.
   *
   * @command myshop:dispatch-imported
   * @usage myshop:dispatch-imported --bundle=ready_article_no --limit=50
   * @usage myshop:dispatch-imported --bundle=ready_article_fo --limit=50
   *
   * @option bundle Optional: ready_article_no|ready_article_fo
   * @option limit  Max number of nodes to dispatch
   */
  public function dispatchImported(array $options = ['limit' => 50, 'bundle' => NULL]): void {
    $limit = (int) ($options['limit'] ?? 50);
    if ($limit < 1) {
      $limit = 1;
    }

    $bundle = $options['bundle'] ?? NULL;
    $bundles = ['ready_article_no', 'ready_article_fo'];
    if (is_string($bundle) && $bundle !== '') {
      if (!in_array($bundle, $bundles, TRUE)) {
        $this->io()->error("Invalid --bundle. Use ready_article_no or ready_article_fo");
        return;
      }
      $bundles = [$bundle];
    }

    $storage = $this->entityTypeManager->getStorage('node');

    $query = $storage->getQuery()
  ->accessCheck(FALSE)
  ->condition('type', $bundles, 'IN')
  ->condition('field_openai_batch_status', 'imported')
  ->condition('field_dispatched_at', NULL, 'IS NULL')
  ->sort('nid', 'ASC')
  ->range(0, $limit);

	// Extra Schutz gegen Doppel-Dispatch:
	if (count($bundles) === 1 && $bundles[0] === 'ready_article_no') {
	  $query->condition('field_remote_no_nid', NULL, 'IS NULL');
	}
	elseif (count($bundles) === 1 && $bundles[0] === 'ready_article_fo') {
	  $query->condition('field_remote_fo_nid', NULL, 'IS NULL');
	}

	$nids = $query->execute();


    if (empty($nids)) {
      $this->drupalLogger->notice('No imported Ready nodes to dispatch.');
      $this->io()->note('No imported Ready nodes to dispatch.');
      return;
    }

    $ok = 0;
    $fail = 0;

    foreach ($nids as $nid) {
      try {
        $success = $this->dispatchReady((int) $nid);

        if ($success) {
          $ok++;
          $this->drupalLogger->notice("Auto-dispatched ready nid={$nid}");
        }
        else {
          $fail++;
          $this->drupalLogger->warning("Auto-dispatch failed/blocked for ready nid={$nid}");
        }
      }
      catch (\Throwable $e) {
        $fail++;
        $this->drupalLogger->error("Dispatch exception for ready nid={$nid}: {$e->getMessage()}");
      }
    }

    $this->drupalLogger->notice("dispatch-imported done. ok={$ok} fail={$fail}");
    $this->io()->success("dispatch-imported finished. ok={$ok}, fail={$fail}");
  }

  /**
   * Dispatch READY nodes in batch, but only when review-gate approved.
   *
   * Only nodes with field_dispatch_status=ready are considered.
   * IMG-LOCK remains hard (missing lead media -> needs_review + skip).
   *
   * @command myshop:dispatch-ready-batch
   * @option limit Max number of READY nodes to process (default: 50)
   * @option redispatch Allow redispatch for nodes already dispatched
   * @option site no|fo|both (default: both)
   *
   * @return int Exit code 0=ok, 1=technical failures occurred.
   */
  public function dispatchReadyBatch(array $options = [
    'limit' => 50,
    'redispatch' => FALSE,
    'site' => 'both',
  ]): int {
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $redispatch = !empty($options['redispatch']);
    $site = strtolower(trim((string) ($options['site'] ?? 'both')));

    $bundles = ['ready_article_no', 'ready_article_fo'];
    if ($site === 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site === 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site !== 'both') {
      $this->io()->error("Invalid --site value '{$site}'. Use: no|fo|both.");
      return 1;
    }

    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_dispatch_status', 'ready')
      ->sort('nid', 'ASC')
      ->range(0, $limit);

    $nids = array_values($query->execute());

    $scanned = count($nids);
    $dispatched = 0;
    $skippedMissingMedia = 0;
    $skippedOther = 0;
    $failed = 0;

    $this->io()->note("dispatch-ready-batch start: scanned={$scanned} limit={$limit} site={$site} redispatch=" . ($redispatch ? '1' : '0'));

    foreach ($nids as $nid) {
      $ready = Node::load((int) $nid);
      if (!$ready) {
        $skippedOther++;
        continue;
      }

      // Hard IMG-LOCK pre-check for explicit skip accounting.
      if (!$ready->hasField('field_lead_media') || $ready->get('field_lead_media')->isEmpty()) {
        $this->markDispatch($ready, 'needs_review', 'Lead media missing. Dispatch skipped by myshop:dispatch-ready-batch (IMG-LOCK).');
        if ($ready->hasField('field_image_status')) {
          $ready->set('field_image_status', 'image_pending');
          try {
            $ready->save();
          }
          catch (\Throwable $e) {
            // ignore write failures for optional field.
          }
        }
        $skippedMissingMedia++;
        $this->drupalLogger->warning("dispatch-ready-batch skipped nid={$nid}: missing lead media");
        continue;
      }

      $ok = $this->dispatchReady((int) $nid, ['redispatch' => $redispatch]);
      if ($ok) {
        $dispatched++;
        continue;
      }

      $post = Node::load((int) $nid);
      $status = $post && $post->hasField('field_dispatch_status')
        ? (string) ($post->get('field_dispatch_status')->value ?? '')
        : '';
      if ($status === 'failed') {
        $failed++;
      }
      else {
        $skippedOther++;
      }
    }

    $summary = "dispatch-ready-batch done: scanned={$scanned} dispatched={$dispatched} skipped_missing_media={$skippedMissingMedia} skipped_other={$skippedOther} failed={$failed}";
    if ($failed > 0) {
      $this->io()->warning($summary);
      $this->drupalLogger->warning($summary);
      return 1;
    }

    $this->io()->success($summary);
    $this->drupalLogger->notice($summary);
    return 0;
  }

  /**
   * Sync one taxonomy vocabulary from Hub to remote NO/FO by exact term name.
   *
   * Creates missing remote terms and keeps existing ones unchanged.
   *
   * @command myshop:sync-taxonomy
   * @option site no|fo (default: fo)
   * @option vocab Taxonomy vocabulary machine name (default: companies)
   *
   * @return int Exit code 0=ok, 1=errors.
   */
  public function syncTaxonomy(array $options = [
    'site' => 'fo',
    'vocab' => 'companies',
  ]): int {
    $site = strtolower(trim((string) ($options['site'] ?? 'fo')));
    $vocab = trim((string) ($options['vocab'] ?? 'companies'));
    if (!in_array($site, ['no', 'fo'], TRUE)) {
      $this->io()->error("Invalid --site '{$site}'. Use no|fo.");
      return 1;
    }
    if ($vocab === '') {
      $this->io()->error('Missing --vocab value.');
      return 1;
    }

    $settings = $this->getRemoteSiteSettings($site === 'no');
    if ($settings['user'] === '' || $settings['pass'] === '') {
      $this->io()->error("Missing API credentials for site={$site}.");
      return 1;
    }

    $base = (string) $settings['base'];
    $host = (string) $settings['host'];
    $user = (string) $settings['user'];
    $pass = (string) $settings['pass'];

    $endpoint = rtrim($base, '/') . '/jsonapi/taxonomy_term/' . $vocab;
    try {
      $probe = \Drupal::httpClient()->get($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'query' => ['page[limit]' => 1],
        'timeout' => 30,
      ]);
      if ((int) $probe->getStatusCode() !== 200) {
        $this->io()->error("Remote taxonomy endpoint unavailable: {$endpoint}");
        return 1;
      }
    }
    catch (\Throwable $e) {
      $this->io()->error("Remote taxonomy endpoint probe failed: {$endpoint} ({$e->getMessage()})");
      return 1;
    }

    $hubNames = $this->loadHubTaxonomyTermNames($vocab);
    if (empty($hubNames)) {
      $this->io()->warning("No Hub terms found for vocab={$vocab}.");
      return 0;
    }

    $checked = 0;
    $existing = 0;
    $created = 0;
    $failed = 0;
    foreach ($hubNames as $name) {
      $checked++;
      $uuid = $this->lookupRemoteTermUuid($base, $host, $user, $pass, $vocab, $name);
      if ($uuid !== '') {
        $existing++;
        continue;
      }
      $createdUuid = $this->createRemoteTerm($base, $host, $user, $pass, $vocab, $name);
      if ($createdUuid !== '') {
        $created++;
      }
      else {
        $failed++;
        $this->io()->warning("Failed creating remote term {$vocab}/{$name}");
      }
    }

    $summary = "sync-taxonomy site={$site} vocab={$vocab} checked={$checked} existing={$existing} created={$created} failed={$failed}";
    if ($failed > 0) {
      $this->io()->warning($summary);
      $this->drupalLogger->warning($summary);
      return 1;
    }
    $this->io()->success($summary);
    $this->drupalLogger->notice($summary);
    return 0;
  }

  /**
   * Save dispatch status + note on a Ready Article node (Hub/Main).
   */
  private function markDispatch(Node $ready, string $status, string $note): void {
    if ($ready->hasField('field_dispatch_status')) {
      $ready->set('field_dispatch_status', $status);
    }
    if ($ready->hasField('field_dispatch_note')) {
      $ready->set('field_dispatch_note', $note);
    }

    try {
      $ready->save();
    }
    catch (\Throwable $e) {
      $this->drupalLogger->error('markDispatch failed for Ready @nid: @msg', [
        '@nid' => $ready->id(),
        '@msg' => $e->getMessage(),
      ]);
    }
  }

  // ---------------------------------------------------------------------------
  // PROMOTE RAW -> READY
  // ---------------------------------------------------------------------------

  /**
   * Promote a Raw Item into Ready Article FO/NO nodes (creates nodes if missing).
   *
   * STABILITY RULES:
   * - If RAW has empty source HTML: quarantine RAW (ignore + delete/clear readies).
   * - READY always receives RAW source fields.
   *
   * @command myshop:promote-raw
   * @usage myshop:promote-raw 431
   * @option force Force (re)create Ready nodes even if references already exist
   * @aliases ms-promote
   */
  public function promoteRaw(int $nid, array $options = ['force' => FALSE]): void {
    $force = (bool) ($options['force'] ?? FALSE);

    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    /** @var \Drupal\node\Entity\Node|null $raw */
    $raw = $storage->load($nid);

    if (!$raw || $raw->bundle() !== 'raw_item') {
      $this->io()->error("Node $nid not found or not a raw_item.");
      return;
    }

    $target = $raw->hasField('field_ai_target') ? ($raw->get('field_ai_target')->value ?? '') : '';
    $target = strtolower(trim((string) $target));
    if ($target === '-' || $target === 'none') {
      $target = '';
    }

    // HARD RULE A: no content => quarantine (ignore + cleanup).
    $src = $this->getRawSource($raw);
    if (trim($src['html']) === '') {
      $this->quarantineEmptyRaw($raw, 'RAW has empty field_original_html/body. Skipping promotion.');
      return;
    }

    if ($target === '' || $target === 'ignore') {
      $this->io()->note("Raw Item $nid: target='$target' → nothing to promote.");
      return;
    }

    // Semantic dedup (cross-feed/time): block duplicates before READY creation.
    $fp = $this->buildRawSemanticFingerprint($raw, $src);
    if ($raw->hasField('field_source_fingerprint') && $fp['soft'] !== '') {
      $raw->set('field_source_fingerprint', $fp['soft']);
    }
    if ($raw->hasField('field_dedupe_hash') && $fp['strong'] !== '') {
      $currentHash = trim((string) ($raw->get('field_dedupe_hash')->value ?? ''));
      if ($currentHash === '' || !str_starts_with($currentHash, 'mid:')) {
        $raw->set('field_dedupe_hash', $fp['strong']);
      }
    }
    if ($this->isSemanticDedupEnabled()) {
      $duplicateOf = $this->findRawDuplicateByFingerprint((int) $raw->id(), $fp['strong'], $fp['soft']);
      if ($duplicateOf > 0) {
        $this->markRawDuplicate($raw, $duplicateOf, $fp);
        $msg = "Duplicate blocked for Raw {$nid}; duplicate_of={$duplicateOf}.";
        $this->io()->warning($msg);
        $this->drupalLogger->warning($msg);
        return;
      }
    }

    $needFo = in_array($target, ['fo', 'both'], TRUE);
    $needNo = in_array($target, ['no', 'both'], TRUE);

    $existingFo = ($raw->hasField('field_field_ready_fo') && !$raw->get('field_field_ready_fo')->isEmpty())
      ? (int) $raw->get('field_field_ready_fo')->target_id
      : 0;

    $existingNo = ($raw->hasField('field_ready_no') && !$raw->get('field_ready_no')->isEmpty())
      ? (int) $raw->get('field_ready_no')->target_id
      : 0;

    // Helper: copy fields if present.
    $copyIf = function(Node $srcNode, Node $dst, string $field): void {
      if (!$dst->hasField($field)) {
        return;
      }
      if (!$srcNode->hasField($field) || $srcNode->get($field)->isEmpty()) {
        return;
      }
      $dst->set($field, $srcNode->get($field)->getValue());
    };

    // Helper: reset OpenAI batch fields.
    $resetBatch = function(Node $n): void {
      $setEmpty = function(string $f) use ($n): void {
        if ($n->hasField($f)) {
          $n->set($f, NULL);
        }
      };
      $setEmpty('field_openai_batch_id');
      $setEmpty('field_openai_batch_input_file_id');
      $setEmpty('field_openai_batch_output_file_i');
      $setEmpty('field_openai_batch_error');
      $setEmpty('field_openai_batch_error_file');
      $setEmpty('field_openai_batch_result');
      if ($n->hasField('field_openai_batch_attempts')) {
        $n->set('field_openai_batch_attempts', 0);
      }
      if ($n->hasField('field_openai_batch_status')) {
        $n->set('field_openai_batch_status', 'new');
      }
    };

    // --- FO ---
    if ($needFo) {
      if ($existingFo && !$force) {
        $this->io()->note("FO already exists for Raw $nid (ready_fo=$existingFo). Skipping (use --force to recreate).");
      }
      else {
        if ($existingFo && $force) {
          $old = $storage->load($existingFo);
          if ($old) {
            $old->delete();
          }
          $existingFo = 0;
          if ($raw->hasField('field_field_ready_fo')) {
            $raw->set('field_field_ready_fo', NULL);
          }
        }

        $readyFo = Node::create([
          'type' => 'ready_article_fo',
          'title' => ($src['title'] !== '' ? $src['title'] : "Ready FO from Raw $nid"),
          'status' => 1,
        ]);

        // HARD RULE B: always set raw source into READY.
        if ($readyFo->hasField('field_original_title')) {
          $readyFo->set('field_original_title', $src['title']);
        }
        if ($readyFo->hasField('field_original_html')) {
          $readyFo->set('field_original_html', $src['html']);
        }

        // Copy other metadata if present.
        $copyIf($raw, $readyFo, 'field_original_summary');
        $copyIf($raw, $readyFo, 'field_original_link');
        $copyIf($raw, $readyFo, 'field_lead_media');
        $copyIf($raw, $readyFo, 'field_source');

        if ($readyFo->hasField('field_source_raw_item')) {
          $readyFo->set('field_source_raw_item', ['target_id' => $raw->id()]);
        }

        $resetBatch($readyFo);
        $readyFo->save();

        if ($raw->hasField('field_field_ready_fo')) {
          $raw->set('field_field_ready_fo', ['target_id' => $readyFo->id()]);
        }

        $this->io()->success("Created ready_article_fo nid=".$readyFo->id()." for Raw $nid.");
      }
    }

    // --- NO ---
    if ($needNo) {
      if ($existingNo && !$force) {
        $this->io()->note("NO already exists for Raw $nid (ready_no=$existingNo). Skipping (use --force to recreate).");
      }
      else {
        if ($existingNo && $force) {
          $old = $storage->load($existingNo);
          if ($old) {
            $old->delete();
          }
          $existingNo = 0;
          if ($raw->hasField('field_ready_no')) {
            $raw->set('field_ready_no', NULL);
          }
        }

        $readyNo = Node::create([
          'type' => 'ready_article_no',
          'title' => ($src['title'] !== '' ? $src['title'] : "Ready NO from Raw $nid"),
          'status' => 1,
        ]);

        // HARD RULE B: always set raw source into READY.
        if ($readyNo->hasField('field_original_title')) {
          $readyNo->set('field_original_title', $src['title']);
        }
        if ($readyNo->hasField('field_original_html')) {
          $readyNo->set('field_original_html', $src['html']);
        }

        // Copy other metadata if present.
        $copyIf($raw, $readyNo, 'field_original_summary');
        $copyIf($raw, $readyNo, 'field_original_link');
        $copyIf($raw, $readyNo, 'field_lead_media');
        $copyIf($raw, $readyNo, 'field_source');

        if ($readyNo->hasField('field_source_raw_item')) {
          $readyNo->set('field_source_raw_item', ['target_id' => $raw->id()]);
        }

        $resetBatch($readyNo);
        $readyNo->save();

        if ($raw->hasField('field_ready_no')) {
          $raw->set('field_ready_no', ['target_id' => $readyNo->id()]);
        }

        $this->io()->success("Created ready_article_no nid=".$readyNo->id()." for Raw $nid.");
      }
    }

    $raw->save();
    $this->io()->note("Raw $nid updated with ready references.");
  }

  // ---------------------------------------------------------------------------
  // GENERATE READY (DIRECT) with PREFERRED 550–650 (ACCEPT 380–750) (auto-repair)
  // ---------------------------------------------------------------------------

  /**
   * Generate a Ready Article immediately (synchronous OpenAI call).
   *
   * @command myshop:generate-ready-now
   * @usage myshop:generate-ready-now 439 --model=gpt-4o-mini
   * @option model OpenAI model
   * @option dry-run Do not save node, just print parsed result lengths.
   * @aliases ms-gen
   */
  public function generateReadyNow($nid, array $options = ['model' => 'gpt-4o-mini', 'dry-run' => FALSE]): void {
    // Drush often passes arguments as strings (e.g. "758"). With strict_types=1,
    // accepting only int triggers a TypeError. Normalize here.
    $nid = (int) trim((string) $nid);
    if ($nid <= 0) {
      $this->io()->error("Invalid nid. Must be a positive integer.");
      return;
    }

    $dry = (bool) ($options['dry-run'] ?? FALSE);
    $model = (string) ($options['model'] ?? 'gpt-4o-mini');

    /** @var \Drupal\node\Entity\Node|null $n */
    $n = Node::load($nid);
    if (!$n || !in_array($n->bundle(), ['ready_article_fo', 'ready_article_no'], TRUE)) {
      $this->io()->error("nid=$nid not found or not a Ready Article (FO/NO).");
      return;
    }

    // API key (Drupal Key repository preferred; env fallback only if empty).
    $key = $this->getOpenAiApiKey();
    if ($key === '') {
      $this->io()->error("Missing OpenAI API key. Ensure key.openai_api_key is configured to read /run/secrets/openai_api_key (or set OPENAI_API_KEY as a fallback).");
      return;
    }
    if ($this->isOpenaiBillingBlocked()) {
      $msg = 'OpenAI unavailable: insufficient_quota';
      $this->io()->warning($msg);
      if (!$dry) {
        if ($n->hasField('field_openai_batch_status')) {
          $n->set('field_openai_batch_status', 'failed');
        }
        if ($n->hasField('field_openai_batch_error')) {
          $n->set('field_openai_batch_error', $msg);
        }
        $n->save();
      }
      return;
    }
    if ($this->isOpenaiCircuitBreakerOpen()) {
      $cb = $this->getOpenaiCircuitBreakerState();
      $untilIso = gmdate('Y-m-d\\TH:i:s\\Z', (int) $cb['until']);
      $msg = 'OpenAI circuit breaker active until ' . $untilIso . ($cb['reason'] !== '' ? ' reason=' . $cb['reason'] : '');
      $this->io()->warning($msg);
      if (!$dry) {
        if ($n->hasField('field_openai_batch_status')) {
          $n->set('field_openai_batch_status', 'failed');
        }
        if ($n->hasField('field_openai_batch_error')) {
          $n->set('field_openai_batch_error', $msg);
        }
        if ($n->hasField('field_openai_batch_attempts')) {
          $cur = (int) ($n->get('field_openai_batch_attempts')->value ?? 0);
          $n->set('field_openai_batch_attempts', $cur + 1);
        }
        $n->save();
      }
      return;
    }

    $isFo = ($n->bundle() === 'ready_article_fo');
    $tz = new \DateTimeZone('Europe/Berlin');
    $today = (new \DateTimeImmutable('now', $tz))->format('F j, Y');

    $origHtml = $n->hasField('field_original_html') ? (string) ($n->get('field_original_html')->value ?? '') : '';
    $origTitle = $n->hasField('field_original_title') ? (string) ($n->get('field_original_title')->value ?? '') : '';
    $origLink = '';
    if ($n->hasField('field_original_link') && !$n->get('field_original_link')->isEmpty()) {
      $origLink = (string) ($n->get('field_original_link')->uri ?? '');
    }
    $sourceInfo = $this->assessSourceSubstance($isFo, $origHtml);

    if (trim($origHtml) === '') {
      $msg = "nid=$nid has empty field_original_html, cannot generate.";
      $this->io()->error($msg);
      if ($n->hasField('field_openai_batch_error')) {
        $n->set('field_openai_batch_error', $msg);
      }
      if (!$dry && $n->hasField('field_openai_batch_status')) {
        $n->set('field_openai_batch_status', 'failed');
        $n->save();
      }
      return;
    }

    $sourceTooThin = !$sourceInfo['ok'];
    $sourceNote = '';
    if ($sourceTooThin) {
      $sourceNote = "Source thin signal (source_words={$sourceInfo['source_words']}, cleaned_chars={$sourceInfo['cleaned_chars']}, required_words={$sourceInfo['min_words']}, required_chars={$sourceInfo['min_chars']}).";
      $this->io()->warning($sourceNote . " Proceeding in freedom-first mode and marking needs_review.");
    }

    if (!$dry && $n->hasField('field_openai_batch_status')) {
      $n->set('field_openai_batch_status', 'in_progress');
      $n->save();
    }

    $system = $isFo
      ? "You are a senior B2B journalist for fairsonline.org."
      : "You are an experienced consumer magazine editor for newsonline24.com.";

    $userBase = ($isFo
      ? "Write a professional B2B news article based ONLY on the source below.\n"
      : "Write a friendly consumer news/lifestyle article based ONLY on the source below.\n"
    );

    $userBase .= "Return a JSON object with EXACT keys:\n";
    $userBase .= "ai_title, body, meta_description, seo_keywords\n\n";
    $userBase .= "Format contract (strict):\n";
    $userBase .= "- body is plain text only (no HTML tags)\n";
    $userBase .= "- body line 1 is the title line\n";
    $userBase .= "- body line 2 starts with dateline:\n";
    $userBase .= "  SHERIDAN, WYOMING – {$today} – [first sentence continues]\n";
    $hardLimits = $this->getWordLimits(!$isFo);
    $minWords = (int) $hardLimits['min'];
    $maxWords = (int) $hardLimits['max'];
    $preferredMin = $isFo ? 500 : 550;
    $preferredMax = 650;
    $userBase .= "- preferred length: {$preferredMin}–{$preferredMax} words\n";
    $userBase .= "- acceptable length: {$minWords}–{$maxWords} words (count excludes taxonomy/keywords lines)\n";
    $userBase .= "- Keep claims grounded in SOURCE content.\n";
    $userBase .= "- You may internally extract key source facts before drafting.\n";
    $userBase .= "- Avoid introducing unsupported numeric claims.\n";
    $userBase .= "- Avoid filler phrases such as: industry observers, in today's fast-paced world, this exciting development, redefining the future, notable surge.\n";
    $userBase .= "- Use a clear editorial headline, not a PR headline: specific, search-friendly, and free of hype.\n";
    $userBase .= "- Keep an editorial, readable voice.\n";
    $userBase .= "- Include at least three H5-style subheads as lines starting with \"##### \".\n";
    $userBase .= "- Include at least one bullet list with lines starting with \"- \".\n";
    $userBase .= "- One subhead must be " . ($isFo ? "Business impact" : "Why it matters") . " and explain market, user, or operational context using only source-grounded facts.\n";
    $userBase .= "- Add a short structured list with 3-5 source-grounded takeaways, requirements, or implications.\n";
    $userBase .= "- Do not sound like a press release: avoid boasts, slogans, and company self-praise.\n";
    $userBase .= "- Do not output markdown wrappers, code fences, or extra JSON in body.\n\n";
    $userBase .= $this->getStyleProfileInstructions($isFo) . "\n\n";
    $userBase .= "Original title: {$origTitle}\n";
    $userBase .= "Original link: {$origLink}\n";
    $userBase .= "Original source (HTML/text):\n";
    $userBase .= $origHtml;

    /** @var \GuzzleHttp\ClientInterface $http */
    $http = \Drupal::httpClient();

    $maxTries = 3; // 1 initial + up to 2 repairs
    $try = 0;

    $aiTitle = '';
    $body = '';
    $meta = '';
    $keywords = '';
    $lastErr = '';
    $saveWithEditorialIssues = FALSE;

    while ($try < $maxTries) {
      $try++;

      $inputUser = $userBase;

      if ($try > 1) {
        $reasonText = $lastErr !== '' ? $lastErr : 'quality guidance';
        $inputUser = "RETRY FIX: Improve the draft while keeping source fidelity.\n";
        $inputUser .= "Failure reason: {$reasonText}\n";
        $inputUser .= "Return ONLY valid JSON with keys: ai_title, body, meta_description, seo_keywords.\n";
        $inputUser .= "Keep claims source-grounded, avoid filler phrases, and aim for {$preferredMin}-{$preferredMax} words.\n";
        $inputUser .= "Hard rule: never return below {$minWords} words.\n";
        $inputUser .= "Keep BODY plain text only (no HTML tags).\n";
        $inputUser .= "Repair structure if needed: keep at least three \"#####\" subheads, keep one " . ($isFo ? "Business impact" : "Why it matters") . " section, keep at least one \"-\" bullet list, and remove PR-style hype.\n\n";
        $inputUser .= $this->getStyleProfileInstructions($isFo) . "\n\n";
        $inputUser .= "Original link: {$origLink}\n";
        $inputUser .= "SOURCE (HTML/text):\n{$origHtml}\n\n";
        $inputUser .= "PREVIOUS DRAFT BODY (PLAIN TEXT OR HTML):\n{$body}\n";
      }

      try {
        $resp = $http->request('POST', 'https://api.openai.com/v1/responses', [
          'headers' => [
            'Authorization' => "Bearer {$key}",
            'Content-Type' => 'application/json',
          ],
          'json' => [
            'model' => $model,
            'input' => [
              ['role' => 'system', 'content' => $system],
              ['role' => 'user', 'content' => $inputUser],
            ],
            'text' => [
              'format' => ['type' => 'json_object'],
            ],
          ],
          'timeout' => 120,
        ]);
      }
      catch (RequestException $e) {
        $code = $e->getResponse() ? (int) $e->getResponse()->getStatusCode() : 0;
        $msg = trim((string) $e->getMessage());
        $respBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : '';
        $reasonText = trim($msg . ' ' . $respBody);
        if ($code === 429 && $this->isQuotaExhaustedReason($reasonText)) {
          $this->setOpenaiBillingBlocked(TRUE, 'insufficient_quota');
          $trip = $this->tripOpenaiCircuitBreaker('insufficient_quota');
          $untilIso = gmdate('Y-m-d\\TH:i:s\\Z', (int) $trip['until']);
          $lastErr = "OpenAI request failed: insufficient_quota; circuit_breaker_until={$untilIso}";
          break;
        }
        if ($code === 429 || $code >= 500) {
          $trip = $this->tripOpenaiCircuitBreaker('http_' . $code);
          $untilIso = gmdate('Y-m-d\\TH:i:s\\Z', (int) $trip['until']);
          $lastErr = "OpenAI request failed: http_{$code} {$msg}; circuit_breaker_until={$untilIso}";
        }
        else {
          $lastErr = "OpenAI request failed: http_{$code} {$msg}";
        }
        break;
      }
      catch (\Throwable $e) {
        $lastErr = "OpenAI request failed: " . $e->getMessage();
        break;
      }

      $rawResp = (string) $resp->getBody();
      $data = json_decode($rawResp, TRUE);
      $jsonText = is_array($data) ? $this->extractResponsesOutputText($data) : NULL;

      if (!$jsonText) {
        $lastErr = "Could not extract JSON text from OpenAI response.";
        break;
      }

      $out = json_decode($jsonText, TRUE);
      if (!is_array($out)) {
        $lastErr = "Model did not return valid JSON object.";
        break;
      }

      $aiTitle = (string) ($out['ai_title'] ?? '');
      $body = (string) ($out['body'] ?? '');
      $meta = (string) ($out['meta_description'] ?? '');
      $keywords = (string) ($out['seo_keywords'] ?? '');

      if (trim($body) === '') {
        $lastErr = 'Generated empty body.';
        if ($try < $maxTries) {
          continue;
        }
        break;
      }

      $body_words = $this->countBodyWords($body);
      $this->io()->note("Parsed: ai_title_len=".strlen($aiTitle)." body_words=".$body_words." meta_len=".strlen($meta)." kw_len=".strlen($keywords));
      $quality = $this->evaluateEditorialQuality($body, $origHtml, $isFo, $today);
      $factsCount = (int) ($quality['facts_count'] ?? 0);
      $minFacts = (int) ($quality['min_facts'] ?? 0);
      $fluffHits = (int) ($quality['fluff_hits'] ?? 0);
      $structureH5 = (int) ($quality['h5_count'] ?? 0);
      $bulletCount = (int) ($quality['bullet_lists'] ?? 0);
      $sourceOverlap = (float) ($quality['source_overlap_pct'] ?? 0.0);
      $this->io()->note("Quality gate: facts={$factsCount}/{$minFacts} fluff_hits={$fluffHits} h5={$structureH5} bullets={$bulletCount} overlap=" . round($sourceOverlap, 1) . "%");

      $signals = [];
      if ($factsCount < $minFacts) {
        $signals[] = "minimum_facts_signal ({$factsCount}/{$minFacts})";
      }
      $missingNumbers = is_array($quality['numbers_missing'] ?? NULL) ? $quality['numbers_missing'] : [];
      if (!empty($missingNumbers)) {
        $signals[] = 'numbers_warning_not_in_source (' . implode(', ', array_slice($missingNumbers, 0, 8)) . ')';
      }
      if ($body_words < $minWords || $body_words > $maxWords) {
        $signals[] = "wordcount_out_of_target ({$body_words}/{$minWords}-{$maxWords})";
      }
      if ($sourceTooThin && $sourceNote !== '') {
        $signals[] = $sourceNote;
      }
      if (!empty($signals)) {
        $this->io()->note('Quality signals: ' . implode('; ', $signals));
      }

      $issues = is_array($quality['issues'] ?? NULL) ? $quality['issues'] : [];
      $belowMinWords = $body_words < $minWords;
      if ($belowMinWords) {
        $lastErr = "below_min_words ({$body_words}<{$minWords})";
        if ($try < $maxTries) {
          $this->io()->note("Retrying: {$lastErr}");
          continue;
        }
      }
      elseif (!empty($issues)) {
        $lastErr = 'Editorial quality note: ' . implode('; ', $issues);
      }
      else {
        $lastErr = '';
      }
      break;
    }

    if ($lastErr !== '') {
      $isTechnical = str_starts_with($lastErr, 'OpenAI request failed:')
        || str_starts_with($lastErr, 'Could not extract JSON text from OpenAI response.')
        || str_starts_with($lastErr, 'Model did not return valid JSON object.');
      if ($isTechnical) {
        $this->io()->error($lastErr);
      }
      else {
        $this->io()->warning($lastErr . " Marking node as needs_review.");
      }
      if ($n->hasField('field_openai_batch_error')) {
        $n->set('field_openai_batch_error', $lastErr);
      }
      if (!$dry) {
        if ($n->hasField('field_openai_batch_status')) {
          $n->set('field_openai_batch_status', $isTechnical ? 'failed' : 'imported');
        }
        if (!$isTechnical && $n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'needs_review');
        }
        if ($n->hasField('field_openai_batch_attempts')) {
          $cur = (int) ($n->get('field_openai_batch_attempts')->value ?? 0);
          $n->set('field_openai_batch_attempts', $cur + 1);
        }
        $n->save();
      }
      if ($isTechnical || trim($body) === '') {
        return;
      }
      $saveWithEditorialIssues = TRUE;
    }

    if ($dry) {
      return;
    }

    // Final editorial finish (site-specific, deterministic, no new factual claims).
    $body = $this->applyPublishFinish($body, $isFo);
    $meta = $this->polishMetaDescription($meta, $isFo, ($aiTitle !== '' ? $aiTitle : $origTitle), $body);
    $keywords = $this->polishSeoKeywords($keywords, $isFo, ($aiTitle !== '' ? $aiTitle : $origTitle), $body);

    if ($n->hasField('field_ai_title')) {
      $n->set('field_ai_title', $aiTitle);
    }
    $existingTitle = trim((string) $n->getTitle());
    $normalizedTitle = strtolower($existingTitle);
    $originalTitle = $n->hasField('field_original_title') ? trim((string) ($n->get('field_original_title')->value ?? '')) : '';
    $isPlaceholderTitle = in_array($normalizedTitle, ['(no title)', 'no title', 'untitled'], TRUE);
    $isOriginalCarryover = ($existingTitle !== '' && $originalTitle !== '' && $existingTitle === $originalTitle);
    if (trim($aiTitle) !== '' && ($existingTitle === '' || $isPlaceholderTitle || $isOriginalCarryover)) {
      $n->setTitle(trim($aiTitle));
    }
    $ownerId = (int) $n->getOwnerId();
    if ($ownerId <= 0) {
      $n->setOwnerId($this->getPreferredEditorUid());
    }

    if ($n->hasField('body')) {
      // Force full replacement so generate never "patches" existing body text.
      $n->set('body', NULL);
      $n->set('body', [
        'value' => $body,
        'format' => 'basic_html',
      ]);
    }

    if ($n->hasField('field_meta_description')) {
      $n->set('field_meta_description', $meta);
    }
    if ($n->hasField('field_seo_keywords')) {
      $n->set('field_seo_keywords', $keywords);
    }
    if ($n->hasField('field_learn_more')) {
      $learnMore = '';
      if (!$n->get('field_learn_more')->isEmpty()) {
        $existing = $n->get('field_learn_more')->first();
        $learnMore = trim((string) ($existing ? $existing->uri : ''));
      }
      if ($learnMore === '') {
        $learnMore = trim((string) $origLink);
      }
      $learnMore = $this->sanitizeLearnMoreUrl($learnMore, $origLink);
      if ($learnMore !== '') {
        $n->set('field_learn_more', [
          'uri' => $learnMore,
          'title' => 'Learn more',
          'options' => [],
        ]);
      }
      else {
        $n->set('field_learn_more', []);
      }
    }
    $tax = $this->applyRequiredTaxonomyForReady($n, $isFo, $body, $origHtml, $origTitle, $key, $model);

    if ($n->hasField('field_openai_last_model')) {
      $n->set('field_openai_last_model', $model);
    }
    if ($n->hasField('field_openai_mode')) {
      $n->set('field_openai_mode', 'direct');
    }
    if ($n->hasField('field_openai_batch_status')) {
      $n->set('field_openai_batch_status', 'imported');
    }

    if (!$saveWithEditorialIssues) {
      foreach (['field_openai_batch_error', 'field_openai_batch_error_file'] as $f) {
        if ($n->hasField($f)) {
          $n->set($f, NULL);
        }
      }
    }
    else {
      if ($n->hasField('field_dispatch_status')) {
        $n->set('field_dispatch_status', 'needs_review');
      }
      if ($n->hasField('field_openai_batch_error')) {
        $n->set('field_openai_batch_error', $lastErr);
      }
    }
    $leadLock = $this->enforceLeadMediaLock($n);
    if (!empty($leadLock['was_missing']) && $n->hasField('field_dispatch_status')) {
      $n->set('field_dispatch_status', 'needs_review');
    }
    if (!empty($leadLock['was_missing']) && $n->hasField('field_image_status')) {
      // Missing source image should remain visibly reviewable even with placeholder.
      $n->set('field_image_status', 'image_pending');
    }
    if (!empty($leadLock['was_missing']) && $n->hasField('field_dispatch_note')) {
      $src = (string) ($leadLock['source'] ?? 'unknown');
      if (!empty($leadLock['has_media'])) {
        $n->set('field_dispatch_note', "Lead media was missing and repaired ({$src}). Manual review required.");
      }
      else {
        $n->set('field_dispatch_note', 'Lead media missing after generate. Manual review required.');
      }
    }
    if (!empty($tax['missing_required']) && $n->hasField('field_dispatch_status')) {
      $n->set('field_dispatch_status', 'needs_review');
    }
    if (!empty($tax['missing_required']) && $n->hasField('field_dispatch_note')) {
      $baseNote = (string) ($n->get('field_dispatch_note')->value ?? '');
      $suffix = 'Missing required taxonomy: ' . implode(', ', $tax['missing_required']) . '.';
      $n->set('field_dispatch_note', trim($baseNote . ' ' . $suffix));
    }

    $n->save();
    if ($saveWithEditorialIssues) {
      $this->io()->note("Generated content for nid=$nid with editorial issues; set needs_review.");
    }
    else {
      $this->io()->success("Generated content for nid=$nid (".$n->bundle().") and set batch_status=imported.");
    }
  }

  /**
   * Deterministic editorial quality gate for READY output.
   */
  private function evaluateEditorialQuality(string $bodyHtml, string $sourceHtml, bool $isFo, string $today): array {
    $bodyText = trim(preg_replace('/\s+/', ' ', strip_tags($bodyHtml)) ?? '');
    $sourceText = trim(preg_replace('/\s+/', ' ', strip_tags($sourceHtml)) ?? '');

    $issues = [];
    $sourceWords = str_word_count($sourceText);
    if ($isFo) {
      $minFacts = $sourceWords < 320 ? 3 : 5;
    }
    else {
      $minFacts = $sourceWords < 260 ? 3 : 4;
    }
    $factsCount = $this->countSourceAnchoredFacts($bodyText, $sourceText);

    $fluffPhrases = [
      'industry observers',
      "in today's fast-paced world",
      'this exciting development',
      'redefining the future',
      'notable surge',
    ];
    $prPhrases = [
      'is excited to announce',
      'proud to announce',
      'leading provider',
      'cutting-edge',
      'best-in-class',
      'world-class',
      'groundbreaking',
      'revolutionary',
      'game-changing',
    ];
    $bodyLc = strtolower($bodyText);
    $fluffHits = 0;
    foreach ($fluffPhrases as $phrase) {
      if (strpos($bodyLc, $phrase) !== FALSE) {
        $fluffHits++;
      }
    }
    if ($fluffHits > 0) {
      $issues[] = "fluff_phrases_detected ({$fluffHits})";
    }

    $prHits = 0;
    foreach ($prPhrases as $phrase) {
      if (strpos($bodyLc, $phrase) !== FALSE) {
        $prHits++;
      }
    }
    if ($prHits > 0) {
      $issues[] = "press_release_tone_detected ({$prHits})";
    }

    $h5Count = $this->countH5LikeSections($bodyHtml);
    if ($h5Count < 3) {
      $issues[] = "weak_structure_h5 ({$h5Count}<3)";
    }

    $bulletLists = $this->countBulletListsLike($bodyHtml);
    if ($bulletLists < 1) {
      $issues[] = 'missing_bullet_list';
    }

    $requiredAngle = $isFo ? 'business impact' : 'why it matters';
    if (strpos(strtolower($bodyHtml), $requiredAngle) === FALSE) {
      $issues[] = 'missing_unique_angle_section';
    }

    $sourceOverlapPct = $this->calculateNormalizedSimilarity($bodyText, $sourceText);
    if ($sourceOverlapPct >= 88.0) {
      $issues[] = 'source_copy_too_close (' . round($sourceOverlapPct, 1) . '%)';
    }

    $inventedNumbers = $this->detectNumbersMissingFromSource($bodyText, $sourceText, $sourceHtml, $today);

    return [
      'pass' => empty($issues),
      'issues' => $issues,
      'facts_count' => $factsCount,
      'min_facts' => $minFacts,
      'fluff_hits' => $fluffHits,
      'pr_hits' => $prHits,
      'h5_count' => $h5Count,
      'bullet_lists' => $bulletLists,
      'source_overlap_pct' => $sourceOverlapPct,
      'numbers_missing' => $inventedNumbers,
    ];
  }

  /**
   * Count H5-like sections in HTML or plain-text draft.
   */
  private function countH5LikeSections(string $body): int {
    preg_match_all('/<h5\b[^>]*>/i', $body, $h5Matches);
    $htmlCount = count($h5Matches[0] ?? []);
    if ($htmlCount > 0) {
      return $htmlCount;
    }
    preg_match_all('/^\s*#{5}\s+\S+/m', $body, $plainMatches);
    return count($plainMatches[0] ?? []);
  }

  /**
   * Count list blocks in HTML or plain-text draft.
   */
  private function countBulletListsLike(string $body): int {
    preg_match_all('/<(?:ul|ol)\b[^>]*>/i', $body, $listMatches);
    $htmlCount = count($listMatches[0] ?? []);
    if ($htmlCount > 0) {
      return $htmlCount;
    }

    $lines = preg_split('/\R/', $body) ?: [];
    $blocks = 0;
    $inList = FALSE;
    foreach ($lines as $line) {
      $isBullet = preg_match('/^\s*[-*]\s+\S+/', (string) $line) === 1;
      if ($isBullet) {
        if (!$inList) {
          $blocks++;
          $inList = TRUE;
        }
      }
      else {
        $inList = FALSE;
      }
    }
    return $blocks;
  }

  /**
   * Counts concrete, source-anchored fact-like sentences.
   */
  private function countSourceAnchoredFacts(string $bodyText, string $sourceText): int {
    preg_match_all('/\b[A-Za-z][A-Za-z0-9\-]{4,}\b/', strtolower($sourceText), $m);
    $stop = [
      'about','after','again','against','their','there','these','those','which','while','where','would','could','should','because','before','during','under','between','through','without','within','today','company','group','article','source','reported','reporting',
    ];
    $sourceTokens = [];
    foreach ($m[0] as $tok) {
      if (!in_array($tok, $stop, TRUE)) {
        $sourceTokens[$tok] = TRUE;
      }
    }

    $sentences = preg_split('/(?<=[\.!?])\s+/', $bodyText) ?: [];
    $count = 0;
    foreach ($sentences as $sentence) {
      $s = trim($sentence);
      if (strlen($s) < 40) {
        continue;
      }
      $hasAnchor = FALSE;
      foreach (array_keys($sourceTokens) as $tok) {
        if (stripos($s, $tok) !== FALSE) {
          $hasAnchor = TRUE;
          break;
        }
      }
      if (!$hasAnchor) {
        continue;
      }

      $factSignal = preg_match('/\b(\d{4}|\d+%|\$\d+|January|February|March|April|May|June|July|August|September|October|November|December|announced|launch|launched|partnership|agreement|acquisition|released|introduced|feature|price|priced|CEO|chief|officer|event|conference|opening)\b/i', $s) === 1;
      if ($factSignal) {
        $count++;
      }
    }

    return $count;
  }

  /**
   * Finds numeric tokens in body that are missing from source.
   */
  private function detectNumbersMissingFromSource(string $bodyText, string $sourceText, string $sourceHtml, string $today): array {
    preg_match_all('/\b\d+(?:[\.,]\d+)?\b/', $sourceText, $src);
    $allowed = [];
    foreach ($src[0] as $n) {
      $allowed[$n] = TRUE;
    }
    preg_match_all('/\b\d+(?:[\.,]\d+)?\b/', $sourceHtml, $srcHtml);
    foreach ($srcHtml[0] as $n) {
      $allowed[$n] = TRUE;
    }

    preg_match_all('/\b\d+(?:[\.,]\d+)?\b/', $today, $todayNums);
    foreach ($todayNums[0] as $n) {
      $allowed[$n] = TRUE;
    }

    $bodyWithoutDateline = preg_replace('/SHERIDAN,\s*WYOMING\s*–\s*[^–]+\s*–/i', ' ', $bodyText) ?? $bodyText;
    $bodyWithoutDateline = preg_replace('/\b(?:nid|node)\s*#?\s*\d+\b/i', ' ', $bodyWithoutDateline) ?? $bodyWithoutDateline;
    $bodyWithoutDateline = preg_replace('/\b(?:week|kw)\s+\d+\b/i', ' ', $bodyWithoutDateline) ?? $bodyWithoutDateline;
    $bodyWithoutDateline = preg_replace('/\bQ[1-4]\s+\d{4}\b/i', ' ', $bodyWithoutDateline) ?? $bodyWithoutDateline;
    $bodyWithoutDateline = preg_replace('/\bGDC\s+\d{4}\b/i', ' ', $bodyWithoutDateline) ?? $bodyWithoutDateline;
    preg_match_all('/\b\d+(?:[\.,]\d+)?\b/', $bodyWithoutDateline, $bodyNums);

    $missing = [];
    foreach ($bodyNums[0] as $n) {
      if (strlen($n) <= 2) {
        // Day/time-like short numbers are too noisy to hard-fail.
        continue;
      }
      $asInt = (int) preg_replace('/[^\d]/', '', $n);
      if ($asInt >= 1900 && $asInt <= 2100) {
        continue;
      }
      if (!isset($allowed[$n])) {
        $missing[$n] = TRUE;
      }
    }
    return array_keys($missing);
  }

  /**
   * Applies a relaxed publish-finish pass.
   * Keeps GPT output as-is unless structure is clearly broken.
   */
  private function applyPublishFinish(string $bodyHtml, bool $isFo): string {
    $body = trim($bodyHtml);
    if ($body === '') {
      return $bodyHtml;
    }

    // Convert plain text draft (title + dateline + ##### + bullets) into basic HTML.
    if (!$this->containsHtmlTags($body)) {
      $body = $this->convertPlainTextDraftToHtml($body);
    }

    // Fallback only: normalize if model returned an HTML/text blob with weak structure.
    if (!$this->hasReasonableHtmlStructure($body)) {
      $body = $this->normalizePublishBodyStructure($body);
    }

    // Enforce dateline contract deterministically before downstream validation.
    $body = $this->ensureReviewDateline($body);

    // Safety cleanup: learn-more stays in dedicated field, not in body.
    $body = preg_replace('/<a\b[^>]*>(.*?)<\/a>/is', '$1', $body) ?? $body;
    $body = preg_replace('/https?:\/\/\S+/i', '', $body) ?? $body;
    $body = $this->ensureMinimumH5Subheads($body, $isFo);
    $body = $this->ensureRequiredAngleSection($body, $isFo);
    $body = $this->ensureBulletList($body);
    $body = $this->sanitizeBodyToAllowedTags($body);

    return trim($body);
  }

  /**
   * Ensure body has at least three H5 subheads in relaxed mode.
   */
  private function ensureMinimumH5Subheads(string $bodyHtml, bool $isFo): string {
    $body = trim($bodyHtml);
    if ($body === '') {
      return $bodyHtml;
    }

    preg_match_all('/<h5>\s*<strong>\s*(.*?)\s*<\/strong>\s*<\/h5>/is', $body, $hm);
    $existingHeadings = [];
    foreach (($hm[1] ?? []) as $heading) {
      $existingHeadings[] = strtolower(trim(strip_tags((string) $heading)));
    }
    if (count($existingHeadings) >= 3) {
      return $body;
    }

    preg_match_all('/<p\b[^>]*>.*?<\/p>/is', $body, $m);
    $paras = $m[0] ?? [];
    if (count($paras) < 2) {
      return $body;
    }

    $heads = $isFo
      ? ['Business impact', 'Operational considerations', 'Next steps']
      : ["What's happening", 'Why it matters', 'Quick take'];
    $missingHeads = [];
    foreach ($heads as $head) {
      if (!in_array(strtolower($head), $existingHeadings, TRUE)) {
        $missingHeads[] = $head;
      }
    }
    if (empty($missingHeads)) {
      return $body;
    }

    $slots = [0, (int) floor((count($paras) - 1) / 2), count($paras) - 1];
    $out = '';
    $used = 0;
    foreach ($paras as $idx => $p) {
      $out .= $p . "\n";
      if (in_array($idx, $slots, TRUE) && isset($missingHeads[$used])) {
        $out .= '<h5><strong>' . $missingHeads[$used] . '</strong></h5>' . "\n";
        $used++;
      }
    }

    while (isset($missingHeads[$used])) {
      $out .= '<h5><strong>' . $missingHeads[$used] . '</strong></h5>' . "\n";
      $used++;
    }

    return trim($out) !== '' ? trim($out) : $body;
  }

  /**
   * Ensure the required editorial angle section exists.
   */
  private function ensureRequiredAngleSection(string $bodyHtml, bool $isFo): string {
    $body = trim($bodyHtml);
    if ($body === '') {
      return $bodyHtml;
    }

    $label = $isFo ? 'Business impact' : 'Why it matters';
    if (preg_match('/<h5>\s*<strong>\s*' . preg_quote($label, '/') . '\s*<\/strong>\s*<\/h5>/i', $body)) {
      return $body;
    }

    preg_match_all('/<p\b[^>]*>.*?<\/p>/is', $body, $m);
    $paras = $m[0] ?? [];
    if (count($paras) < 2) {
      return '<h5><strong>' . $label . '</strong></h5>
' . $body;
    }

    $sourcePara = $paras[min(1, count($paras) - 1)];
    $section = '<h5><strong>' . $label . '</strong></h5>' . "\n" . $sourcePara;
    $insertPos = strpos($body, $paras[1]);
    if ($insertPos === FALSE) {
      return $section . "\n" . $body;
    }

    return substr($body, 0, $insertPos) . $section . "\n" . substr($body, $insertPos);
  }

  /**
   * Ensure body includes at least one compact bullet list.
   */
  private function ensureBulletList(string $bodyHtml): string {
    $body = trim($bodyHtml);
    if ($body === '') {
      return $bodyHtml;
    }

    if (preg_match('/<(?:ul|ol)\b/i', $body)) {
      return $body;
    }

    $bullets = array_slice($this->extractBulletCandidates($body, 4), 0, 4);
    $listHtml = $this->buildBulletList($bullets);
    $heading = '<h5><strong>Key takeaways</strong></h5>';

    preg_match_all('/<p\b[^>]*>.*?<\/p>/is', $body, $m);
    $paras = $m[0] ?? [];
    if (count($paras) < 2) {
      return $body . "\n" . $heading . "\n" . $listHtml;
    }

    $anchor = end($paras);
    $insertPos = strpos($body, $anchor);
    if ($insertPos === FALSE) {
      return $body . "\n" . $heading . "\n" . $listHtml;
    }

    return substr($body, 0, $insertPos) . $heading . "\n" . $listHtml . "\n" . substr($body, $insertPos);
  }

  /**
   * Checks whether body already contains usable basic HTML structure.
   */
  private function hasReasonableHtmlStructure(string $body): bool {
    return str_contains($body, '<p>')
      || str_contains($body, '<h5>')
      || str_contains($body, '<ul>')
      || str_contains($body, '<ol>');
  }

  /**
   * Cheap HTML-tag detector used to branch plain-text conversion.
   */
  private function containsHtmlTags(string $body): bool {
    return preg_match('/<\s*\/?\s*[a-z][^>]*>/i', $body) === 1;
  }

  /**
   * Restrict body HTML to the Basic HTML-safe subset used by this pipeline.
   */
  private function sanitizeBodyToAllowedTags(string $body): string {
    $allowed = '<p><br><h5><strong><em><ul><ol><li><a>';
    $safe = strip_tags($body, $allowed);
    // Remove attributes except href on links.
    $safe = preg_replace('/<(?!\/?a\b)([a-z0-9]+)\b[^>]*>/i', '<$1>', $safe) ?? $safe;
    $safe = preg_replace_callback('/<a\b([^>]*)>/i', static function (array $m): string {
      if (preg_match('/href\s*=\s*([\'"])(.*?)\1/i', $m[1], $hm)) {
        $href = trim($hm[2]);
        if (preg_match('/^https?:\/\//i', $href)) {
          return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">';
        }
      }
      return '<a>';
    }, $safe) ?? $safe;
    return $safe;
  }

  /**
   * Normalizes generated body into publish-safe basic HTML structure.
   */
  private function normalizePublishBodyStructure(string $body): string {
    $text = preg_replace('/^\s*#{1,6}\s*/m', '', $body) ?? $body;
    $text = preg_replace('/\r\n?/', "\n", $text) ?? $text;
    $text = trim($text);

    if (stripos($text, '<p>') === FALSE) {
      $dateline = '';
      if (preg_match('/SHERIDAN,\s*WYOMING\s*–\s*[^–\n]+?\s*–/u', $text, $m)) {
        $dateline = trim($m[0]);
        $text = preg_replace('/SHERIDAN,\s*WYOMING\s*–\s*[^–\n]+?\s*–/u', ' ', $text, 1) ?? $text;
      }
      $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
      $sentences = preg_split('/(?<=[\.\!\?])\s+/', $text) ?: [];
      $firstSentence = trim($sentences[0] ?? '');
      if ($firstSentence === '') {
        $firstSentence = 'Latest source-confirmed details are summarized below.';
      }
      if ($dateline !== '') {
        $head = "<p><strong>{$dateline}</strong> {$firstSentence}</p>";
        $text = preg_replace('/^' . preg_quote($firstSentence, '/') . '\s*/u', '', $text, 1) ?? $text;
      }
      else {
        $head = "<p>{$firstSentence}</p>";
        $text = preg_replace('/^' . preg_quote($firstSentence, '/') . '\s*/u', '', $text, 1) ?? $text;
      }

      $parts = [];
      if (trim($text) !== '') {
        foreach (preg_split('/(?<=[\.\!\?])\s+/', trim($text)) as $s) {
          $s = trim($s);
          if ($s !== '') {
            $parts[] = "<p>{$s}</p>";
          }
        }
      }
      $text = $head . "\n" . implode("\n", $parts);
    }

    return trim($text);
  }

  /**
   * Convert plain text output (title/dateline/h5/bullets) to Basic HTML.
   */
  private function convertPlainTextDraftToHtml(string $text): string {
    $raw = str_replace(["\r\n", "\r"], "\n", trim($text));
    if ($raw === '') {
      return $text;
    }

    $lines = preg_split('/\n+/', $raw) ?: [];
    $out = [];
    $paragraph = [];
    $listItems = [];
    $titleDone = FALSE;

    $flushParagraph = static function () use (&$paragraph, &$out): void {
      if (empty($paragraph)) {
        return;
      }
      $joined = trim(implode(' ', $paragraph));
      if ($joined !== '') {
        $out[] = '<p>' . htmlspecialchars($joined, ENT_QUOTES) . '</p>';
      }
      $paragraph = [];
    };
    $flushList = static function () use (&$listItems, &$out): void {
      if (empty($listItems)) {
        return;
      }
      $list = '<ul>';
      foreach ($listItems as $item) {
        $list .= '<li>' . htmlspecialchars(trim($item), ENT_QUOTES) . '</li>';
      }
      $list .= '</ul>';
      $out[] = $list;
      $listItems = [];
    };

    foreach ($lines as $lineRaw) {
      $line = trim((string) $lineRaw);
      if ($line === '') {
        $flushParagraph();
        $flushList();
        continue;
      }

      if (!$titleDone) {
        $title = preg_replace('/^\s*#+\s*/', '', $line) ?? $line;
        $out[] = '<h1>' . htmlspecialchars(trim($title), ENT_QUOTES) . '</h1>';
        $titleDone = TRUE;
        continue;
      }

      if (preg_match('/^\s*#{5}\s+(.+)$/', $line, $m)) {
        $flushParagraph();
        $flushList();
        $out[] = '<h5><strong>' . htmlspecialchars(trim((string) $m[1]), ENT_QUOTES) . '</strong></h5>';
        continue;
      }

      if (preg_match('/^\s*[-*]\s+(.+)$/', $line, $m)) {
        $flushParagraph();
        $listItems[] = (string) $m[1];
        continue;
      }

      if (preg_match('/^SHERIDAN,\s*WYOMING\s*[–-]\s*([^–\n]+)\s*[–-]\s*(.*)$/u', $line, $m)) {
        $flushParagraph();
        $flushList();
        $datePart = trim((string) $m[1]);
        $rest = trim((string) $m[2]);
        $p = '<p><strong>SHERIDAN, WYOMING – ' . htmlspecialchars($datePart, ENT_QUOTES) . ' –</strong>';
        if ($rest !== '') {
          $p .= ' ' . htmlspecialchars($rest, ENT_QUOTES);
        }
        $p .= '</p>';
        $out[] = $p;
        continue;
      }

      if (preg_match('/^SHERIDAN,\s*WYOMING/i', $line)) {
        $flushParagraph();
        $flushList();
        $out[] = '<p><strong>' . htmlspecialchars($line, ENT_QUOTES) . '</strong></p>';
        continue;
      }

      $flushList();
      $paragraph[] = $line;
    }

    $flushParagraph();
    $flushList();

    return trim(implode("\n", $out));
  }

  /**
   * Builds an HTML list from sanitized bullets.
   */
  private function buildBulletList(array $items): string {
    $items = array_values(array_filter($items, static fn ($x) => is_string($x) && trim($x) !== ''));
    if (empty($items)) {
      return "<ul><li>Review the latest official details and timeline.</li><li>Align actions with confirmed requirements.</li><li>Monitor next updates from the organizer.</li></ul>";
    }
    $out = "<ul>";
    foreach ($items as $item) {
      $safe = trim(strip_tags($item));
      $safe = preg_replace('/https?:\/\/\S+/i', '', $safe) ?? $safe;
      $safe = rtrim($safe, " \t\n\r\0\x0B.;,:");
      if ($safe === '') {
        continue;
      }
      $out .= "<li>{$safe}</li>";
    }
    $out .= "</ul>";
    return $out;
  }

  /**
   * Extracts compact bullet candidates from existing body text only.
   */
  private function extractBulletCandidates(string $bodyHtml, int $maxItems = 6): array {
    $text = trim(preg_replace('/\s+/', ' ', strip_tags($bodyHtml)) ?? '');
    if ($text === '') {
      return [];
    }
    $sentences = preg_split('/(?<=[\.\!\?])\s+/', $text) ?: [];
    $out = [];
    foreach ($sentences as $s) {
      $s = trim($s);
      if ($s === '' || stripos($s, 'SHERIDAN, WYOMING') !== FALSE) {
        continue;
      }
      if (strlen($s) < 45 || strlen($s) > 180) {
        continue;
      }
      if (!in_array($s, $out, TRUE)) {
        $out[] = $s;
      }
      if (count($out) >= $maxItems) {
        break;
      }
    }
    return $out;
  }

  /**
   * Ensure READY node has lead media.
   *
   * Source order:
   * 1) Copy from RAW if available.
   * 2) Resolve image URL from source HTML (og:image/twitter:image/json-ld/img).
   *
   * @return string
   *   One of: raw_copy|source_image|''.
   */
  private function ensureLeadMediaForReady(Node $ready): string {
    if (!$ready->hasField('field_lead_media') || !$ready->get('field_lead_media')->isEmpty()) {
      return '';
    }

    // 1) Copy lead media from referenced RAW node if present.
    if ($ready->hasField('field_source_raw_item') && !$ready->get('field_source_raw_item')->isEmpty()) {
      $rawId = (int) ($ready->get('field_source_raw_item')->target_id ?? 0);
      if ($rawId > 0) {
        $raw = Node::load($rawId);
        if ($raw && $raw->hasField('field_lead_media') && !$raw->get('field_lead_media')->isEmpty()) {
          $ready->set('field_lead_media', $raw->get('field_lead_media')->getValue());
          if ($this->ensureLeadMediaQuality($ready)) {
            return 'raw_copy_normalized';
          }
          return 'raw_copy';
        }
      }
    }

    // 2) Source-first extraction from source HTML.
    $src = $this->extractSourceHtmlAndUrlFromReady($ready);
    $imageUrl = $this->resolveLeadImageUrlFromSource($src['html'], $src['url']);
    if ($imageUrl !== '' && $this->attachLeadMediaFromSourceUrl($ready, $imageUrl)) {
      return 'source_image';
    }

    return '';
  }

  /**
   * Collect source HTML + source URL from READY and fallback RAW fields.
   *
   * @return array{html:string,url:string}
   */
  private function extractSourceHtmlAndUrlFromReady(Node $ready): array {
    $html = $ready->hasField('field_original_html') ? (string) ($ready->get('field_original_html')->value ?? '') : '';
    $url = '';
    if ($ready->hasField('field_original_link') && !$ready->get('field_original_link')->isEmpty()) {
      $url = trim((string) ($ready->get('field_original_link')->uri ?? ''));
    }

    if (($html === '' || $url === '') && $ready->hasField('field_source_raw_item') && !$ready->get('field_source_raw_item')->isEmpty()) {
      $rawId = (int) ($ready->get('field_source_raw_item')->target_id ?? 0);
      if ($rawId > 0) {
        $raw = Node::load($rawId);
        if ($raw) {
          if ($html === '' && $raw->hasField('field_original_html')) {
            $html = (string) ($raw->get('field_original_html')->value ?? '');
          }
          if ($url === '' && $raw->hasField('field_original_link') && !$raw->get('field_original_link')->isEmpty()) {
            $url = trim((string) ($raw->get('field_original_link')->uri ?? ''));
          }
        }
      }
    }

    return ['html' => $html, 'url' => $url];
  }

  /**
   * Resolve best image URL from source HTML.
   */
  private function resolveLeadImageUrlFromSource(string $rawHtml, string $sourceUrl): string {
    $candidates = $this->extractLeadImageCandidatesFromHtml($rawHtml);
    foreach ($candidates as $candidate) {
      $abs = $this->absolutizeUrl(trim((string) $candidate), $sourceUrl);
      if ($this->isAcceptableSourceImageUrl($abs)) {
        return $abs;
      }
    }

    // Fallback: if stored HTML is mail-template/noisy, fetch source URL page.
    if ($sourceUrl !== '' && preg_match('#^https?://#i', $sourceUrl)) {
      $fetched = $this->downloadSourceHtmlForImageDiscovery($sourceUrl);
      if ($fetched !== '') {
        $fetchedCandidates = $this->extractLeadImageCandidatesFromHtml($fetched);
        foreach ($fetchedCandidates as $candidate) {
          $abs = $this->absolutizeUrl(trim((string) $candidate), $sourceUrl);
          if ($this->isAcceptableSourceImageUrl($abs)) {
            return $abs;
          }
        }
      }
    }

    return '';
  }

  /**
   * Extract candidate image URLs from arbitrary HTML.
   *
   * @return string[]
   */
  private function extractLeadImageCandidatesFromHtml(string $rawHtml): array {
    $html = trim($rawHtml);
    if ($html === '') {
      return [];
    }

    // Email-ingested HTML can be quoted-printable encoded (e.g. src=3D"...").
    $decoded = quoted_printable_decode($html);
    if (is_string($decoded) && $decoded !== '') {
      $html = $decoded;
    }
    $html = str_replace(["=\r\n", "=\n"], '', $html);
    $html = html_entity_decode($html, ENT_QUOTES);

    $candidates = [];

    $metaPatterns = [
      '/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\'][^>]*>/i',
      '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\'][^>]*>/i',
      '/<meta[^>]+name=["\']twitter:image["\'][^>]+content=["\']([^"\']+)["\'][^>]*>/i',
      '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']twitter:image["\'][^>]*>/i',
    ];
    foreach ($metaPatterns as $rx) {
      if (preg_match($rx, $html, $m)) {
        $candidates[] = trim(html_entity_decode((string) ($m[1] ?? ''), ENT_QUOTES));
      }
    }

    if (preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $mScripts)) {
      foreach ($mScripts[1] as $jsonChunk) {
        $decoded = json_decode(trim($jsonChunk), TRUE);
        if (!is_array($decoded)) {
          continue;
        }
        $this->collectJsonLdImageCandidates($decoded, $candidates);
      }
    }

    if (preg_match_all('/<img\b([^>]+)>/i', $html, $mImgs)) {
      foreach ($mImgs[1] as $attrs) {
        $rawSrcs = [];
        $src = '';
        if (preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $attrs, $mSrc)) {
          $src = trim(html_entity_decode((string) ($mSrc[2] ?? ''), ENT_QUOTES));
        }
        if ($src !== '') {
          $rawSrcs[] = $src;
        }
        if (preg_match('/\bsrcset\s*=\s*(["\'])(.*?)\1/i', $attrs, $mSet)) {
          $srcset = trim((string) ($mSet[2] ?? ''));
          foreach (preg_split('/\s*,\s*/', $srcset) ?: [] as $part) {
            $urlOnly = trim((string) preg_replace('/\s+\d+(?:\.\d+)?[wx]$/i', '', $part));
            if ($urlOnly !== '') {
              $rawSrcs[] = html_entity_decode($urlOnly, ENT_QUOTES);
            }
          }
        }
        if ($src === '' || str_starts_with(strtolower($src), 'data:')) {
          // keep parsing srcset-only candidates
        }

        $width = 0;
        $height = 0;
        if (preg_match('/\bwidth\s*=\s*(["\']?)(\d{1,5})\1/i', $attrs, $mW)) {
          $width = (int) ($mW[2] ?? 0);
        }
        if (preg_match('/\bheight\s*=\s*(["\']?)(\d{1,5})\1/i', $attrs, $mH)) {
          $height = (int) ($mH[2] ?? 0);
        }
        if (($width > 0 && $width < 300) || ($height > 0 && $height < 150)) {
          continue;
        }

        $attrsLc = strtolower($attrs . ' ' . implode(' ', $rawSrcs));
        if (preg_match('/logo|icon|sprite|pixel|1x1|spacer|avatar|tracking/i', $attrsLc)) {
          continue;
        }

        foreach ($rawSrcs as $candidateSrc) {
          $candidateSrc = trim((string) $candidateSrc);
          if ($candidateSrc === '' || str_starts_with(strtolower($candidateSrc), 'data:')) {
            continue;
          }
          $candidates[] = $candidateSrc;
          $normalized = $this->normalizeDrupalStyledImageUrl($candidateSrc);
          if ($normalized !== '' && $normalized !== $candidateSrc) {
            $candidates[] = $normalized;
          }
        }
      }
    }

    return $candidates;
  }

  /**
   * Convert Drupal image-style URL to original file URL when possible.
   */
  private function normalizeDrupalStyledImageUrl(string $url): string {
    $u = trim($url);
    if ($u === '') {
      return '';
    }
    $u = preg_replace('#([?].*)$#', '', $u) ?? $u;
    $patterns = [
      '#/sites/default/files/styles/[^/]+/public/(.+)$#i',
      '#/styles/[^/]+/public/(.+)$#i',
    ];
    foreach ($patterns as $rx) {
      if (preg_match($rx, $u, $m)) {
        $tail = ltrim((string) ($m[1] ?? ''), '/');
        if ($tail !== '') {
          return '/sites/default/files/' . $tail;
        }
      }
    }
    return '';
  }

  /**
   * Detect if READY lead media was source-derived.
   */
  private function isSourceDerivedLeadMedia(Node $ready): bool {
    if (!$ready->hasField('field_lead_media') || $ready->get('field_lead_media')->isEmpty()) {
      return FALSE;
    }
    $media = $ready->get('field_lead_media')->entity;
    if (!$media) {
      return FALSE;
    }
    $label = strtolower((string) $media->label());
    return str_contains($label, 'source ready-') || str_contains($label, 'lead image - source');
  }

  /**
   * Download source page HTML for image discovery fallback.
   */
  private function downloadSourceHtmlForImageDiscovery(string $sourceUrl): string {
    try {
      $res = \Drupal::httpClient()->request('GET', $sourceUrl, [
        'headers' => [
          'Accept' => 'text/html,application/xhtml+xml',
          'User-Agent' => 'MyShopPipeline/1.0',
        ],
        'timeout' => 20,
      ]);
      if ((int) $res->getStatusCode() !== 200) {
        return '';
      }
      $html = (string) $res->getBody();
      if ($html === '') {
        return '';
      }
      return $html;
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Recursively collect JSON-LD image candidates.
   */
  private function collectJsonLdImageCandidates(array $node, array &$out): void {
    foreach ($node as $k => $v) {
      if (is_string($k) && strtolower($k) === 'image') {
        if (is_string($v)) {
          $out[] = trim($v);
        }
        elseif (is_array($v)) {
          if (isset($v['url']) && is_string($v['url'])) {
            $out[] = trim($v['url']);
          }
          foreach ($v as $vv) {
            if (is_string($vv)) {
              $out[] = trim($vv);
            }
            elseif (is_array($vv)) {
              $this->collectJsonLdImageCandidates($vv, $out);
            }
          }
        }
      }
      elseif (is_array($v)) {
        $this->collectJsonLdImageCandidates($v, $out);
      }
    }
  }

  /**
   * Build absolute URL from relative candidate + source URL.
   */
  private function absolutizeUrl(string $candidate, string $sourceUrl): string {
    $u = trim($candidate);
    if ($u === '') {
      return '';
    }
    if (preg_match('#^https?://#i', $u)) {
      return $u;
    }
    if (str_starts_with($u, '//')) {
      $scheme = 'https';
      if ($sourceUrl !== '' && preg_match('#^(https?)://#i', $sourceUrl, $m)) {
        $scheme = strtolower((string) $m[1]);
      }
      return $scheme . ':' . $u;
    }
    if ($sourceUrl === '') {
      return '';
    }
    $base = parse_url($sourceUrl);
    if (!is_array($base) || empty($base['host'])) {
      return '';
    }
    $scheme = (string) ($base['scheme'] ?? 'https');
    $host = (string) $base['host'];
    $port = isset($base['port']) ? ':' . (int) $base['port'] : '';
    $basePath = (string) ($base['path'] ?? '/');
    $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?: '/';
    if (str_starts_with($u, '/')) {
      return "{$scheme}://{$host}{$port}{$u}";
    }
    return "{$scheme}://{$host}{$port}{$dir}{$u}";
  }

  /**
   * Validate source image URL.
   */
  private function isAcceptableSourceImageUrl(string $url): bool {
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
      return FALSE;
    }
    if (preg_match('/logo|icon|sprite|pixel|1x1|spacer|avatar/i', $url)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Download source image and attach as local media image.
   */
  private function attachLeadMediaFromSourceUrl(Node $ready, string $imageUrl): bool {
    if (!$ready->hasField('field_lead_media') || $imageUrl === '') {
      return FALSE;
    }

    try {
      $res = \Drupal::httpClient()->request('GET', $imageUrl, [
        'headers' => [
          'Accept' => 'image/*',
          'User-Agent' => 'MyShopPipeline/1.0',
        ],
        'timeout' => 30,
      ]);
    }
    catch (\Throwable $e) {
      return FALSE;
    }

    if ((int) $res->getStatusCode() !== 200) {
      return FALSE;
    }

    $contentType = strtolower(trim(explode(';', (string) $res->getHeaderLine('Content-Type'))[0] ?? ''));
    if ($contentType === '' || !str_starts_with($contentType, 'image/')) {
      return FALSE;
    }

    $bytes = (string) $res->getBody();
    if ($bytes === '' || strlen($bytes) < 1024) {
      return FALSE;
    }
    $dim = @getimagesizefromstring($bytes);
    if (!is_array($dim)) {
      return FALSE;
    }
    $imgW = (int) ($dim[0] ?? 0);
    $imgH = (int) ($dim[1] ?? 0);
    if ($imgW < 300 || $imgH < 150) {
      return FALSE;
    }

    $normalized = $this->normalizeLeadImageBytes($bytes);
    if (!empty($normalized['ok'])) {
      $bytes = (string) ($normalized['bytes'] ?? $bytes);
      $contentType = 'image/jpeg';
    }

    $path = (string) (parse_url($imageUrl, PHP_URL_PATH) ?? '');
    $baseName = basename($path);
    $baseName = preg_replace('/[^A-Za-z0-9._-]/', '-', $baseName) ?: ('lead-' . $ready->id() . '.jpg');
    $baseName = preg_replace('/\.[a-zA-Z0-9]{2,5}$/', '.jpg', $baseName) ?? ($baseName . '.jpg');
    if (!str_ends_with(strtolower($baseName), '.jpg') && !str_ends_with(strtolower($baseName), '.jpeg')) {
      $baseName .= '.jpg';
    }

    $mediaId = $this->createLeadMediaFromBytes($ready, $bytes, $baseName, 'Lead image - source ready-' . $ready->id());
    if ($mediaId <= 0) {
      return FALSE;
    }

    $ready->set('field_lead_media', [['target_id' => $mediaId]]);
    return TRUE;
  }

  /**
   * Sync lead media Hub -> remote and return remote media/file UUIDs if available.
   *
   * @return array{ok:bool,pending:bool,media_uuid:string,file_uuid:string,note:string}
   */
  private function syncLeadMediaToRemote(Node $ready, bool $isNo, string $base, string $host, string $user, string $pass): array {
    $result = [
      'ok' => FALSE,
      'pending' => FALSE,
      'media_uuid' => '',
      'file_uuid' => '',
      'note' => '',
    ];

    $local = $this->getLocalLeadMediaSource($ready);
    if (empty($local['ok'])) {
      $result['pending'] = TRUE;
      $result['note'] = 'Lead media source missing on Hub.';
      $result = $this->fallbackRemotePlaceholderMedia($result, $isNo);
      $this->writeLeadSyncBackToHub($ready, (string) ($result['media_uuid'] ?? ''), '', (string) ($result['note'] ?? ''));
      return $result;
    }

    $tmpPath = (string) $local['tmp_path'];
    $mime = (string) $local['mime'];
    $filename = (string) $local['filename'];

    $uploadEndpoint = rtrim($base, '/') . '/jsonapi/media/image/field_media_image';
    $fileUuid = $this->uploadRemoteFileViaJsonApi($uploadEndpoint, $host, $user, $pass, $tmpPath, $filename, $mime);

    if ($fileUuid === '') {
      $result['pending'] = TRUE;
      $result['note'] = 'Lead media upload unavailable. Placeholder pending.';
      $result = $this->fallbackRemotePlaceholderMedia($result, $isNo);
      $this->writeLeadSyncBackToHub($ready, (string) ($result['media_uuid'] ?? ''), '', (string) ($result['note'] ?? ''));
      return $result;
    }

    $result['file_uuid'] = $fileUuid;
    $mediaUuid = $this->createRemoteMediaImage($base, $host, $user, $pass, $fileUuid, (int) $ready->id(), $filename);
    if ($mediaUuid === '') {
      $result['pending'] = TRUE;
      $result['note'] = 'Remote media create failed. Placeholder pending.';
      $result = $this->fallbackRemotePlaceholderMedia($result, $isNo);
      $this->writeLeadSyncBackToHub($ready, (string) ($result['media_uuid'] ?? ''), $fileUuid, (string) ($result['note'] ?? ''));
      return $result;
    }

    $result['ok'] = TRUE;
    $result['media_uuid'] = $mediaUuid;
    $result['note'] = 'Lead media synced';
    $this->writeLeadSyncBackToHub($ready, $mediaUuid, $fileUuid, $result['note']);
    return $result;
  }

  /**
   * Gather local lead-media file source and materialize to /tmp.
   *
   * @return array{ok:bool,tmp_path:string,mime:string,filename:string}
   */
  private function getLocalLeadMediaSource(Node $ready): array {
    $out = ['ok' => FALSE, 'tmp_path' => '', 'mime' => '', 'filename' => 'lead.jpg'];
    if (!$ready->hasField('field_lead_media') || $ready->get('field_lead_media')->isEmpty()) {
      return $out;
    }

    $mid = (int) ($ready->get('field_lead_media')->target_id ?? 0);
    if ($mid <= 0) {
      return $out;
    }
    $media = Media::load($mid);
    if (!$media || !$media->hasField('field_media_image') || $media->get('field_media_image')->isEmpty()) {
      return $out;
    }
    $fid = (int) ($media->get('field_media_image')->target_id ?? 0);
    if ($fid <= 0) {
      return $out;
    }
    $file = File::load($fid);
    if (!$file) {
      return $out;
    }

    $uri = (string) $file->getFileUri();
    $mime = (string) ($file->getMimeType() ?: 'image/jpeg');
    $filename = (string) ($file->getFilename() ?: ('lead-' . $ready->id() . '.jpg'));
    $real = \Drupal::service('file_system')->realpath($uri);
    if (!$real || !is_readable($real)) {
      return $out;
    }
    $bytes = @file_get_contents($real);
    if ($bytes === FALSE || $bytes === '') {
      return $out;
    }

    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) ?: ('lead-' . $ready->id() . '.jpg');
    $tmpPath = '/tmp/myshop-lead-' . $ready->id() . '-' . $safeName;
    if (@file_put_contents($tmpPath, $bytes) === FALSE) {
      return $out;
    }

    $out['ok'] = TRUE;
    $out['tmp_path'] = $tmpPath;
    $out['mime'] = $mime;
    $out['filename'] = $safeName;
    return $out;
  }

  /**
   * Upload local file bytes to remote JSON:API file upload endpoint.
   */
  private function uploadRemoteFileViaJsonApi(string $endpoint, string $host, string $user, string $pass, string $tmpPath, string $filename, string $mime): string {
    if (!is_readable($tmpPath)) {
      return '';
    }
    $bytes = @file_get_contents($tmpPath);
    if ($bytes === FALSE || $bytes === '') {
      return '';
    }

    try {
      $client = \Drupal::httpClient();
      $res = $client->post($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          // JSON:API upload endpoint matches on octet-stream, not per-image mime.
          'Content-Type' => 'application/octet-stream',
          'Content-Disposition' => 'file; filename="' . $filename . '"',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'body' => $bytes,
        'timeout' => 60,
      ]);
      if ((int) $res->getStatusCode() < 200 || (int) $res->getStatusCode() > 299) {
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      return (string) ($json['data']['id'] ?? '');
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Create remote media--image entity tied to uploaded remote file UUID.
   */
  private function createRemoteMediaImage(string $base, string $host, string $user, string $pass, string $fileUuid, int $readyNid, string $filename): string {
    if ($fileUuid === '') {
      return '';
    }
    $endpoint = rtrim($base, '/') . '/jsonapi/media/image';
    $payload = [
      'data' => [
        'type' => 'media--image',
        'attributes' => [
          'name' => 'Lead image - ready-' . $readyNid . ' - ' . $filename,
        ],
        'relationships' => [
          'field_media_image' => [
            'data' => [
              'type' => 'file--file',
              'id' => $fileUuid,
            ],
          ],
        ],
      ],
    ];

    try {
      $client = \Drupal::httpClient();
      $res = $client->post($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Content-Type' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'json' => $payload,
        'timeout' => 60,
      ]);
      if ((int) $res->getStatusCode() < 200 || (int) $res->getStatusCode() > 299) {
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      return (string) ($json['data']['id'] ?? '');
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Use configured remote placeholder media UUID when media sync fails.
   */
  private function fallbackRemotePlaceholderMedia(array $result, bool $isNo): array {
    $placeholder = $isNo
      ? (getenv('NO_PLACEHOLDER_MEDIA_UUID') ?: '')
      : (getenv('FO_PLACEHOLDER_MEDIA_UUID') ?: '');
    $placeholder = trim((string) $placeholder);
    if ($placeholder !== '') {
      $result['media_uuid'] = $placeholder;
      $result['note'] = trim(($result['note'] !== '' ? $result['note'] . ' ' : '') . 'Using configured placeholder media UUID.');
    }
    return $result;
  }

  /**
   * Write media sync metadata back into Hub READY fields (if available).
   */
  private function writeLeadSyncBackToHub(Node $ready, string $mediaUuid, string $fileUuid, string $note): void {
    if ($ready->hasField('field_dispatched_lead_media_uuid')) {
      $ready->set('field_dispatched_lead_media_uuid', $mediaUuid);
    }
    if ($ready->hasField('field_dispatched_lead_file_uuid')) {
      $ready->set('field_dispatched_lead_file_uuid', $fileUuid);
    }
    if ($ready->hasField('field_dispatch_note')) {
      $ready->set('field_dispatch_note', $note);
    }
    try {
      $ready->save();
    }
    catch (\Throwable $e) {
      // ignore write-back issues
    }
  }

  /**
   * Try to ensure lead media is present (RAW copy first, then placeholder media).
   *
   * @return array{was_missing:bool,has_media:bool,source:string}
   */
  private function enforceLeadMediaLock(Node $ready): array {
    if (!$ready->hasField('field_lead_media')) {
      return ['was_missing' => FALSE, 'has_media' => FALSE, 'source' => 'no_field'];
    }

    $wasMissing = $ready->get('field_lead_media')->isEmpty();
    $source = 'existing';

    if ($wasMissing) {
      $resolved = $this->ensureLeadMediaForReady($ready);
      if ($resolved !== '' && !$ready->get('field_lead_media')->isEmpty()) {
        $source = $resolved;
      }
    }
    elseif ($this->ensureLeadMediaQuality($ready)) {
      $source = 'normalized_existing';
    }

    if ($ready->get('field_lead_media')->isEmpty() && $this->setPlaceholderLeadMedia($ready)) {
      $source = 'placeholder';
    }

    return [
      'was_missing' => $wasMissing,
      'has_media' => !$ready->get('field_lead_media')->isEmpty(),
      'source' => $source,
    ];
  }

  /**
   * Repair existing lead media when it fails the publication size/aspect rules.
   */
  private function ensureLeadMediaQuality(Node $ready): bool {
    $info = $this->getLeadMediaInfo($ready);
    if (empty($info['has_media'])) {
      return FALSE;
    }
    if (!empty($info['ok'])) {
      return FALSE;
    }
    $real = (string) ($info['real_path'] ?? '');
    if ($real === '' || !is_readable($real)) {
      return FALSE;
    }
    $bytes = @file_get_contents($real);
    if ($bytes === FALSE || $bytes === '') {
      return FALSE;
    }
    $normalized = $this->normalizeLeadImageBytes($bytes);
    if (empty($normalized['ok'])) {
      return FALSE;
    }
    $name = 'Lead image - normalized ready-' . $ready->id();
    $filename = 'ready-' . $ready->id() . '-lead-normalized.jpg';
    $mediaId = $this->createLeadMediaFromBytes($ready, (string) ($normalized['bytes'] ?? ''), $filename, $name);
    if ($mediaId <= 0) {
      return FALSE;
    }
    $ready->set('field_lead_media', [['target_id' => $mediaId]]);
    return TRUE;
  }

  /**
   * Inspect lead media dimensions/aspect against publication rules.
   *
   * @return array{has_media:bool,ok:bool,width:int,height:int,ratio:float,real_path:string}
   */
  private function getLeadMediaInfo(Node $ready): array {
    $out = ['has_media' => FALSE, 'ok' => FALSE, 'width' => 0, 'height' => 0, 'ratio' => 0.0, 'real_path' => ''];
    if (!$ready->hasField('field_lead_media') || $ready->get('field_lead_media')->isEmpty()) {
      return $out;
    }
    $mid = (int) ($ready->get('field_lead_media')->target_id ?? 0);
    $media = $mid > 0 ? Media::load($mid) : NULL;
    if (!$media || !$media->hasField('field_media_image') || $media->get('field_media_image')->isEmpty()) {
      return $out;
    }
    $fid = (int) ($media->get('field_media_image')->target_id ?? 0);
    $file = $fid > 0 ? File::load($fid) : NULL;
    if (!$file) {
      return $out;
    }
    $uri = (string) $file->getFileUri();
    $real = \Drupal::service('file_system')->realpath($uri);
    if (!$real || !is_readable($real)) {
      return $out;
    }
    $sz = @getimagesize($real);
    if (!is_array($sz)) {
      return $out;
    }
    $w = (int) ($sz[0] ?? 0);
    $h = (int) ($sz[1] ?? 0);
    $ratio = $h > 0 ? ($w / $h) : 0.0;
    $ok = $w >= 800 && $h >= 450 && $ratio >= 1.3 && $ratio <= 2.2;
    return [
      'has_media' => TRUE,
      'ok' => $ok,
      'width' => $w,
      'height' => $h,
      'ratio' => $ratio,
      'real_path' => $real,
    ];
  }

  /**
   * Normalize arbitrary source image bytes to a publication-safe 16:9 JPEG.
   *
   * @return array{ok:bool,bytes:string,width:int,height:int}
   */
  private function normalizeLeadImageBytes(string $bytes, int $targetW = 1200, int $targetH = 675): array {
    if ($bytes === '' || !function_exists('imagecreatefromstring')) {
      return ['ok' => FALSE, 'bytes' => '', 'width' => 0, 'height' => 0];
    }
    $src = @imagecreatefromstring($bytes);
    if (!$src) {
      return ['ok' => FALSE, 'bytes' => '', 'width' => 0, 'height' => 0];
    }
    $srcW = imagesx($src);
    $srcH = imagesy($src);
    if ($srcW <= 0 || $srcH <= 0) {
      imagedestroy($src);
      return ['ok' => FALSE, 'bytes' => '', 'width' => 0, 'height' => 0];
    }

    $dst = imagecreatetruecolor($targetW, $targetH);
    if (!$dst) {
      imagedestroy($src);
      return ['ok' => FALSE, 'bytes' => '', 'width' => 0, 'height' => 0];
    }
    $bg = imagecolorallocate($dst, 242, 244, 246);
    imagefilledrectangle($dst, 0, 0, $targetW - 1, $targetH - 1, $bg);

    $scale = max($targetW / $srcW, $targetH / $srcH);
    $scaledW = max(1, (int) round($srcW * $scale));
    $scaledH = max(1, (int) round($srcH * $scale));
    $dstX = (int) floor(($targetW - $scaledW) / 2);
    $dstY = (int) floor(($targetH - $scaledH) / 2);
    imagecopyresampled($dst, $src, $dstX, $dstY, 0, 0, $scaledW, $scaledH, $srcW, $srcH);

    ob_start();
    imagejpeg($dst, NULL, 90);
    $outBytes = (string) ob_get_clean();
    imagedestroy($dst);
    imagedestroy($src);

    if ($outBytes === '') {
      return ['ok' => FALSE, 'bytes' => '', 'width' => 0, 'height' => 0];
    }
    return ['ok' => TRUE, 'bytes' => $outBytes, 'width' => $targetW, 'height' => $targetH];
  }

  /**
   * Persist local lead-image bytes as a media image entity.
   */
  private function createLeadMediaFromBytes(Node $ready, string $bytes, string $baseName, string $mediaName): int {
    if ($bytes === '') {
      return 0;
    }
    $dir = 'public://generated/source/' . gmdate('Y/m');
    $fs = \Drupal::service('file_system');
    $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $safeBase = preg_replace('/[^A-Za-z0-9._-]/', '-', $baseName) ?: ('lead-' . $ready->id() . '.jpg');
    $safeBase = preg_replace('/\.[a-zA-Z0-9]{2,5}$/', '.jpg', $safeBase) ?? ($safeBase . '.jpg');
    $dest = $dir . '/ready-' . $ready->id() . '-' . gmdate('YmdHis') . '-' . $safeBase;

    try {
      /** @var \Drupal\file\FileRepositoryInterface $repo */
      $repo = \Drupal::service('file.repository');
      $file = $repo->writeData($bytes, $dest, FileExists::Rename);
      if (!$file) {
        return 0;
      }
      $media = Media::create([
        'bundle' => 'image',
        'name' => $mediaName,
        'status' => 1,
        'field_media_image' => [
          'target_id' => $file->id(),
          'alt' => 'Lead image',
          'title' => 'Lead image',
        ],
      ]);
      $media->save();
      return (int) $media->id();
    }
    catch (\Throwable $e) {
      return 0;
    }
  }

  /**
   * Set placeholder media from env-configured media id.
   */
  private function setPlaceholderLeadMedia(Node $ready): bool {
    if (!$ready->hasField('field_lead_media')) {
      return FALSE;
    }

    $raw = getenv('MYSHOP_PLACEHOLDER_MEDIA_ID');
    if ($raw === FALSE || trim((string) $raw) === '') {
      $raw = getenv('MYSHOP_LEAD_PLACEHOLDER_MEDIA_ID');
    }
    $mid = (int) ($raw ?: 0);
    if ($mid <= 0) {
      $mid = $this->getOrCreateGeneratedPlaceholderMediaId();
    }

    $media = \Drupal\media\Entity\Media::load($mid);
    if (!$media) {
      return FALSE;
    }

    $ready->set('field_lead_media', [['target_id' => $media->id()]]);
    return TRUE;
  }

  /**
   * Get or create a generic placeholder media image for lead fallback.
   */
  private function getOrCreateGeneratedPlaceholderMediaId(): int {
    $name = 'Lead image placeholder';
    $storage = $this->entityTypeManager->getStorage('media');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', 'image')
      ->condition('name', $name)
      ->range(0, 1)
      ->execute();
    if (!empty($ids)) {
      return (int) reset($ids);
    }

    $bytes = '';
    if (function_exists('imagecreatetruecolor')) {
      $im = @imagecreatetruecolor(1200, 675);
      if ($im) {
        $bg = imagecolorallocate($im, 223, 227, 230);
        $fg = imagecolorallocate($im, 70, 78, 86);
        imagefilledrectangle($im, 0, 0, 1199, 674, $bg);
        imagestring($im, 5, 460, 320, 'Lead Image Placeholder', $fg);
        ob_start();
        imagejpeg($im, NULL, 88);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);
      }
    }
    if ($bytes === '') {
      return 0;
    }

    $dir = 'public://generated/placeholders';
    $fs = \Drupal::service('file_system');
    $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $dest = $dir . '/lead-image-placeholder.jpg';

    try {
      /** @var \Drupal\file\FileRepositoryInterface $repo */
      $repo = \Drupal::service('file.repository');
      $file = $repo->writeData($bytes, $dest, FileExists::Rename);
      $media = Media::create([
        'bundle' => 'image',
        'name' => $name,
        'status' => 1,
        'field_media_image' => [
          'target_id' => $file->id(),
          'alt' => 'Lead image placeholder',
          'title' => 'Lead image placeholder',
        ],
      ]);
      $media->save();
      return (int) $media->id();
    }
    catch (\Throwable $e) {
      return 0;
    }
  }

  /**
   * Deterministic meta description polish.
   */
  private function polishMetaDescription(string $meta, bool $isFo, string $title, string $bodyHtml): string {
    $m = trim(strip_tags($meta));
    $generic = ['industry observers', "today's fast-paced world", 'exciting development', 'redefining the future', 'notable surge'];
    $isGeneric = FALSE;
    foreach ($generic as $g) {
      if ($m !== '' && stripos($m, $g) !== FALSE) {
        $isGeneric = TRUE;
        break;
      }
    }
    if ($m !== '' && strlen($m) <= 160 && !$isGeneric) {
      return $m;
    }

    $cleanTitle = trim(strip_tags($title));
    if ($cleanTitle === '') {
      $cleanTitle = $isFo ? 'Business update' : 'Consumer update';
    }

    $candidate = $isFo
      ? "{$cleanTitle}: what this means for operations, planning, and near-term execution."
      : "{$cleanTitle}: what consumers should know now, what changes, and what to watch next.";

    $candidate = trim(preg_replace('/\s+/', ' ', $candidate) ?? $candidate);
    if (strlen($candidate) > 160) {
      $candidate = rtrim(substr($candidate, 0, 157)) . '...';
    }
    return $candidate;
  }

  /**
   * Deterministic SEO keyword polish to 6-8 keywords.
   */
  private function polishSeoKeywords(string $keywords, bool $isFo, string $title, string $bodyHtml): string {
    $base = $isFo
      ? ['industry update', 'operations planning', 'market context', 'business impact', 'risk management', 'next steps']
      : ['consumer update', 'visitor guidance', 'event planning', 'product update', 'official announcement', 'what to watch'];

    $titleWords = preg_split('/\W+/', strtolower($title)) ?: [];
    $extra = [];
    foreach ($titleWords as $w) {
      $w = trim($w);
      if (strlen($w) >= 5 && preg_match('/^[a-z0-9\-]+$/', $w)) {
        $extra[] = $w;
      }
      if (count($extra) >= 2) {
        break;
      }
    }
    $all = array_values(array_unique(array_merge($base, $extra)));
    $all = array_slice($all, 0, 8);
    return implode(', ', $all);
  }

  /**
   * Sanitize learn-more URL and reject known extractor artifacts.
   */
  private function sanitizeLearnMoreUrl(string $url, string $sourceUrl = ''): string {
    $u = trim($url);
    if ($u === '') {
      return '';
    }
    if (!preg_match('#^https?://#i', $u)) {
      return '';
    }
    if (preg_match('/(w3\.org|schema\.org|xhtml1-transitional\.dtd|xmlns)/i', $u)) {
      return '';
    }
    $parts = parse_url($u);
    if (!is_array($parts) || empty($parts['host'])) {
      return '';
    }
    $host = strtolower((string) $parts['host']);
    if ($host === 'w3.org' || $host === 'www.w3.org') {
      return '';
    }

    // Prefer source-domain consistency if a source URL is available.
    $srcHost = '';
    if ($sourceUrl !== '' && preg_match('#^https?://#i', $sourceUrl)) {
      $sp = parse_url($sourceUrl);
      if (is_array($sp) && !empty($sp['host'])) {
        $srcHost = strtolower((string) $sp['host']);
      }
    }
    if ($srcHost !== '') {
      $srcRoot = preg_replace('/^www\./', '', $srcHost) ?? $srcHost;
      $uRoot = preg_replace('/^www\./', '', $host) ?? $host;
      if ($srcRoot !== '' && $uRoot !== '' && !str_ends_with($uRoot, $srcRoot) && !str_ends_with($srcRoot, $uRoot)) {
        return '';
      }
    }

    return $u;
  }

  /**
   * Fill required taxonomy fields on READY node via model-selected term names.
   *
   * @return array{missing_required:array<int,string>,set_counts:array<string,int>}
   */
  private function applyRequiredTaxonomyForReady(Node $node, bool $isFo, string $bodyHtml, string $sourceHtml, string $title, string $apiKey, string $model): array {
    $missing = [];
    $setCounts = [];

    $requiredMap = $isFo
      ? [
        'field_industries' => ['vid' => 'industries', 'min' => 1, 'max' => 1],
        'field_target_market_s' => ['vid' => 'markets_regions', 'min' => 1, 'max' => 2],
        'field_companies' => ['vid' => 'companies', 'min' => 1, 'max' => 3],
      ]
      : [
        'field_topics' => ['vid' => 'topics', 'min' => 1, 'max' => 1],
        'field_markets' => ['vid' => 'markets', 'min' => 1, 'max' => 2],
        'field_companies' => ['vid' => 'companies', 'min' => 1, 'max' => 3],
      ];

    $optionalMap = $isFo
      ? [
        'field_news_type' => ['vid' => 'news_type', 'min' => 0, 'max' => 1],
        'field_themes' => ['vid' => 'themes', 'min' => 0, 'max' => 3],
        'field_events' => ['vid' => 'events', 'min' => 0, 'max' => 2],
      ]
      : ['field_location' => ['vid' => 'locations', 'min' => 0, 'max' => 2]];

    $allMap = $requiredMap + $optionalMap;
    $termIndex = [];
    foreach ($allMap as $field => $cfg) {
      if (!$node->hasField($field)) {
        continue;
      }
      $termIndex[$field] = $this->loadVocabularyTermNameIndex((string) $cfg['vid']);
    }

    $selected = $this->selectTaxonomyNamesViaModel($isFo, $bodyHtml, $sourceHtml, $title, $termIndex, $apiKey, $model);
    $anchorText = strtolower(trim(strip_tags($title . "\n" . $bodyHtml . "\n" . $sourceHtml)));

    foreach ($allMap as $field => $cfg) {
      if (!$node->hasField($field)) {
        continue;
      }
      $max = (int) $cfg['max'];
      $min = (int) $cfg['min'];
      $names = $selected[$field] ?? [];
      if (!is_array($names)) {
        $names = [];
      }
      $nameIndex = $termIndex[$field] ?? [];
      $ids = $this->mapTermNamesToIds($nameIndex, $names, $max);
      if ($min > 0 && empty($ids)) {
        $ids = $this->mapAnchoredNamesToIds($nameIndex, $anchorText, $max);
      }
      if ($min > 0 && empty($ids)) {
        $ids = $this->fallbackRequiredTermIds($nameIndex, $min, $max);
      }
      if (!empty($ids)) {
        $node->set($field, array_map(static fn (int $id) => ['target_id' => $id], $ids));
      }
      else {
        $node->set($field, []);
      }
      $setCounts[$field] = count($ids);
      if ($min > 0 && count($ids) < $min) {
        $missing[] = $field;
      }
    }

    return ['missing_required' => $missing, 'set_counts' => $setCounts];
  }

  /**
   * Build [normalized_name => tid] index for one vocabulary.
   *
   * @return array<string,int>
   */
  private function loadVocabularyTermNameIndex(string $vid): array {
    $index = [];
    if ($vid === '') {
      return $index;
    }
    $ids = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
      ->accessCheck(FALSE)
      ->condition('vid', $vid)
      ->execute();
    foreach ($ids as $id) {
      $term = \Drupal\taxonomy\Entity\Term::load((int) $id);
      if (!$term) {
        continue;
      }
      $name = trim((string) $term->label());
      if ($name === '') {
        continue;
      }
      // NO markets: only expose single market/region terms, no combined labels.
      if ($vid === 'markets' && preg_match('/[,;|]/', $name)) {
        continue;
      }
      $index[strtolower($name)] = (int) $id;
    }
    return $index;
  }

  /**
   * Ask model to choose taxonomy names from allowed lists.
   *
   * @param array<string,array<string,int>> $termIndex
   * @return array<string,array<int,string>>
   */
  private function selectTaxonomyNamesViaModel(bool $isFo, string $bodyHtml, string $sourceHtml, string $title, array $termIndex, string $apiKey, string $model): array {
    $empty = [];
    foreach (array_keys($termIndex) as $k) {
      $empty[$k] = [];
    }
    if ($apiKey === '' || empty($termIndex)) {
      return $empty;
    }

    $allowed = [];
    foreach ($termIndex as $field => $idx) {
      $allowed[$field] = array_values(array_slice(array_keys($idx), 0, 200));
    }
    $schemaText = $isFo
      ? '{"field_industries":["..."],"field_target_market_s":["..."],"field_companies":["..."],"field_news_type":["..."],"field_themes":["..."],"field_events":["..."]}'
      : '{"field_topics":["..."],"field_markets":["..."],"field_companies":["..."],"field_location":["..."]}';

    $prompt = "Select taxonomy names only from the allowed lists.\n";
    $prompt .= "Return JSON object only with this shape: {$schemaText}\n";
    $prompt .= "Rules: required fields must contain names if possible, optional may be empty arrays, no invented names.\n";
    if (isset($termIndex['field_markets'])) {
      $prompt .= "For field_markets: choose 1-2 market terms ONLY from the list below.\n";
      $prompt .= "Do not choose any combined terms; only single region/market terms.\n";
      $prompt .= "Prefer a precise region over Global; use Global only when coverage is broad or as secondary.\n";
    }
    if (isset($termIndex['field_target_market_s'])) {
      $prompt .= "For field_target_market_s: choose 1-2 market/region terms ONLY from the list below.\n";
      $prompt .= "Do not choose any combined terms; only single region/market terms.\n";
      $prompt .= "Prefer a precise market/region over Global; use Global only when coverage is broad or as secondary.\n";
    }
    if (isset($termIndex['field_companies'])) {
      $prompt .= "For field_companies: choose 1-3 companies from the list below, prefer 1 most relevant company.\n";
      $prompt .= "Do not invent company names and do not return free text outside the allowed list.\n";
    }
    $prompt .= "Allowed names by field (lowercased):\n" . json_encode($allowed) . "\n";
    $prompt .= "Title:\n{$title}\n\nBody:\n" . strip_tags($bodyHtml) . "\n\nSource:\n" . strip_tags($sourceHtml) . "\n";

    try {
      $resp = \Drupal::httpClient()->request('POST', 'https://api.openai.com/v1/responses', [
        'headers' => [
          'Authorization' => "Bearer {$apiKey}",
          'Content-Type' => 'application/json',
        ],
        'json' => [
          'model' => $model,
          'input' => [
            ['role' => 'system', 'content' => 'Return JSON only.'],
            ['role' => 'user', 'content' => $prompt],
          ],
          'text' => ['format' => ['type' => 'json_object']],
        ],
        'timeout' => 45,
      ]);
      $payload = json_decode((string) $resp->getBody(), TRUE);
      $text = is_array($payload) ? $this->extractResponsesOutputText($payload) : NULL;
      if (!$text) {
        return $empty;
      }
      $out = json_decode($text, TRUE);
      if (!is_array($out)) {
        return $empty;
      }
      $result = $empty;
      foreach ($result as $field => $_) {
        $raw = $out[$field] ?? [];
        if (is_string($raw) && $raw !== '') {
          $raw = [$raw];
        }
        if (!is_array($raw)) {
          $raw = [];
        }
        $vals = [];
        foreach ($raw as $v) {
          if (is_string($v) && trim($v) !== '') {
            $vals[] = trim($v);
          }
        }
        $result[$field] = $vals;
      }
      return $result;
    }
    catch (\Throwable $e) {
      return $empty;
    }
  }

  /**
   * Map selected names to local taxonomy term IDs.
   *
   * @param array<string,int> $nameIndex
   * @param array<int,string> $names
   * @return array<int,int>
   */
  private function mapTermNamesToIds(array $nameIndex, array $names, int $max): array {
    $ids = [];
    foreach ($names as $name) {
      $key = strtolower(trim($name));
      if ($key === '' || !isset($nameIndex[$key])) {
        continue;
      }
      $tid = (int) $nameIndex[$key];
      if ($tid > 0 && !in_array($tid, $ids, TRUE)) {
        $ids[] = $tid;
      }
      if (count($ids) >= $max) {
        break;
      }
    }
    return $ids;
  }


  /**
   * Match vocabulary names that are explicitly present in article/source text.
   *
   * @param array<string,int> $nameIndex
   * @return array<int,int>
   */
  private function mapAnchoredNamesToIds(array $nameIndex, string $anchorText, int $max): array {
    $ids = [];
    if ($anchorText === '' || empty($nameIndex) || $max <= 0) {
      return $ids;
    }
    foreach ($nameIndex as $name => $tid) {
      $needle = trim(strtolower($name));
      if ($needle === '' || strlen($needle) < 3) {
        continue;
      }
      if (strpos($anchorText, $needle) === FALSE) {
        continue;
      }
      $id = (int) $tid;
      if ($id > 0 && !in_array($id, $ids, TRUE)) {
        $ids[] = $id;
      }
      if (count($ids) >= $max) {
        break;
      }
    }
    return $ids;
  }

  /**
   * Fallback for required taxonomy fields when model output is empty.
   *
   * @param array<string,int> $nameIndex
   * @return array<int,int>
   */
  private function fallbackRequiredTermIds(array $nameIndex, int $min, int $max): array {
    $ids = [];
    if ($min <= 0 || $max <= 0 || empty($nameIndex)) {
      return $ids;
    }
    foreach ($nameIndex as $tid) {
      $id = (int) $tid;
      if ($id > 0 && !in_array($id, $ids, TRUE)) {
        $ids[] = $id;
      }
      if (count($ids) >= max($min, 1) || count($ids) >= $max) {
        break;
      }
    }
    return $ids;
  }

  /**
   * Add remote taxonomy relationships to dispatch payload.
   *
   * @param array<string,mixed> $payload
   * @param array<int,string> $notes
   */
  private function appendRemoteTaxonomyRelationships(Node $ready, bool $isNo, string $base, string $host, string $user, string $pass, array &$payload, array &$notes): void {
    $fieldMap = $this->getDispatchTaxonomyFieldMap($isNo);

    foreach ($fieldMap as $localField => $cfg) {
      if (!$ready->hasField($localField) || $ready->get($localField)->isEmpty()) {
        continue;
      }
      $relData = [];
      foreach ($ready->get($localField) as $item) {
        $term = $item->entity;
        if (!$term) {
          continue;
        }
        $name = trim((string) $term->label());
        if ($name === '') {
          continue;
        }
        $uuid = $this->lookupRemoteTermUuid($base, $host, $user, $pass, (string) $cfg['remote_vid'], $name);
        if ($uuid === '') {
          $notes[] = "Missing remote term: {$cfg['remote_vid']}/{$name}.";
          continue;
        }
        $relData[] = ['type' => 'taxonomy_term--' . $cfg['remote_vid'], 'id' => $uuid];
      }
      if (!empty($relData)) {
        $payload['data']['relationships'][(string) $cfg['remote_field']] = ['data' => $relData];
      }
    }
  }

  /**
   * Lookup remote taxonomy term UUID by vocabulary + exact term name.
   */

  /**
   * Resolve remote author UUID from env value (UUID or numeric UID).
   */
  private function resolveRemoteAuthorUuid(string $base, string $host, string $user, string $pass, string $authorId): string {
    $raw = trim($authorId);
    if ($raw === '') {
      return '';
    }
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $raw)) {
      return strtolower($raw);
    }
    if (!ctype_digit($raw)) {
      return '';
    }

    static $cache = [];
    $key = strtolower($base . '|uid|' . $raw);
    if (isset($cache[$key])) {
      return (string) $cache[$key];
    }

    $endpoint = rtrim($base, '/') . '/jsonapi/user/user';
    try {
      $res = \Drupal::httpClient()->get($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'query' => [
          'filter[drupal_internal__uid]' => $raw,
          'page[limit]' => 1,
        ],
        'timeout' => 30,
      ]);
      if ((int) $res->getStatusCode() !== 200) {
        $cache[$key] = '';
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      if (!is_array($json) || empty($json['data'][0]['id']) || !is_string($json['data'][0]['id'])) {
        $cache[$key] = '';
        return '';
      }
      $uuid = trim((string) $json['data'][0]['id']);
      $cache[$key] = $uuid;
      return $uuid;
    }
    catch (\Throwable $e) {
      $cache[$key] = '';
      return '';
    }
  }

  /**
   * Return remote site dispatch settings for NO/FO.
   *
   * @return array{base:string,host:string,user:string,pass:string}
   */
  private function getRemoteSiteSettings(bool $isNo): array {
    $defaultNo = 'https://www.newsonline24.com';
    $defaultFo = 'https://fairsonline.org';
    return [
      'base' => (string) ($isNo ? (getenv('NO_BASE') ?: $defaultNo) : (getenv('FO_BASE') ?: $defaultFo)),
      'host' => (string) ($isNo ? 'newsonline24.com' : 'fairsonline.org'),
      'user' => (string) ($isNo ? (getenv('NO_API_USER') ?: '') : (getenv('FO_API_USER') ?: '')),
      'pass' => (string) ($isNo ? (getenv('NO_API_PASS') ?: '') : (getenv('FO_API_PASS') ?: '')),
    ];
  }

  /**
   * Load unique, non-empty term names from one Hub vocabulary.
   *
   * @return array<int,string>
   */
  private function loadHubTaxonomyTermNames(string $vid): array {
    $names = [];
    if ($vid === '') {
      return $names;
    }
    $ids = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
      ->accessCheck(FALSE)
      ->condition('vid', $vid)
      ->sort('name', 'ASC')
      ->execute();
    foreach ($ids as $tid) {
      $term = \Drupal\taxonomy\Entity\Term::load((int) $tid);
      if (!$term) {
        continue;
      }
      $name = trim((string) $term->label());
      if ($name === '') {
        continue;
      }
      $key = strtolower($name);
      if (!isset($names[$key])) {
        $names[$key] = $name;
      }
    }
    return array_values($names);
  }

  /**
   * Create a missing remote taxonomy term by exact name.
   */
  private function createRemoteTerm(string $base, string $host, string $user, string $pass, string $vid, string $name): string {
    $endpoint = rtrim($base, '/') . '/jsonapi/taxonomy_term/' . $vid;
    $payload = [
      'data' => [
        'type' => 'taxonomy_term--' . $vid,
        'attributes' => [
          'name' => $name,
        ],
      ],
    ];
    try {
      $res = \Drupal::httpClient()->post($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Content-Type' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'json' => $payload,
        'timeout' => 45,
      ]);
      $code = (int) $res->getStatusCode();
      if (!in_array($code, [200, 201], TRUE)) {
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      $id = is_array($json) ? (string) ($json['data']['id'] ?? '') : '';
      return trim($id);
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  private function lookupRemoteTermUuid(string $base, string $host, string $user, string $pass, string $vid, string $name): string {
    static $cache = [];
    $key = strtolower($base . '|' . $vid . '|' . $name);
    if (array_key_exists($key, $cache)) {
      return (string) $cache[$key];
    }
    $endpoint = rtrim($base, '/') . '/jsonapi/taxonomy_term/' . $vid;
    try {
      $res = \Drupal::httpClient()->get($endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'query' => [
          'filter[name]' => $name,
          'page[limit]' => 5,
        ],
        'timeout' => 30,
      ]);
      if ((int) $res->getStatusCode() !== 200) {
        return '';
      }
      $json = json_decode((string) $res->getBody(), TRUE);
      $rows = is_array($json['data'] ?? NULL) ? $json['data'] : [];
      foreach ($rows as $row) {
        if (!is_array($row)) {
          continue;
        }
        $label = trim((string) ($row['attributes']['name'] ?? ''));
        if ($label !== '' && strcasecmp($label, $name) === 0) {
          $cache[$key] = (string) ($row['id'] ?? '');
          return (string) $cache[$key];
        }
      }
      return '';
    }
    catch (\Throwable $e) {
      return '';
    }
  }

  /**
   * Extract the model output text from Responses API payload (robust across models).
   */
  private function extractResponsesOutputText(array $data): ?string {
    if (!empty($data['output_text']) && is_string($data['output_text'])) {
      return $data['output_text'];
    }
    if (!empty($data['output']) && is_array($data['output'])) {
      foreach ($data['output'] as $out) {
        if (!is_array($out)) {
          continue;
        }
        if (!empty($out['content']) && is_array($out['content'])) {
          foreach ($out['content'] as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'output_text' && !empty($c['text']) && is_string($c['text'])) {
              return $c['text'];
            }
          }
        }
      }
    }
    return NULL;
  }

  // ---------------------------------------------------------------------------
  // RUN CYCLE (promote + generate + optional dispatch)
  // ---------------------------------------------------------------------------

  /**
   * Recover stuck READY items based on age/status thresholds.
   *
   * @command myshop:recover-stuck
   * @option inprogress-minutes  Threshold for in_progress age
   * @option imported-minutes    Threshold for imported age (without dispatch)
   * @option limit               Max READY nodes to inspect
   * @option dry-run             Print only, do not persist changes
   */
  public function recoverStuck(array $options = [
    'inprogress-minutes' => 45,
    'imported-minutes' => 120,
    'limit' => 200,
    'dry-run' => FALSE,
  ]): void {
    $minsInProgress = max(1, (int) ($options['inprogress-minutes'] ?? 45));
    $minsImported = max(1, (int) ($options['imported-minutes'] ?? 120));
    $limit = max(1, (int) ($options['limit'] ?? 200));
    $dryRun = !empty($options['dry-run']);

    $res = $this->recoverStuckReadyItems($minsInProgress, $minsImported, $limit, $dryRun);
    $this->io()->success(
      'recover-stuck done. inspected=' . (int) ($res['inspected'] ?? 0)
      . ' recovered=' . (int) ($res['recovered'] ?? 0)
      . ' skipped_blocked=' . (int) ($res['skipped_blocked'] ?? 0)
      . ($dryRun ? ' (dry-run)' : '')
    );
  }

  /**
   * Feature flag for editorial review queue commands.
   */
  private function isReviewQueueEnabled(): bool {
    $env = getenv('MYSHOP_REVIEW_QUEUE_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.review_queue_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Feature flag for press-release tone remediation.
   */
  private function isToneRemediationEnabled(): bool {
    $env = getenv('MYSHOP_TONE_REMEDIATION_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.tone_remediation_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Global release safe mode: block mutating remote actions (dispatch/publish).
   */
  private function isReleaseSafeModeEnabled(): bool {
    $env = getenv('MYSHOP_PIPELINE_SAFE_MODE');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return in_array($v, ['1', 'true', 'on', 'yes'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.safe_mode', FALSE);
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * Normalize Hub dispatch state into editorial state names.
   */
  private function normalizeReviewState(Node $ready): string {
    $dispatch = trim((string) ($ready->hasField('field_dispatch_status') ? ($ready->get('field_dispatch_status')->value ?? '') : ''));
    if ($dispatch === 'blocked') {
      return 'blocked';
    }
    if ($dispatch === 'ready') {
      return 'ready_to_publish';
    }
    return 'needs_review';
  }

  /**
   * Build remote link from URL field (preferred) or remote nid fallback.
   */
  private function getRemoteLinkForReview(Node $ready): string {
    $isNo = $ready->bundle() === 'ready_article_no';
    $urlField = $isNo ? 'field_remote_no_url' : 'field_remote_fo_url';
    $nidField = $isNo ? 'field_remote_no_nid' : 'field_remote_fo_nid';
    if ($ready->hasField($urlField) && !$ready->get($urlField)->isEmpty()) {
      $uri = trim((string) ($ready->get($urlField)->uri ?? ''));
      if ($uri !== '') {
        return $uri;
      }
    }
    if ($ready->hasField($nidField) && !$ready->get($nidField)->isEmpty()) {
      $remoteNid = (int) ($ready->get($nidField)->value ?? 0);
      if ($remoteNid > 0) {
        $base = $isNo ? 'https://newsonline24.com' : 'https://fairsonline.org';
        return rtrim($base, '/') . '/node/' . $remoteNid;
      }
    }
    return '-';
  }

  /**
   * Build compact reason summary for review queue prioritization.
   */
  private function getReviewReasons(Node $ready): string {
    $parts = [];
    if ($ready->hasField('field_openai_batch_error')) {
      $e = trim((string) ($ready->get('field_openai_batch_error')->value ?? ''));
      if ($e !== '') {
        $parts[] = $e;
      }
    }
    if ($ready->hasField('field_dispatch_note')) {
      $n = trim((string) ($ready->get('field_dispatch_note')->value ?? ''));
      if ($n !== '') {
        $parts[] = $n;
      }
    }
    if ($ready->hasField('field_source_raw_item') && !$ready->get('field_source_raw_item')->isEmpty()) {
      $raw = Node::load((int) ($ready->get('field_source_raw_item')->target_id ?? 0));
      if ($raw && $raw->hasField('field_routing_reason')) {
        $rr = trim((string) ($raw->get('field_routing_reason')->value ?? ''));
        if ($rr !== '') {
          $parts[] = $rr;
        }
      }
    }
    $text = trim(implode(' | ', array_unique($parts)));
    if ($text === '') {
      return '-';
    }
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return mb_substr($text, 0, 220);
  }

  /**
   * Build remote review codes from Hub dispatch/gate notes.
   */
  private function extractRemoteReviewCodes(Node $ready): string {
    $codes = '';
    if ($ready->hasField('field_dispatch_note')) {
      $note = trim((string) ($ready->get('field_dispatch_note')->value ?? ''));
      if ($note !== '' && preg_match('/codes=([a-z0-9_,\\.\\-]+)/i', $note, $m)) {
        $codes = trim((string) ($m[1] ?? ''));
      }
    }
    if ($codes === '' && $ready->hasField('field_dispatch_status')) {
      $state = trim((string) ($ready->get('field_dispatch_status')->value ?? ''));
      if ($state !== '') {
        $codes = $state;
      }
    }
    return mb_substr($codes, 0, 255);
  }

  /**
   * Build compact remote review note with status and Hub note context.
   */
  private function buildRemoteReviewNote(Node $ready): string {
    $parts = [];
    $parts[] = 'hub_ready_nid=' . (int) $ready->id();
    if ($ready->hasField('field_dispatch_status')) {
      $state = trim((string) ($ready->get('field_dispatch_status')->value ?? ''));
      if ($state !== '') {
        $parts[] = 'hub_dispatch_status=' . $state;
      }
    }
    if ($ready->hasField('field_dispatch_note')) {
      $note = trim((string) ($ready->get('field_dispatch_note')->value ?? ''));
      if ($note !== '') {
        $note = preg_replace('/\s+/', ' ', $note) ?? $note;
        $parts[] = 'hub_note=' . mb_substr($note, 0, 680);
      }
    }
    return mb_substr(implode(' | ', $parts), 0, 900);
  }

  /**
   * Suggest the next review action from quality-gate codes.
   */
  private function getReviewNextAction(array $quality, ?Node $ready = NULL): string {
    if ($ready && $this->isOpenaiBillingBlocked()) {
      $batchStatus = $ready->hasField('field_openai_batch_status')
        ? trim((string) ($ready->get('field_openai_batch_status')->value ?? ''))
        : '';
      $batchErr = $ready->hasField('field_openai_batch_error')
        ? strtolower(trim((string) ($ready->get('field_openai_batch_error')->value ?? '')))
        : '';
      if (in_array($batchStatus, ['new', 'failed', 'in_progress'], TRUE) || str_contains($batchErr, 'insufficient_quota')) {
        return 'wait_billing';
      }
    }
    if (!empty($quality['pass'])) {
      return 'mark_ready';
    }
    $codes = is_array($quality['codes'] ?? NULL) ? $quality['codes'] : [];
    foreach ($codes as $code) {
      if ($code === 'lead_image_invalid') {
        return 'fix_media';
      }
      if (str_starts_with((string) $code, 'taxonomy_')) {
        return 'fix_taxonomy';
      }
      if (in_array((string) $code, ['dateline_format_invalid', 'structure_missing_h5', 'structure_missing_bullets', 'unique_angle_missing', 'press_release_tone', 'source_copy_too_close', 'duplicate_text_high_similarity', 'link_gate_invalid_url'], TRUE)) {
        return 'edit_body';
      }
      if (str_starts_with((string) $code, 'title_')) {
        return 'edit_title';
      }
    }
    return 'review_needed';
  }

  /**
   * Compact gate-code list for queue and batch output.
   */
  private function getReviewGateCodeString(Node $ready): string {
    if (!$this->isQualityGatesEnabled()) {
      return '-';
    }
    $q = $this->evaluateQualityGates($ready);
    $codes = is_array($q['codes'] ?? NULL) ? $q['codes'] : [];
    return !empty($codes) ? implode(',', $codes) : '-';
  }

  /**
   * Move READY item to ready_to_publish and append review note.
   */
  private function markReadyToPublish(Node $n, string $extraNote = ''): void {
    if ($n->hasField('field_dispatch_status')) {
      $n->set('field_dispatch_status', 'ready');
    }
    if ($n->hasField('field_dispatch_note')) {
      $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
      $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
      $msg = "review_state=ready_to_publish;reviewed_at={$stamp}";
      $extra = trim($extraNote);
      if ($extra !== '') {
        $msg .= ';note=' . preg_replace('/\s+/', ' ', $extra);
      }
      $n->set('field_dispatch_note', trim($base . ' ' . $msg));
    }
    $n->save();
  }

  /**
   * Deterministic dateline repair for existing READY bodies.
   */
  private function ensureReviewDateline(string $bodyHtml): string {
    $body = trim($bodyHtml);
    if ($body === '') {
      return $bodyHtml;
    }
    $body = $this->normalizePublishBodyStructure($body);
    $datelinePattern = '/SHERIDAN,\s*WYOMING\s*[–-]\s*[A-Za-z]+\s+\d{1,2},\s+\d{4}\s*[–-]/u';
    $plain = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? strip_tags($body));
    $prefix = mb_substr($plain, 0, 320);
    if (preg_match($datelinePattern, $prefix)) {
      return $body;
    }
    // If dateline exists later in body, move it to the contract position near top.
    $body = preg_replace($datelinePattern, ' ', $body, 1) ?? $body;

    $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('F j, Y');
    $dateline = 'SHERIDAN, WYOMING – ' . $today . ' –';
    if (preg_match('/<p\b[^>]*>(.*?)<\/p>/is', $body, $m, PREG_OFFSET_CAPTURE)) {
      $full = (string) ($m[0][0] ?? '');
      $inner = (string) ($m[1][0] ?? '');
      $offset = (int) ($m[0][1] ?? 0);
      $cleanInner = trim(preg_replace('/^<strong>.*?<\/strong>\s*/is', '', $inner) ?? $inner);
      $replacement = '<p><strong>' . $dateline . '</strong> ' . $cleanInner . '</p>';
      return substr($body, 0, $offset) . $replacement . substr($body, $offset + strlen($full));
    }
    return '<p><strong>' . $dateline . '</strong></p>
' . $body;
  }

  /**
   * Deterministic review-title normalization into the gate range.
   */
  private function normalizeReviewTitle(string $title, bool $isFo): string {
    $t = trim(preg_replace('/\s+/', ' ', strip_tags($title)) ?? $title);
    if ($t === '') {
      $t = $isFo ? 'Business update' : 'Consumer update';
    }
    $t = trim($t, " 	
 []【】");
    $t = preg_replace('/\s*\([^)]{20,}\)$/', '', $t) ?? $t;
    $t = preg_replace('/\s+[|:]\s+/', ' - ', $t) ?? $t;
    $lettersOnly = preg_replace('/[^A-Za-z]/', '', $t) ?? '';
    if ($lettersOnly !== '' && strtoupper($lettersOnly) === $lettersOnly && strlen($lettersOnly) >= 12) {
      $t = mb_convert_case(mb_strtolower($t), MB_CASE_TITLE, 'UTF-8');
    }
    if (strlen($t) > 90) {
      foreach ([' - ', ' – ', ': '] as $sep) {
        $parts = explode($sep, $t);
        if (count($parts) > 1) {
          $candidate = trim($parts[0]);
          if (strlen($candidate) >= 45 && strlen($candidate) <= 90) {
            $t = $candidate;
            break;
          }
        }
      }
    }
    while (strlen($t) > 90) {
      $t = rtrim(substr($t, 0, 87)) . '...';
      if (strlen($t) <= 90) {
        break;
      }
      $t = rtrim(substr($t, 0, 90));
    }
    if (strlen($t) < 45) {
      $suffix = $isFo ? ' - business update for decision-makers' : ' - what readers should know now';
      if (!str_contains(strtolower($t), strtolower(trim($suffix)))) {
        $t .= $suffix;
      }
    }
    if (strlen($t) < 45) {
      $t .= $isFo ? ' today' : ' today';
    }
    while (strlen($t) > 90) {
      $t = rtrim(substr($t, 0, 90));
    }
    return trim($t);
  }

  /**
   * Deterministic taxonomy minimum repair without AI calls.
   *
   * @return array{fixed:array<int,string>,missing:array<int,string>}
   */
  private function repairRequiredTaxonomyForReview(Node $node, bool $isFo): array {
    $fixed = [];
    $missing = [];
    $requiredMap = $isFo
      ? [
        'field_industries' => ['vid' => 'industries', 'min' => 1, 'max' => 1],
        'field_target_market_s' => ['vid' => 'markets_regions', 'min' => 1, 'max' => 2],
      ]
      : [
        'field_topics' => ['vid' => 'topics', 'min' => 1, 'max' => 1],
        'field_markets' => ['vid' => 'markets', 'min' => 1, 'max' => 2],
      ];
    $anchorText = strtolower(trim(strip_tags($node->label() . "\n" . $this->getReadyPlainBody($node) . "\n" . $this->getReadySourcePlainText($node))));

    foreach ($requiredMap as $field => $cfg) {
      if (!$node->hasField($field)) {
        $missing[] = $field;
        continue;
      }
      $currentCount = $node->get($field)->isEmpty() ? 0 : count($node->get($field)->getValue());
      if ($currentCount >= (int) $cfg['min']) {
        continue;
      }
      $nameIndex = $this->loadVocabularyTermNameIndex((string) $cfg['vid']);
      $ids = $this->mapAnchoredNamesToIds($nameIndex, $anchorText, (int) $cfg['max']);
      if (empty($ids)) {
        $ids = $this->fallbackRequiredTermIds($nameIndex, (int) $cfg['min'], (int) $cfg['max']);
      }
      if (!empty($ids)) {
        $node->set($field, array_map(static fn (int $id) => ['target_id' => $id], $ids));
        $fixed[] = $field;
      }
      $newCount = $node->get($field)->isEmpty() ? 0 : count($node->get($field)->getValue());
      if ($newCount < (int) $cfg['min']) {
        $missing[] = $field;
      }
    }

    return ['fixed' => $fixed, 'missing' => $missing];
  }

  /**
   * Repair common review blockers deterministically before batch-ready.
   *
   * @return array{changed:bool,actions:array<int,string>,codes_after:array<int,string>,pass_after:bool}
   */
  private function autoRepairReviewCandidate(Node $n): array {
    $actions = [];
    $changed = FALSE;
    $isFo = $n->bundle() === 'ready_article_fo';

    if ($n->hasField('body') && !$n->get('body')->isEmpty()) {
      $body = (string) ($n->get('body')->value ?? '');
      $repairedBody = $this->ensureReviewDateline($this->applyPublishFinish($body, $isFo));
      if ($repairedBody !== '' && $repairedBody !== $body) {
        $n->set('body', ['value' => $repairedBody, 'format' => 'basic_html']);
        $actions[] = 'body_repaired';
        $changed = TRUE;
      }
    }

    $title = trim((string) $n->label());
    $normalizedTitle = $this->normalizeReviewTitle($title, $isFo);
    if ($normalizedTitle !== '' && $normalizedTitle !== $title) {
      $n->setTitle($normalizedTitle);
      $actions[] = 'title_normalized';
      $changed = TRUE;
    }

    $tax = $this->repairRequiredTaxonomyForReview($n, $isFo);
    if (!empty($tax['fixed'])) {
      $actions[] = 'taxonomy_repaired:' . implode(',', $tax['fixed']);
      $changed = TRUE;
    }

    $leadLock = $this->enforceLeadMediaLock($n);
    if (($leadLock['source'] ?? '') !== 'existing' && !empty($leadLock['has_media'])) {
      $actions[] = 'lead_media_' . (string) ($leadLock['source'] ?? 'repaired');
      $changed = TRUE;
    }

    if ($changed) {
      if ($n->hasField('field_dispatch_note')) {
        $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
        $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
        $n->set('field_dispatch_note', trim($base . ' auto_repair;checked_at=' . $stamp . ';actions=' . implode(',', $actions)));
      }
      $n->save();
    }

    $after = $this->evaluateQualityGates($n);
    return [
      'changed' => $changed,
      'actions' => $actions,
      'codes_after' => is_array($after['codes'] ?? NULL) ? $after['codes'] : [],
      'pass_after' => !empty($after['pass']),
    ];
  }

  /**
   * Rewrite PR-style READY body into a more editorial tone without changing facts.
   *
   * @return array{changed:bool,pass_after:bool,codes_before:array<int,string>,codes_after:array<int,string>,overlap_before:float,overlap_after:float,promo_before:int,promo_after:int,error:string}
   */
  private function remediateToneForReady(Node $n, string $model = 'gpt-4o-mini'): array {
    $result = [
      'changed' => FALSE,
      'pass_after' => FALSE,
      'codes_before' => [],
      'codes_after' => [],
      'overlap_before' => 0.0,
      'overlap_after' => 0.0,
      'promo_before' => 0,
      'promo_after' => 0,
      'error' => '',
    ];
    if (!$this->isToneRemediationEnabled()) {
      $result['error'] = 'tone_remediation_disabled';
      return $result;
    }
    if ($this->isOpenaiBillingBlocked()) {
      $result['error'] = 'openai_unavailable_insufficient_quota';
      return $result;
    }
    if ($this->isOpenaiCircuitBreakerOpen()) {
      $state = $this->getOpenaiCircuitBreakerState();
      $result['error'] = 'circuit_breaker_active_until=' . gmdate('Y-m-d\TH:i:s\Z', (int) ($state['until'] ?? 0));
      return $result;
    }
    $key = $this->getOpenAiApiKey();
    if ($key === '') {
      $result['error'] = 'missing_openai_key';
      return $result;
    }
    if (!$n->hasField('body') || $n->get('body')->isEmpty()) {
      $result['error'] = 'empty_body';
      return $result;
    }

    $originalBefore = $this->evaluateQualityGates($n);
    $result['codes_before'] = is_array($originalBefore['codes'] ?? NULL) ? $originalBefore['codes'] : [];
    $repairResult = $this->autoRepairReviewCandidate($n);
    $currentCodes = !empty($repairResult['codes_after']) ? $repairResult['codes_after'] : $result['codes_before'];
    if (!$this->shouldRunToneRemediation($currentCodes)) {
      $result['codes_after'] = $currentCodes;
      $result['pass_after'] = empty($currentCodes);
      $result['error'] = 'gate_not_targeted';
      return $result;
    }

    $isFo = $n->bundle() === 'ready_article_fo';
    $bodyHtml = (string) ($n->get('body')->value ?? '');
    $sourceText = $this->getReadySourcePlainText($n);
    $sourceHtml = $n->hasField('field_original_html') ? (string) ($n->get('field_original_html')->value ?? '') : '';
    $quotes = $this->extractProtectedQuotes($bodyHtml . "
" . $sourceHtml);
    $result['overlap_before'] = $this->calculateNormalizedSimilarity($this->getReadyPlainBody($n), $sourceText);
    $result['promo_before'] = $this->countPromotionalPhraseHits($bodyHtml);

    $requiredAngle = $isFo ? 'Business impact' : 'Why it matters';
    $prompt = 'Rewrite the CURRENT BODY into a neutral editorial article without changing facts. Return JSON with keys body and notes.' . "\n";
    $prompt .= 'Hard rules:' . "\n";
    $prompt .= '- Use only facts already present in CURRENT BODY or SOURCE.' . "\n";
    $prompt .= '- Do not add new numbers, prices, dates, customer names, product specs, or market claims.' . "\n";
    $prompt .= '- If you keep any direct quote, keep the quoted words exactly unchanged.' . "\n";
    $prompt .= '- Remove promotional wording and self-congratulatory phrasing.' . "\n";
    $prompt .= '- Increase editorial distance from source wording by changing sentence structure, order, and phrasing.' . "\n";
    $prompt .= '- Keep BODY plain text only (no HTML tags).' . "\n";
    $prompt .= '- Keep or restore at least 3 H5-style subheads as lines starting with "##### ", at least 1 bullet list with lines starting with "- ", and the required section "' . $requiredAngle . '".' . "\n";
    $prompt .= '- Preserve dateline compatibility for later deterministic finish.' . "\n\n";
    if (!empty($quotes)) {
      $prompt .= 'Protected quotes (if reused, copy exactly):\n';
      foreach ($quotes as $q) {
        $prompt .= '- "' . $q . '"\n';
      }
      $prompt .= "\n";
    }
    $prompt .= 'CURRENT TITLE:\n' . trim((string) $n->label()) . "\n\n";
    $prompt .= 'CURRENT BODY:\n' . $bodyHtml . "\n\n";
    $prompt .= 'SOURCE TEXT:\n' . $sourceText;

    try {
      $resp = \Drupal::httpClient()->request('POST', 'https://api.openai.com/v1/responses', [
        'headers' => [
          'Authorization' => 'Bearer ' . $key,
          'Content-Type' => 'application/json',
        ],
        'json' => [
          'model' => $model,
          'input' => [
            ['role' => 'system', 'content' => $isFo ? 'You are a senior B2B editor.' : 'You are a senior consumer news editor.'],
            ['role' => 'user', 'content' => $prompt],
          ],
          'text' => ['format' => ['type' => 'json_object']],
        ],
        'timeout' => 90,
      ]);
    }
    catch (RequestException $e) {
      $code = $e->getResponse() ? (int) $e->getResponse()->getStatusCode() : 0;
      $msg = trim((string) $e->getMessage());
      $respBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : '';
      $reasonText = trim($msg . ' ' . $respBody);
      if ($code === 429 && $this->isQuotaExhaustedReason($reasonText)) {
        $this->setOpenaiBillingBlocked(TRUE, 'insufficient_quota');
        $trip = $this->tripOpenaiCircuitBreaker('insufficient_quota');
        $untilIso = gmdate('Y-m-d\\TH:i:s\\Z', (int) $trip['until']);
        $result['error'] = 'tone_request_failed_insufficient_quota_until_' . $untilIso;
        return $result;
      }
      if ($code === 429 || $code >= 500) {
        $this->tripOpenaiCircuitBreaker('tone_http_' . $code);
      }
      $result['error'] = 'tone_request_failed_http_' . $code;
      return $result;
    }
    catch (\Throwable $e) {
      $result['error'] = 'tone_request_failed';
      return $result;
    }

    $payload = json_decode((string) $resp->getBody(), TRUE);
    $textOut = is_array($payload) ? $this->extractResponsesOutputText($payload) : NULL;
    $out = $textOut ? json_decode($textOut, TRUE) : NULL;
    if (!is_array($out)) {
      $result['error'] = 'tone_invalid_json';
      return $result;
    }
    $rewrittenBody = trim((string) ($out['body'] ?? ''));
    if ($rewrittenBody === '') {
      $result['error'] = 'tone_empty_body';
      return $result;
    }

    $rewrittenBody = $this->ensureReviewDateline($this->applyPublishFinish($rewrittenBody, $isFo));
    $n->set('body', ['value' => $rewrittenBody, 'format' => 'basic_html']);
    $n->save();

    $after = $this->evaluateQualityGates($n);
    $result['changed'] = TRUE;
    $result['pass_after'] = !empty($after['pass']);
    $result['codes_after'] = is_array($after['codes'] ?? NULL) ? $after['codes'] : [];
    $result['overlap_after'] = $this->calculateNormalizedSimilarity($this->getReadyPlainBody($n), $sourceText);
    $result['promo_after'] = $this->countPromotionalPhraseHits($rewrittenBody);
    if ($n->hasField('field_dispatch_note')) {
      $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
      $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
      $n->set('field_dispatch_note', trim($base . ' tone_remediation;checked_at=' . $stamp . ';before_codes=' . implode(',', $result['codes_before']) . ';after_codes=' . implode(',', $result['codes_after']) . ';overlap_before=' . round($result['overlap_before'], 1) . ';overlap_after=' . round($result['overlap_after'], 1)));
      $n->save();
    }
    return $result;
  }

  /**
   * Feature flag for quality gates.
   */
  private function isQualityGatesEnabled(): bool {
    $env = getenv('MYSHOP_QUALITY_GATES_ENABLED');
    if ($env !== FALSE && trim((string) $env) !== '') {
      $v = strtolower(trim((string) $env));
      return !in_array($v, ['0', 'false', 'off', 'no'], TRUE);
    }
    try {
      return (bool) \Drupal::state()->get('myshop_pipeline.quality_gates_enabled', TRUE);
    }
    catch (\Throwable $e) {
      return TRUE;
    }
  }

  /**
   * Normalize HTML body to plain text for quality checks.
   */
  private function getReadyPlainBody(Node $ready): string {
    if (!$ready->hasField('body') || $ready->get('body')->isEmpty()) {
      return '';
    }
    $html = (string) ($ready->get('body')->value ?? '');
    $plain = trim(strip_tags($html));
    $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;
    return trim($plain);
  }

  /**
   * Read original source text from READY or linked RAW node.
   */
  private function getReadySourcePlainText(Node $ready): string {
    $html = '';
    if ($ready->hasField('field_original_html')) {
      $html = (string) ($ready->get('field_original_html')->value ?? '');
    }
    if ($html === '' && $ready->hasField('field_source_raw_item') && !$ready->get('field_source_raw_item')->isEmpty()) {
      $raw = Node::load((int) ($ready->get('field_source_raw_item')->target_id ?? 0));
      if ($raw && $raw->hasField('field_original_html')) {
        $html = (string) ($raw->get('field_original_html')->value ?? '');
      }
    }
    $plain = trim(strip_tags($html));
    $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;
    return trim($plain);
  }

  /**
   * Normalize text for similarity checks.
   */
  private function normalizeTextForSimilarity(string $text, int $maxLen = 1800): string {
    $plain = trim(strip_tags($text));
    $plain = mb_strtolower($plain);
    $plain = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $plain) ?? $plain;
    $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;
    return mb_substr(trim($plain), 0, $maxLen);
  }

  /**
   * Compare normalized text similarity as percentage.
   */
  private function calculateNormalizedSimilarity(string $a, string $b, int $maxLen = 1800): float {
    $left = $this->normalizeTextForSimilarity($a, $maxLen);
    $right = $this->normalizeTextForSimilarity($b, $maxLen);
    if ($left === '' || $right === '') {
      return 0.0;
    }
    similar_text($left, $right, $pct);
    return (float) $pct;
  }

  /**
   * Evaluate all quality gates for one READY node.
   *
   * @return array{pass:bool,codes:array<int,string>,messages:array<int,string>}
   */
  private function evaluateQualityGates(Node $ready): array {
    $codes = [];
    $messages = [];
    $isNo = $ready->bundle() === 'ready_article_no';

    // 1) Title gate.
    $title = trim((string) $ready->label());
    $titleLen = strlen($title);
    if ($titleLen < 45 || $titleLen > 90) {
      $codes[] = 'title_length_out_of_range';
      $messages[] = "Title length {$titleLen} out of range (45-90).";
    }
    $normTitle = preg_replace('/[^A-Za-z]/', '', $title) ?? '';
    if ($normTitle !== '' && strtoupper($normTitle) === $normTitle && strlen($normTitle) >= 12) {
      $codes[] = 'title_all_caps';
      $messages[] = 'Title appears to be ALLCAPS.';
    }
    $lowTitle = strtolower($title);
    if ($lowTitle === '' || str_contains($lowTitle, 'ready no from raw') || str_contains($lowTitle, 'ready fo from raw') || str_contains($lowTitle, '(no title)')) {
      $codes[] = 'title_placeholder';
      $messages[] = 'Title looks like a placeholder.';
    }

    // 2) Lead image gate.
    $leadInfo = $this->getLeadMediaInfo($ready);
    if (empty($leadInfo['ok'])) {
      $leadDetails = '';
      if (!empty($leadInfo['has_media'])) {
        $w = (int) ($leadInfo['width'] ?? 0);
        $h = (int) ($leadInfo['height'] ?? 0);
        $ratio = (float) ($leadInfo['ratio'] ?? 0.0);
        if ($w > 0 && $h > 0 && ($w < 800 || $h < 450)) {
          $leadDetails = "size={$w}x{$h}";
        }
        elseif ($ratio > 0.0) {
          $leadDetails = "aspect={$ratio}";
        }
      }
      $codes[] = 'lead_image_invalid';
      $messages[] = 'Lead image missing/invalid' . ($leadDetails !== '' ? " ({$leadDetails})" : '') . '.';
    }

    // 3) Dateline gate.
    $plainBody = $this->getReadyPlainBody($ready);
    $plainBody = preg_replace('/^\x{FEFF}/u', '', $plainBody) ?? $plainBody;
    $plainBody = str_replace("\xC2\xA0", ' ', $plainBody);
    $plainBody = preg_replace('/\s+/', ' ', $plainBody) ?? $plainBody;
    $prefix = mb_substr(trim($plainBody), 0, 600);
    $datelinePattern = '/SHERIDAN,\s*WYOMING\s*[–-]\s*[A-Za-z]+\s+\d{1,2},\s+\d{4}\s*[–-]/u';
    if (!preg_match($datelinePattern, $prefix)) {
      $codes[] = 'dateline_format_invalid';
      $messages[] = 'Dateline format invalid or missing.';
    }

    // 4) Taxonomy gate.
    $required = $isNo
      ? [
        'field_topics' => [1, 1],
        'field_markets' => [1, 2],
      ]
      : [
        'field_industries' => [1, 1],
        'field_target_market_s' => [1, 2],
      ];
    foreach ($required as $field => $range) {
      [$min, $max] = $range;
      if (!$ready->hasField($field)) {
        $codes[] = 'taxonomy_missing_' . $field;
        $messages[] = "Taxonomy field {$field} missing on bundle.";
        continue;
      }
      $count = $ready->get($field)->isEmpty() ? 0 : count($ready->get($field)->getValue());
      if ($count < $min || $count > $max) {
        $codes[] = 'taxonomy_invalid_' . $field;
        $messages[] = "Taxonomy {$field} count {$count} outside {$min}-{$max}.";
      }
    }

    // 5) Editorial structure gates.
    if ($ready->hasField('body') && !$ready->get('body')->isEmpty()) {
      $html = (string) ($ready->get('body')->value ?? '');
      preg_match_all('/<h5\b[^>]*>/i', $html, $h5);
      $h5Count = count($h5[0] ?? []);
      if ($h5Count < 3) {
        $codes[] = 'structure_missing_h5';
        $messages[] = "Body has {$h5Count} H5 sections; need at least 3.";
      }
      if (!preg_match('/<(?:ul|ol)\b/i', $html)) {
        $codes[] = 'structure_missing_bullets';
        $messages[] = 'Body is missing a bullet list.';
      }
      $requiredAngle = $isNo ? 'Why it matters' : 'Business impact';
      if (!preg_match('/<h5>\s*<strong>\s*' . preg_quote($requiredAngle, '/') . '\s*<\/strong>\s*<\/h5>/i', $html)) {
        $codes[] = 'unique_angle_missing';
        $messages[] = "Required section '{$requiredAngle}' is missing.";
      }
      $prHits = 0;
      foreach (['is excited to announce', 'proud to announce', 'leading provider', 'cutting-edge', 'best-in-class', 'world-class', 'groundbreaking', 'revolutionary', 'game-changing'] as $phrase) {
        if (stripos($plainBody, $phrase) !== FALSE) {
          $prHits++;
        }
      }
      if ($prHits > 0) {
        $codes[] = 'press_release_tone';
        $messages[] = "PR-style wording detected ({$prHits}).";
      }
    }

    // 6) Duplicate-text / source-copy gates.
    $normSelf = $this->normalizeTextForSimilarity($plainBody);
    if ($normSelf !== '') {
      $candidates = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', $ready->bundle())
        ->condition('nid', (int) $ready->id(), '<>')
        ->sort('changed', 'DESC')
        ->range(0, 120)
        ->execute();
      $dupHit = '';
      foreach ($candidates as $cid) {
        $c = Node::load((int) $cid);
        if (!$c) {
          continue;
        }
        $pct = $this->calculateNormalizedSimilarity($normSelf, $this->getReadyPlainBody($c));
        if ($pct >= 92.0) {
          $dupHit = (string) $c->id();
          break;
        }
      }
      if ($dupHit !== '') {
        $codes[] = 'duplicate_text_high_similarity';
        $messages[] = "High text similarity with READY {$dupHit} (>92%).";
      }

      $sourcePct = $this->calculateNormalizedSimilarity($plainBody, $this->getReadySourcePlainText($ready));
      if ($sourcePct >= 88.0) {
        $codes[] = 'source_copy_too_close';
        $messages[] = 'Body stays too close to source wording (' . round($sourcePct, 1) . '%).';
      }
    }

    // 7) Link gate.
    if ($ready->hasField('body') && !$ready->get('body')->isEmpty()) {
      $html = (string) ($ready->get('body')->value ?? '');
      if (preg_match_all('/href\\s*=\\s*\"([^\"]+)\"/i', $html, $m)) {
        $bad = 0;
        foreach (($m[1] ?? []) as $u) {
          $u = trim((string) $u);
          if ($u === '') {
            continue;
          }
          if (stripos($u, 'example.com') !== FALSE) {
            $bad++;
            continue;
          }
          if (!preg_match('#^https?://#i', $u)) {
            $bad++;
            continue;
          }
          if (filter_var($u, FILTER_VALIDATE_URL) === FALSE) {
            $bad++;
            continue;
          }
        }
        if ($bad > 0) {
          $codes[] = 'link_gate_invalid_url';
          $messages[] = "Link gate found {$bad} invalid/example URL(s).";
        }
      }
    }

    return [
      'pass' => empty($codes),
      'codes' => $codes,
      'messages' => $messages,
    ];
  }

  /**
   * Run quality checks for one READY node.
   *
   * @command myshop:quality-check
   * @option nid READY node id
   * @option apply-state 1|0 apply blocked/needs_review state updates (default: 1)
   * @option repair-taxonomy 1|0 auto-repair required taxonomy minimums before evaluation (default: 1)
   * @option mark-ready-on-pass 1|0 set ready_to_publish on PASS (default: 0)
   */
  public function qualityCheck(array $options = ['nid' => 0, 'apply-state' => 1, 'repair-taxonomy' => 1, 'mark-ready-on-pass' => 0]): void {
    if (!$this->isQualityGatesEnabled()) {
      $this->io()->warning('Quality gates disabled by feature flag.');
      return;
    }
    $nid = (int) ($options['nid'] ?? 0);
    $applyState = ((int) ($options['apply-state'] ?? 1)) === 1;
    $repairTaxonomy = ((int) ($options['repair-taxonomy'] ?? 1)) === 1;
    $markReady = ((int) ($options['mark-ready-on-pass'] ?? 0)) === 1;
    if ($nid <= 0) {
      $this->io()->error('Missing or invalid --nid.');
      return;
    }
    $n = Node::load($nid);
    if (!$n || !in_array($n->bundle(), ['ready_article_fo', 'ready_article_no'], TRUE)) {
      $this->io()->error("nid={$nid} not found or not a READY node.");
      return;
    }
    $isFo = $n->bundle() === 'ready_article_fo';
    if ($repairTaxonomy && $applyState) {
      $tax = $this->repairRequiredTaxonomyForReview($n, $isFo);
      if (!empty($tax['fixed'])) {
        if ($n->hasField('field_dispatch_note')) {
          $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
          $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
          $n->set('field_dispatch_note', trim($base . ' taxonomy_min_repair;checked_at=' . $stamp . ';fixed=' . implode(',', $tax['fixed'])));
        }
        $n->save();
        $this->io()->note('taxonomy_min_repair fixed=' . implode(',', $tax['fixed']));
      }
    }
    $q = $this->evaluateQualityGates($n);
    $codes = implode(',', $q['codes']);
    $msgs = implode(' | ', $q['messages']);
    $this->io()->writeln('quality-check nid=' . $nid . ' pass=' . (!empty($q['pass']) ? '1' : '0') . ' codes=' . ($codes !== '' ? $codes : '-'));
    if ($msgs !== '') {
      $this->io()->writeln('reasons=' . $msgs);
    }

    if ($applyState) {
      if (!empty($q['pass'])) {
        if ($markReady && $n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'ready');
        }
        elseif ($n->hasField('field_dispatch_status') && (string) ($n->get('field_dispatch_status')->value ?? '') === 'blocked') {
          $n->set('field_dispatch_status', 'needs_review');
        }
      }
      else {
        if ($n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'blocked');
        }
      }
      if ($n->hasField('field_dispatch_note')) {
        $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
        $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
        $append = !empty($q['pass'])
          ? "quality_gate_pass;checked_at={$stamp}"
          : "quality_gate_fail;checked_at={$stamp};codes={$codes};reasons=" . preg_replace('/\s+/', ' ', $msgs);
        $n->set('field_dispatch_note', trim($base . ' ' . $append));
      }
      $n->save();
    }

    if (!empty($q['pass'])) {
      $this->io()->success('quality-check PASS nid=' . $nid);
    }
    else {
      $this->io()->warning('quality-check FAIL nid=' . $nid);
    }
  }

  /**
   * Repair required taxonomy minimums for READY nodes (FO/NO).
   *
   * @command myshop:repair-taxonomy-minimum
   * @option site fo|no|both (default: both)
   * @option limit Max nodes to inspect (default: 50)
   * @option dry-run Show only what would change
   */
  public function repairTaxonomyMinimum(array $options = ['site' => 'both', 'limit' => 50, 'dry-run' => FALSE]): void {
    $site = strtolower(trim((string) ($options['site'] ?? 'both')));
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $dryRun = !empty($options['dry-run']);
    $bundles = ['ready_article_fo', 'ready_article_no'];
    if ($site === 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site === 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site !== 'both') {
      $this->io()->error("Invalid --site '{$site}'. Use fo|no|both.");
      return;
    }

    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_dispatch_status', ['needs_review', 'blocked'], 'IN')
      ->sort('changed', 'ASC')
      ->range(0, $limit)
      ->execute();

    $rows = [];
    $changed = 0;
    $taxCodeFilter = static function (array $codes): array {
      $out = [];
      foreach ($codes as $code) {
        if (str_starts_with((string) $code, 'taxonomy_')) {
          $out[] = (string) $code;
        }
      }
      return $out;
    };

    foreach ($ids as $nid) {
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }
      $isFo = $n->bundle() === 'ready_article_fo';
      $before = $this->evaluateQualityGates($n);
      $beforeTax = $taxCodeFilter(is_array($before['codes'] ?? NULL) ? $before['codes'] : []);
      $repair = $this->repairRequiredTaxonomyForReview($n, $isFo);
      $didChange = !empty($repair['fixed']);
      if ($didChange && !$dryRun) {
        if ($n->hasField('field_dispatch_note')) {
          $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
          $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
          $n->set('field_dispatch_note', trim($base . ' taxonomy_min_repair_batch;checked_at=' . $stamp . ';fixed=' . implode(',', $repair['fixed'])));
        }
        $n->save();
        $changed++;
      }
      $after = $didChange && $dryRun ? $before : $this->evaluateQualityGates($n);
      $afterTax = $taxCodeFilter(is_array($after['codes'] ?? NULL) ? $after['codes'] : []);
      $nextAction = $this->getReviewNextAction($after, $n);
      $rows[] = (int) $n->id() . ' | ' . ($isFo ? 'fo' : 'no') . ' | '
        . (!empty($beforeTax) ? implode(',', $beforeTax) : '-') . ' | '
        . (!empty($repair['fixed']) ? implode(',', $repair['fixed']) : '-') . ' | '
        . (!empty($afterTax) ? implode(',', $afterTax) : '-') . ' | '
        . $nextAction . ' | '
        . trim((string) $n->label());
    }

    $this->io()->writeln('nid | site | taxonomy_before | fixed_fields | taxonomy_after | next_action | title');
    foreach ($rows as $line) {
      $this->io()->writeln(str_replace('|', ' | ', $line));
    }
    $this->io()->success('repair-taxonomy-minimum done. rows=' . count($rows) . ' changed=' . $changed . ($dryRun ? ' (dry-run)' : ''));
  }

  /**
   * Editorial review queue for Hub READY items.
   *
   * @command myshop:review-queue
   * @option site fo|no|both (default: both)
   * @option limit Max rows to print (default: 50)
   * @option exclude-wait-billing 1|0 hide wait_billing items (default: 1)
   */
  public function reviewQueue(array $options = ['site' => 'both', 'limit' => 50, 'exclude-wait-billing' => 1]): void {
    if (!$this->isReviewQueueEnabled()) {
      $this->io()->warning('Review queue command disabled by feature flag.');
      return;
    }
    $site = strtolower(trim((string) ($options['site'] ?? 'both')));
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $excludeWaitBilling = ((int) ($options['exclude-wait-billing'] ?? 1)) === 1;
    $bundles = ['ready_article_fo', 'ready_article_no'];
    if ($site === 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site === 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site !== 'both') {
      $this->io()->error("Invalid --site '{$site}'. Use fo|no|both.");
      return;
    }

    $rows = $this->collectReviewQueueRows($bundles, $limit, $excludeWaitBilling, FALSE);
    $this->io()->writeln('nid | site | state | next_action | gate_codes | age_min | title | reasons | remote');
    foreach ($rows as $r) {
      $line = $r['nid'] . ' | ' . $r['site'] . ' | ' . $r['state'] . ' | ' . $r['next_action'] . ' | ' . $r['gate_codes'] . ' | ' . $r['age_min']
        . ' | ' . str_replace('|', '/', $r['title'])
        . ' | ' . str_replace('|', '/', (string) $r['reasons'])
        . ' | ' . $r['remote'];
      $this->io()->writeln($line);
    }
    $this->io()->success('review-queue done. rows=' . count($rows) . ' site=' . $site . ' exclude_wait_billing=' . ($excludeWaitBilling ? '1' : '0'));
  }

  /**
   * Billing-blocked review queue (wait_billing only).
   *
   * @command myshop:review-queue-billing
   * @option site fo|no|both (default: both)
   * @option limit Max rows to print (default: 50)
   */
  public function reviewQueueBilling(array $options = ['site' => 'both', 'limit' => 50]): void {
    if (!$this->isReviewQueueEnabled()) {
      $this->io()->warning('Review queue command disabled by feature flag.');
      return;
    }
    $site = strtolower(trim((string) ($options['site'] ?? 'both')));
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $bundles = ['ready_article_fo', 'ready_article_no'];
    if ($site === 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site === 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site !== 'both') {
      $this->io()->error("Invalid --site '{$site}'. Use fo|no|both.");
      return;
    }

    $rows = $this->collectReviewQueueRows($bundles, $limit, FALSE, TRUE);
    $this->io()->writeln('nid | site | state | next_action | gate_codes | age_min | title | reasons | remote');
    foreach ($rows as $r) {
      $line = $r['nid'] . ' | ' . $r['site'] . ' | ' . $r['state'] . ' | ' . $r['next_action'] . ' | ' . $r['gate_codes'] . ' | ' . $r['age_min']
        . ' | ' . str_replace('|', '/', $r['title'])
        . ' | ' . str_replace('|', '/', (string) $r['reasons'])
        . ' | ' . $r['remote'];
      $this->io()->writeln($line);
    }
    $this->io()->success('review-queue-billing done. rows=' . count($rows) . ' site=' . $site);
  }

  /**
   * Collect and optionally filter review queue rows.
   *
   * @return array<int,array<string,mixed>>
   */
  private function collectReviewQueueRows(array $bundles, int $limit, bool $excludeWaitBilling, bool $onlyWaitBilling): array {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_dispatch_status', ['needs_review', 'blocked'], 'IN');
    if ($onlyWaitBilling) {
      // Billing-blocked items are usually the most recently touched failed items.
      $query->sort('changed', 'DESC')->range(0, max(500, $limit * 40));
    }
    else {
      $query->sort('changed', 'ASC')->range(0, $limit * 10);
    }
    $ids = $query->execute();

    $rows = [];
    $now = time();
    foreach ($ids as $nid) {
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }
      $state = $this->normalizeReviewState($n);
      $ageMin = (int) floor(max(0, $now - (int) $n->getChangedTime()) / 60);
      $bundleSite = $n->bundle() === 'ready_article_no' ? 'no' : 'fo';
      $reasons = $this->getReviewReasons($n);
      $quality = $this->isQualityGatesEnabled() ? $this->evaluateQualityGates($n) : ['pass' => FALSE, 'codes' => [], 'messages' => []];
      $nextAction = $this->getReviewNextAction($quality, $n);
      if ($excludeWaitBilling && $nextAction === 'wait_billing') {
        continue;
      }
      if ($onlyWaitBilling && $nextAction !== 'wait_billing') {
        continue;
      }
      $gateCodes = !empty($quality['codes']) ? implode(',', $quality['codes']) : '-';
      $priorityBase = !empty($quality['pass']) ? 3 : ($state === 'blocked' ? 2 : 1);
      $priority = $priorityBase * 100000 + min($ageMin, 99999);
      $rows[] = [
        'priority' => $priority,
        'nid' => (int) $n->id(),
        'site' => $bundleSite,
        'title' => trim((string) $n->label()),
        'age_min' => $ageMin,
        'state' => $state,
        'next_action' => $nextAction,
        'gate_codes' => $gateCodes,
        'reasons' => $reasons,
        'remote' => $this->getRemoteLinkForReview($n),
      ];
      if (count($rows) >= $limit * 4) {
        // Guard against pathological queue sizes while we still sort by priority.
        break;
      }
    }

    usort($rows, static function (array $a, array $b): int {
      return $b['priority'] <=> $a['priority'];
    });
    return array_slice($rows, 0, $limit);
  }

  /**
   * Mark one READY item as ready_to_publish (normalized to dispatch_status=ready).
   *
   * @command myshop:review-mark-ready
   * @param int $nid READY node id
   * @option note Optional reviewer note
   */
  public function reviewMarkReady($nid, array $options = ['note' => '']): void {
    $nid = (int) trim((string) $nid);
    if (!$this->isReviewQueueEnabled()) {
      $this->io()->warning('Review mark command disabled by feature flag.');
      return;
    }
    $n = Node::load((int) $nid);
    if (!$n || !in_array($n->bundle(), ['ready_article_fo', 'ready_article_no'], TRUE)) {
      $this->io()->error("nid={$nid} not found or not a READY node.");
      return;
    }
    if ($this->isQualityGatesEnabled()) {
      $q = $this->evaluateQualityGates($n);
      if (empty($q['pass'])) {
        $codes = implode(',', $q['codes']);
        $msgs = preg_replace('/\s+/', ' ', implode(' | ', $q['messages'])) ?? '';
        if ($n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'blocked');
        }
        if ($n->hasField('field_dispatch_note')) {
          $base = trim((string) ($n->get('field_dispatch_note')->value ?? ''));
          $stamp = gmdate('Y-m-d\TH:i:s') . 'Z';
          $append = "review_mark_ready_blocked;checked_at={$stamp};codes={$codes};reasons={$msgs}";
          $n->set('field_dispatch_note', trim($base . ' ' . $append));
        }
        $n->save();
        $this->io()->warning("Quality gates failed for nid={$nid}; kept as blocked. codes=" . ($codes !== '' ? $codes : '-'));
        return;
      }
    }
    $this->markReadyToPublish($n, trim((string) ($options['note'] ?? '')));
    $this->drupalLogger->notice("review-mark-ready nid={$nid} state=ready_to_publish");
    $this->io()->success("Marked nid={$nid} as ready_to_publish (dispatch_status=ready).");
  }

  /**
   * Batch-promote review items that already pass all quality gates.
   *
   * @command myshop:review-batch-ready
   * @option site fo|no|both (default: both)
   * @option limit Max nodes to inspect (default: 50)
   * @option dry-run Show only what would be marked ready
   */
  public function reviewBatchReady(array $options = ['site' => 'both', 'limit' => 50, 'dry-run' => FALSE, 'repair' => 1, 'remediate-tone' => 0, 'model' => 'gpt-4o-mini']): void {
    if (!$this->isReviewQueueEnabled()) {
      $this->io()->warning('Review batch command disabled by feature flag.');
      return;
    }
    if (!$this->isQualityGatesEnabled()) {
      $this->io()->warning('Quality gates disabled; review batch would not be deterministic.');
      return;
    }

    $site = strtolower(trim((string) ($options['site'] ?? 'both')));
    $limit = max(1, (int) ($options['limit'] ?? 50));
    $dryRun = !empty($options['dry-run']);
    $repair = ((int) ($options['repair'] ?? 1)) === 1;
    $remediateTone = ((int) ($options['remediate-tone'] ?? 0)) === 1;
    $model = trim((string) ($options['model'] ?? 'gpt-4o-mini'));
    $bundles = ['ready_article_fo', 'ready_article_no'];
    if ($site === 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site === 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site !== 'both') {
      $this->io()->error("Invalid --site '{$site}'. Use fo|no|both.");
      return;
    }

    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_dispatch_status', ['needs_review', 'blocked'], 'IN')
      ->sort('changed', 'ASC')
      ->range(0, $limit)
      ->execute();

    $readyCount = 0;
    $blockedCount = 0;
    $rows = [];
    foreach ($ids as $nid) {
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }
      $repairResult = ['changed' => FALSE, 'actions' => [], 'codes_after' => [], 'pass_after' => FALSE];
      if ($repair && !$dryRun) {
        $repairResult = $this->autoRepairReviewCandidate($n);
      }
      $q = ($repair && !$dryRun) ? ['pass' => $repairResult['pass_after'], 'codes' => $repairResult['codes_after']] : $this->evaluateQualityGates($n);
      $toneResult = ['changed' => FALSE, 'codes_after' => [], 'pass_after' => FALSE, 'error' => ''];
      if ($remediateTone && !$dryRun && $this->shouldRunToneRemediation(is_array($q['codes'] ?? NULL) ? $q['codes'] : [])) {
        $toneResult = $this->remediateToneForReady($n, $model);
        if (empty($toneResult['error'])) {
          $q = ['pass' => $toneResult['pass_after'], 'codes' => $toneResult['codes_after']];
        }
      }
      $codes = !empty($q['codes']) ? implode(',', $q['codes']) : '-';
      $actionLabel = !empty($q['pass']) ? 'mark_ready' : 'keep_review';
      $repairActions = !empty($repairResult['actions']) ? $repairResult['actions'] : [];
      if (!empty($toneResult['changed'])) {
        $repairActions[] = 'tone_remediated';
      }
      elseif (!empty($toneResult['error']) && $toneResult['error'] !== 'gate_not_targeted') {
        $repairActions[] = 'tone_skip:' . $toneResult['error'];
      }
      $repairNote = !empty($repairActions) ? implode(',', $repairActions) : '-';
      if (!empty($q['pass'])) {
        $readyCount++;
        if (!$dryRun) {
          $this->markReadyToPublish($n, 'auto_review_batch=1;repair_actions=' . $repairNote);
        }
        $rows[] = (int) $n->id() . ' | ' . ($n->bundle() === 'ready_article_no' ? 'no' : 'fo') . ' | ' . $actionLabel . ' | ' . $codes . ' | ' . $repairNote . ' | ' . trim((string) $n->label());
      }
      else {
        $blockedCount++;
        $rows[] = (int) $n->id() . ' | ' . ($n->bundle() === 'ready_article_no' ? 'no' : 'fo') . ' | ' . $actionLabel . ' | ' . $codes . ' | ' . $repairNote . ' | ' . trim((string) $n->label());
      }
    }

    $this->io()->writeln('nid | site | action | gate_codes | repair_actions | title');
    foreach ($rows as $line) {
      $this->io()->writeln(str_replace('|', ' | ', $line));
    }
    $this->io()->success('review-batch-ready done. ready=' . $readyCount . ' keep_review=' . $blockedCount . ' repair=' . ($repair ? '1' : '0') . ($dryRun ? ' (dry-run)' : ''));
  }

  /**
   * Rewrite PR-style READY nodes into a more editorial tone.
   *
   * @command myshop:remediate-tone
   * @option site fo|no|both (default: both)
   * @option limit Max nodes to process (default: 10)
   * @option dry-run Show candidates only, do not rewrite
   * @option model OpenAI model (default: gpt-4o-mini)
   */
  public function remediateTone(array $options = ['site' => 'both', 'limit' => 10, 'dry-run' => FALSE, 'model' => 'gpt-4o-mini']): void {
    if (!$this->isToneRemediationEnabled()) {
      $this->io()->warning('Tone remediation disabled by feature flag.');
      return;
    }
    if ($this->isOpenaiBillingBlocked()) {
      $this->io()->warning('OpenAI unavailable: insufficient_quota');
      return;
    }
    $site = strtolower(trim((string) ($options['site'] ?? 'both')));
    $limit = max(1, (int) ($options['limit'] ?? 10));
    $dryRun = !empty($options['dry-run']);
    $model = trim((string) ($options['model'] ?? 'gpt-4o-mini'));
    $bundles = ['ready_article_fo', 'ready_article_no'];
    if ($site == 'fo') {
      $bundles = ['ready_article_fo'];
    }
    elseif ($site == 'no') {
      $bundles = ['ready_article_no'];
    }
    elseif ($site != 'both') {
      $this->io()->error("Invalid --site '{$site}'. Use fo|no|both.");
      return;
    }

    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_dispatch_status', ['needs_review', 'blocked'], 'IN')
      ->sort('changed', 'ASC')
      ->range(0, max(50, $limit * 5))
      ->execute();

    $rows = [];
    $processed = 0;
    $passed = 0;
    foreach ($ids as $nid) {
      if ($processed >= $limit) {
        break;
      }
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }
      $before = $this->evaluateQualityGates($n);
      $codesBefore = is_array($before['codes'] ?? NULL) ? $before['codes'] : [];
      if (!$this->shouldRunToneRemediation($codesBefore)) {
        continue;
      }
      $processed++;
      if ($dryRun) {
        $rows[] = (int) $n->id() . ' | ' . ($n->bundle() === 'ready_article_no' ? 'no' : 'fo') . ' | ' . implode(',', $codesBefore) . ' | dry_run';
        continue;
      }
      $result = $this->remediateToneForReady($n, $model);
      if (!empty($result['pass_after'])) {
        $passed++;
      }
      $rows[] = (int) $n->id() . ' | ' . ($n->bundle() === 'ready_article_no' ? 'no' : 'fo') . ' | ' . implode(',', $result['codes_before']) . ' | ' . (!empty($result['codes_after']) ? implode(',', $result['codes_after']) : '-') . ' | ' . round((float) $result['overlap_before'], 1) . '->' . round((float) $result['overlap_after'], 1) . ' | ' . (int) $result['promo_before'] . '->' . (int) $result['promo_after'] . ' | ' . ($result['error'] !== '' ? $result['error'] : (!empty($result['pass_after']) ? 'PASS' : 'KEEP_REVIEW'));
    }

    $this->io()->writeln('nid | site | before_codes | after_codes/status | overlap | promo_hits | result');
    foreach ($rows as $line) {
      $this->io()->writeln(str_replace('|', ' | ', $line));
    }
    $this->io()->success('remediate-tone done. processed=' . $processed . ' pass=' . $passed . ($dryRun ? ' (dry-run)' : ''));
  }

  /**
   * Publish one already-dispatched remote node (manual step only).
   *
   * @command myshop:publish-remote
   * @param string $site fo|no target site
   * @param int $readyNid READY node id
   * @option dry-run Show what would be done, without remote PATCH
   * @option require-note Require --note to be non-empty
   * @option note Optional publish note (stored in Hub dispatch note)
   * @option rerun-quality Re-run quality gate preflight (1|0, default 1)
   */
  public function publishRemote(string $site, int $readyNid, array $options = [
    'dry-run' => FALSE,
    'require-note' => FALSE,
    'note' => '',
    'rerun-quality' => 1,
  ]): void {
    if ($this->isReleaseSafeModeEnabled()) {
      $this->io()->warning('Safe mode enabled (myshop_pipeline.safe_mode / MYSHOP_PIPELINE_SAFE_MODE). Publish blocked.');
      return;
    }
    $site = strtolower(trim($site));
    if (!in_array($site, ['fo', 'no'], TRUE)) {
      $this->io()->error("Invalid site '{$site}'. Use fo|no.");
      return;
    }

    $ready = Node::load($readyNid);
    if (!$ready || !in_array($ready->bundle(), ['ready_article_fo', 'ready_article_no'], TRUE)) {
      $this->io()->error("nid={$readyNid} not found or not a READY node.");
      return;
    }

    $expectedBundle = $site === 'no' ? 'ready_article_no' : 'ready_article_fo';
    if ($ready->bundle() !== $expectedBundle) {
      $this->io()->error("nid={$readyNid} bundle={$ready->bundle()} does not match --site={$site}.");
      return;
    }

    $dispatchStatus = $ready->hasField('field_dispatch_status')
      ? trim((string) ($ready->get('field_dispatch_status')->value ?? ''))
      : '';
    if ($dispatchStatus !== 'ready') {
      $this->io()->error("Preflight failed: dispatch_status must be 'ready', got '{$dispatchStatus}'.");
      return;
    }

    $noteOpt = trim((string) ($options['note'] ?? ''));
    $requireNote = !empty($options['require-note']);
    if ($requireNote && $noteOpt === '') {
      $this->io()->error('Preflight failed: --require-note is set but --note is empty.');
      return;
    }

    $rerunQuality = ((int) ($options['rerun-quality'] ?? 1)) === 1;
    if ($rerunQuality && $this->isQualityGatesEnabled()) {
      $q = $this->evaluateQualityGates($ready);
      if (empty($q['pass'])) {
        $codes = implode(',', $q['codes']);
        $this->io()->error('Preflight failed: quality gates failed. codes=' . ($codes !== '' ? $codes : '-'));
        return;
      }
    }

    $isNo = ($site === 'no');
    $remoteNidField = $isNo ? 'field_remote_no_nid' : 'field_remote_fo_nid';
    $remoteUuidField = $isNo ? 'field_remote_no_uuid' : 'field_remote_fo_uuid';
    $remoteUrlField = $isNo ? 'field_remote_no_url' : 'field_remote_fo_url';
    $remoteNid = ($ready->hasField($remoteNidField) && !$ready->get($remoteNidField)->isEmpty())
      ? (int) $ready->get($remoteNidField)->value
      : 0;
    if ($remoteNid <= 0) {
      $this->io()->error("Preflight failed: {$remoteNidField} is empty.");
      return;
    }

    $settings = $this->getRemoteSiteSettings($isNo);
    $base = trim((string) ($settings['base'] ?? ''));
    $host = trim((string) ($settings['host'] ?? ''));
    $user = trim((string) ($settings['user'] ?? ''));
    $pass = (string) ($settings['pass'] ?? '');
    if ($base === '' || $host === '' || $user === '' || $pass === '') {
      $this->io()->error('Preflight failed: missing remote API settings/credentials.');
      return;
    }

    $remoteUuid = '';
    if ($ready->hasField($remoteUuidField) && !$ready->get($remoteUuidField)->isEmpty()) {
      $remoteUuid = trim((string) $ready->get($remoteUuidField)->value);
    }
    if ($remoteUuid === '') {
      $remoteUuid = $this->resolveRemoteNodeUuidByNid($base, $host, $user, $pass, $isNo, $remoteNid);
    }
    if ($remoteUuid === '') {
      $this->io()->error("Preflight failed: could not resolve remote UUID for nid={$remoteNid}.");
      return;
    }

    $endpointPath = $isNo ? '/jsonapi/node/new_article/' : '/jsonapi/node/article/';
    $resourceType = $isNo ? 'node--new_article' : 'node--article';
    $endpoint = rtrim($base, '/') . $endpointPath . $remoteUuid;
    $payload = [
      'data' => [
        'type' => $resourceType,
        'id' => $remoteUuid,
        'attributes' => [
          'status' => TRUE,
        ],
      ],
    ];
    $dryRun = !empty($options['dry-run']);
    if ($dryRun) {
      $this->io()->note("DRY-RUN publish nid={$readyNid} site={$site} remote_nid={$remoteNid} remote_uuid={$remoteUuid}");
      return;
    }

    $responseCode = 0;
    try {
      $res = \Drupal::httpClient()->request('PATCH', $endpoint, [
        'auth' => [$user, $pass],
        'headers' => [
          'Accept' => 'application/vnd.api+json',
          'Content-Type' => 'application/vnd.api+json',
          'Host' => $host,
          'X-Forwarded-Proto' => 'https',
        ],
        'json' => $payload,
        'timeout' => 45,
      ]);
      $responseCode = (int) $res->getStatusCode();
      if (!in_array($responseCode, [200, 204], TRUE)) {
        $this->io()->error("Publish failed: unexpected remote status code {$responseCode}.");
        return;
      }
    }
    catch (RequestException $e) {
      $code = $e->getResponse() ? (int) $e->getResponse()->getStatusCode() : 0;
      $msg = trim((string) $e->getMessage());
      $this->io()->error("Publish failed: HTTP {$code} {$msg}");
      return;
    }
    catch (\Throwable $e) {
      $this->io()->error('Publish failed: ' . $e->getMessage());
      return;
    }

    $publishedAt = gmdate('Y-m-d\\TH:i:s') . 'Z';
    $publishedBy = trim((string) (getenv('USER') ?: 'drush'));
    if ($ready->hasField('field_dispatched_at')) {
      $ready->set('field_dispatched_at', gmdate('Y-m-d\\TH:i:s'));
    }
    if ($ready->hasField('field_dispatched_target_nid')) {
      $ready->set('field_dispatched_target_nid', (string) $remoteNid);
    }
    if ($ready->hasField('field_dispatched_target_url') && $ready->hasField($remoteUrlField) && !$ready->get($remoteUrlField)->isEmpty()) {
      $ready->set('field_dispatched_target_url', $ready->get($remoteUrlField)->first()->getValue());
    }
    if ($ready->hasField('field_dispatch_note')) {
      $baseNote = trim((string) ($ready->get('field_dispatch_note')->value ?? ''));
      $append = "publish_remote site={$site};published_at={$publishedAt};published_by={$publishedBy};remote_nid={$remoteNid};code={$responseCode}";
      if ($noteOpt !== '') {
        $append .= ';note=' . preg_replace('/\\s+/', ' ', $noteOpt);
      }
      $ready->set('field_dispatch_note', trim($baseNote . ' ' . $append));
    }
    $ready->save();

    $this->drupalLogger->notice("publish-remote ready_nid={$readyNid} site={$site} remote_nid={$remoteNid} code={$responseCode}");
    $this->io()->success("Published remote node for READY {$readyNid} on {$site} (remote_nid={$remoteNid}, code={$responseCode}).");
  }

  /**
   * Ops budget and error summary for last N hours.
   *
   * @command myshop:ops-daily-report
   * @option hours Window in hours (default 24)
   * @option report-path Optional markdown output path
   */
  public function opsDailyReport(array $options = ['hours' => 24, 'report-path' => '']): void {
    $hours = max(1, (int) ($options['hours'] ?? 24));
    $sinceTs = time() - ($hours * 3600);
    $sinceStr = gmdate('Y-m-d\\TH:i:s\\Z', $sinceTs);

    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', ['ready_article_fo', 'ready_article_no'], 'IN')
      ->condition('changed', $sinceTs, '>=')
      ->execute();

    $generated = 0;
    $dispatched = 0;
    $blocked = 0;
    $failed = 0;
    $retryAttempts = 0;
    $estimatedTokens = 0;
    $errorCounts = [];

    foreach ($ids as $nid) {
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }
      $batchStatus = $n->hasField('field_openai_batch_status') ? trim((string) ($n->get('field_openai_batch_status')->value ?? '')) : '';
      $dispatchStatus = $n->hasField('field_dispatch_status') ? trim((string) ($n->get('field_dispatch_status')->value ?? '')) : '';
      $batchErr = $n->hasField('field_openai_batch_error') ? trim((string) ($n->get('field_openai_batch_error')->value ?? '')) : '';
      $dispatchNote = $n->hasField('field_dispatch_note') ? trim((string) ($n->get('field_dispatch_note')->value ?? '')) : '';
      $attempts = $n->hasField('field_openai_batch_attempts') ? (int) ($n->get('field_openai_batch_attempts')->value ?? 0) : 0;

      if ($batchStatus === 'imported') {
        $generated++;
        $bodyHtml = $n->hasField('body') ? (string) ($n->get('body')->value ?? '') : '';
        if ($bodyHtml !== '') {
          $estimatedTokens += $this->estimateTokensFromBody($bodyHtml);
        }
      }
      if ($dispatchStatus === 'dispatched') {
        $dispatched++;
      }
      if ($dispatchStatus === 'blocked') {
        $blocked++;
      }
      if ($batchStatus === 'failed') {
        $failed++;
      }
      if ($attempts > 0) {
        $retryAttempts += $attempts;
      }

      foreach ([$batchErr, $dispatchNote] as $errRaw) {
        $err = strtolower(trim((string) $errRaw));
        if ($err === '') {
          continue;
        }
        $err = preg_replace('/\\s+/', ' ', $err) ?? $err;
        $err = mb_substr($err, 0, 120);
        if (!isset($errorCounts[$err])) {
          $errorCounts[$err] = 0;
        }
        $errorCounts[$err]++;
      }
    }

    arsort($errorCounts);
    $topErrors = array_slice($errorCounts, 0, 5, TRUE);
    $retrySnap = $this->getRetryBudgetSnapshot();
    $cb = $this->getOpenaiCircuitBreakerState();
    $cbOpen = ((int) $cb['until']) > time();
    $cbUntil = $cbOpen ? gmdate('Y-m-d\\TH:i:s\\Z', (int) $cb['until']) : '-';
    $billingBlocked = $this->isOpenaiBillingBlocked();
    $billingState = $this->getOpenaiBillingBlockState();

    $lines = [];
    $lines[] = '# MyShop Ops Daily Report';
    $lines[] = '';
    $lines[] = '- generated_at_utc: ' . gmdate('Y-m-d\\TH:i:s\\Z');
    $lines[] = '- window_hours: ' . $hours;
    $lines[] = '- since_utc: ' . $sinceStr;
    $lines[] = '- generated: ' . $generated;
    $lines[] = '- dispatched: ' . $dispatched;
    $lines[] = '- blocked: ' . $blocked;
    $lines[] = '- failed: ' . $failed;
    $lines[] = '- retries_attempted_sum: ' . $retryAttempts;
    $lines[] = '- estimated_tokens_generated: ' . $estimatedTokens;
    $lines[] = '- retry_budget_hourly_cap: ' . $retrySnap['cap'];
    $lines[] = '- retry_budget_hourly_used: ' . $retrySnap['used'];
    $lines[] = '- blocked_by_billing: ' . ($billingBlocked ? '1' : '0');
    $lines[] = '- circuit_breaker_open: ' . ($cbOpen ? '1' : '0');
    $lines[] = '- circuit_breaker_until_utc: ' . $cbUntil;
    if (!empty($billingState['updated_at'])) {
      $lines[] = '- billing_blocked_updated_at_utc: ' . gmdate('Y-m-d\\TH:i:s\\Z', (int) $billingState['updated_at']);
    }
    if (trim((string) $billingState['reason']) !== '') {
      $lines[] = '- billing_block_reason: ' . trim((string) $billingState['reason']);
    }
    if (trim((string) $cb['reason']) !== '') {
      $lines[] = '- circuit_breaker_reason: ' . trim((string) $cb['reason']);
    }
    $lines[] = '';
    $lines[] = '## Top Errors';
    if (empty($topErrors)) {
      $lines[] = '- none';
    }
    else {
      foreach ($topErrors as $err => $count) {
        $lines[] = '- ' . $count . 'x ' . $err;
      }
    }
    $report = implode("\n", $lines) . "\n";

    $this->io()->writeln($report);

    $reportPath = trim((string) ($options['report-path'] ?? ''));
    if ($reportPath !== '') {
      try {
        @mkdir(dirname($reportPath), 0775, TRUE);
        file_put_contents($reportPath, $report);
        $this->io()->success('ops-daily-report written: ' . $reportPath);
      }
      catch (\Throwable $e) {
        $this->io()->warning('Could not write report-path: ' . $e->getMessage());
      }
    }
  }

  /**
   * Run one pipeline cycle:
   * 1) Recover stuck READY states
   * 2) Promote RAW -> READY (based on field_ai_target)
   * 3) Generate READY (field_openai_batch_status = new/failed with retry matrix)
   * 4) Optionally dispatch imported READY
   *
   * @command myshop:run-cycle
   * @option raw-limit       Max RAW nodes to promote
   * @option ready-limit     Max READY nodes to generate
   * @option model           OpenAI model
   * @option dispatch        0|1 whether to dispatch after generation
   * @option dispatch-limit  Max nodes to dispatch
   */
  public function runCycle(array $options = [
    'raw-limit' => 30,
    'ready-limit' => 30,
    'model' => 'gpt-4o-mini',
    'dispatch' => 0,
    'dispatch-limit' => 50,
  ]): void {
    $rawLimit = (int) ($options['raw-limit'] ?? ($options['raw_limit'] ?? 30));
    $readyLimit = (int) ($options['ready-limit'] ?? ($options['ready_limit'] ?? 30));
    $model = (string) ($options['model'] ?? 'gpt-4o-mini');
    $dispatch = (int) ($options['dispatch'] ?? 0);
    $dispatchLimit = (int) ($options['dispatch-limit'] ?? ($options['dispatch_limit'] ?? 50));
    $knobGenLimit = $this->getMaxGenerationsPerCycle();
    $knobDispatchLimit = $this->getMaxDispatchPerCycle();
    if ($readyLimit > $knobGenLimit) {
      $readyLimit = $knobGenLimit;
    }
    if ($dispatchLimit > $knobDispatchLimit) {
      $dispatchLimit = $knobDispatchLimit;
    }

    $this->io()->title('MyShop Pipeline Cycle');
    $this->io()->note("Budget knobs: max_generations_per_cycle={$knobGenLimit} max_dispatch_per_cycle={$knobDispatchLimit} openai_max_retries_hourly=" . $this->getOpenaiMaxRetriesHourly());
    $recoverySummary = ['inspected' => 0, 'recovered' => 0, 'skipped_blocked' => 0];
    if ($this->isRecoveryEnabled()) {
      $recoverySummary = $this->recoverStuckReadyItems(45, 120, 5000, FALSE);
      $this->io()->note(
        'Recovery: inspected=' . (int) ($recoverySummary['inspected'] ?? 0)
        . ' recovered=' . (int) ($recoverySummary['recovered'] ?? 0)
        . ' skipped_blocked=' . (int) ($recoverySummary['skipped_blocked'] ?? 0)
      );
    }
    else {
      $this->io()->note('Recovery disabled by feature flag.');
    }

    // 1) RAW candidates: target in fo/no/both, and missing needed ready refs.
    $rawIds = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'raw_item')
      ->condition('field_ai_target', ['fo', 'no', 'both'], 'IN')
      ->sort('nid', 'ASC')
      ->execute();

    $promoted = 0;
    $rawCandidates = [];
    $duplicatesBlocked = 0;
    $duplicateRawIds = [];

    foreach ($rawIds as $rid) {
      $raw = Node::load((int) $rid);
      if (!$raw) {
        continue;
      }

      // HARD RULE A (again): if a target is set but source is empty, quarantine now.
      $src = $this->getRawSource($raw);
      if (trim($src['html']) === '') {
        $this->quarantineEmptyRaw($raw, 'Target set but RAW source empty (auto-clean).');
        continue;
      }

      $t = strtolower(trim((string) ($raw->get('field_ai_target')->value ?? '')));
      $needFo = in_array($t, ['fo', 'both'], TRUE);
      $needNo = in_array($t, ['no', 'both'], TRUE);

      $hasFo = $raw->hasField('field_field_ready_fo') && !$raw->get('field_field_ready_fo')->isEmpty();
      $hasNo = $raw->hasField('field_ready_no') && !$raw->get('field_ready_no')->isEmpty();

      if (($needFo && !$hasFo) || ($needNo && !$hasNo)) {
        $rawCandidates[] = (int) $rid;
      }
      if (count($rawCandidates) >= $rawLimit) {
        break;
      }
    }

    if (!$rawCandidates) {
      $this->io()->note('No RAW candidates to promote.');
    }
    else {
      $this->io()->note('RAW candidates to promote: ' . count($rawCandidates));
      foreach ($rawCandidates as $rid) {
        $this->promoteRaw($rid, ['force' => FALSE]);
        $promoted++;
        $after = Node::load((int) $rid);
        if ($after && $after->hasField('field_routing_reason')) {
          $reason = (string) ($after->get('field_routing_reason')->value ?? '');
          if (strpos($reason, 'duplicate_of_nid=') !== FALSE) {
            $duplicatesBlocked++;
            $duplicateRawIds[] = (int) $rid;
          }
        }
      }
    }

    // 2) READY candidates to generate: status new/failed, deterministic queue order.
    $readyIds = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', ['ready_article_fo', 'ready_article_no'], 'IN')
      ->condition('field_openai_batch_status', ['new', 'failed'], 'IN')
      ->sort('nid', 'ASC')
      ->execute();

    $toGenerate = [];
    $skippedRetryBackoff = 0;
    $skippedRetryHourlyCap = 0;
    $skippedPermanentBlocked = 0;
    $retryExhausted = 0;
    $billingBlockedAtCycle = $this->isOpenaiBillingBlocked();
    if ($billingBlockedAtCycle) {
      $this->io()->warning('OpenAI unavailable: insufficient_quota; generation paused this cycle.');
      $readyLimit = 0;
    }
    $circuitOpenAtCycle = $this->isOpenaiCircuitBreakerOpen();
    if ($circuitOpenAtCycle) {
      $cb = $this->getOpenaiCircuitBreakerState();
      $this->io()->warning('OpenAI circuit breaker active until ' . gmdate('Y-m-d\\TH:i:s\\Z', (int) $cb['until']) . '; generation paused this cycle.');
      $readyLimit = 0;
    }
    if ($readyLimit <= 0) {
      $readyIds = [];
      $this->io()->note('Generation budget cap is 0; skipping generation candidate selection.');
    }
    foreach ($readyIds as $nid) {
      $n = Node::load((int) $nid);
      if (!$n) {
        continue;
      }

      $origHtml = $n->hasField('field_original_html') ? (string) ($n->get('field_original_html')->value ?? '') : '';
      if (trim($origHtml) === '') {
        continue;
      }
      $status = trim((string) ($n->get('field_openai_batch_status')->value ?? ''));
      $reason = '';
      if ($n->hasField('field_openai_batch_error')) {
        $reason .= (string) ($n->get('field_openai_batch_error')->value ?? '');
      }
      if ($n->hasField('field_dispatch_note')) {
        $note = (string) ($n->get('field_dispatch_note')->value ?? '');
        if ($note !== '') {
          $reason = trim($reason . ' ' . $note);
        }
      }

      if ($this->isPermanentBlockedReason($reason)) {
        $skippedPermanentBlocked++;
        $this->emitRepairHook($n, $reason);
        if ($n->hasField('field_dispatch_status')) {
          $n->set('field_dispatch_status', 'blocked');
          $n->save();
        }
        continue;
      }

      if ($status === 'failed') {
        $attempts = (int) ($n->hasField('field_openai_batch_attempts') ? ($n->get('field_openai_batch_attempts')->value ?? 0) : 0);
        if ($this->isTransientFailureReason($reason)) {
          if ($attempts >= self::TRANSIENT_MAX_RETRIES) {
            $retryExhausted++;
            if ($n->hasField('field_dispatch_status')) {
              $n->set('field_dispatch_status', 'blocked');
            }
            if ($n->hasField('field_openai_batch_error')) {
              $n->set('field_openai_batch_error', trim($reason . ' retry_exhausted_transient'));
            }
            $n->save();
            continue;
          }
          $backoffBase = $this->getTransientBackoffBaseMinutes();
          $backoffMax = $this->getTransientBackoffMaxMinutes();
          $backoffMin = min($backoffBase * (int) (2 ** max(0, $attempts - 1)), $backoffMax);
          $ageSec = max(0, time() - (int) $n->getChangedTime());
          if ($ageSec < ($backoffMin * 60)) {
            $skippedRetryBackoff++;
            continue;
          }
          if (!$this->consumeRetryBudgetSlot()) {
            $skippedRetryHourlyCap++;
            continue;
          }
        }
      }
      // Do not pre-filter by source depth/wordcount here. generateReadyNow()
      // enforces guardrails and marks needs_review deterministically.
      $toGenerate[] = (int) $nid;

      if (count($toGenerate) >= $readyLimit) {
        break;
      }
    }

    $generated = 0;
    if (!$toGenerate) {
      $this->io()->note('No READY candidates to generate.');
    }
    else {
      $this->io()->note('READY candidates to generate: ' . count($toGenerate));
      foreach ($toGenerate as $nid) {
        $this->generateReadyNow($nid, ['model' => $model, 'dry-run' => FALSE]);
        $generated++;
      }
    }

    // 3) Optional dispatch.
    if ($dispatch === 1) {
      if ($dispatchLimit <= 0) {
        $this->io()->note('Dispatch enabled but budget cap is 0; skipping dispatch phase.');
      }
      else {
        $this->io()->note("Dispatch enabled (limit={$dispatchLimit}).");
        $this->dispatchImported(['limit' => $dispatchLimit, 'bundle' => NULL]);
      }
    }
    else {
      $this->io()->note('Dispatch disabled (systemd can handle it).');
    }

    if ($duplicatesBlocked > 0) {
      $list = implode(',', array_slice($duplicateRawIds, 0, 20));
      $this->io()->note("Dedup blocked RAW duplicates={$duplicatesBlocked} ids={$list}");
      $this->drupalLogger->notice("run-cycle dedup blocked duplicates={$duplicatesBlocked} ids={$list}");
    }
    if ($skippedRetryBackoff > 0 || $skippedRetryHourlyCap > 0 || $skippedPermanentBlocked > 0 || $retryExhausted > 0) {
      $this->io()->note(
        "Retry matrix: skipped_backoff={$skippedRetryBackoff} skipped_hourly_cap={$skippedRetryHourlyCap} blocked_permanent={$skippedPermanentBlocked} retry_exhausted={$retryExhausted}"
      );
    }

    $this->io()->success(
      "run-cycle done. promoted={$promoted}, generated={$generated}, recovery="
      . (int) ($recoverySummary['recovered'] ?? 0)
      . ", dispatch=" . ($dispatch ? 'on' : 'off')
      . ", blocked_by_billing=" . ($billingBlockedAtCycle ? '1' : '0')
    );
  }

}
