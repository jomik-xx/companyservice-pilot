<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline\Commands;

use Drush\Commands\DrushCommands;

/**
 * Maintenance and guardrail commands for MyShop pipeline operations.
 */
final class MyShopMaintenanceCommands extends DrushCommands {

  private const CONFIG_ALLOWLIST = 'ops/myshop/config-sync-allowlist-master3.txt';

  /**
   * Daily guardrail check for drift, config scope, and error thresholds.
   *
   * @command myshop:daily-guardrails
   * @option max-openai-error-rate Max allowed error rate in percent (default: 20).
   * @option max-image-pending Max allowed image_pending READY nodes (default: 10).
   * @option check-git-config-drift Check git changed files under config/sync against allowlist.
   * @return int Exit code 0=ok, 1=warnings/errors.
   */
  public function dailyGuardrails(array $options = [
    'max-openai-error-rate' => 20,
    'max-image-pending' => 10,
    'check-git-config-drift' => 1,
  ]): int {
    $errors = [];
    $warnings = [];
    $notes = [];

    $maxErrorRate = (float) ($options['max-openai-error-rate'] ?? 20);
    $maxImagePending = (int) ($options['max-image-pending'] ?? 10);
    $checkGitConfigDrift = ((int) ($options['check-git-config-drift'] ?? 1)) === 1;

    $classDefFiles = $this->findClassDefinitionFiles(
      DRUPAL_ROOT . '/modules/custom/myshop_pipeline',
      'MyShopPipelineCommands'
    );
    if (count($classDefFiles) !== 1) {
      $errors[] = 'SSOT violation: expected exactly one MyShopPipelineCommands class definition, found ' . count($classDefFiles);
    }

    if (!file_exists(DRUPAL_ROOT . '/AGENTS.md')) {
      $errors[] = 'Missing AGENTS.md in repo root.';
    }
    if (!$this->readmeContainsPipelineContract(DRUPAL_ROOT . '/README.md')) {
      $errors[] = 'README.md missing "MyShop Pipeline Contract" section.';
    }

    $allowlistPath = DRUPAL_ROOT . '/' . self::CONFIG_ALLOWLIST;
    $allowlist = $this->readAllowlist($allowlistPath);
    if (!file_exists($allowlistPath)) {
      $errors[] = 'Missing config allowlist: ' . self::CONFIG_ALLOWLIST;
    }
    elseif (count($allowlist) !== 9) {
      $errors[] = 'Config allowlist must contain exactly 9 YAML entries. Found ' . count($allowlist);
    }

    if ($checkGitConfigDrift && file_exists($allowlistPath)) {
      $drift = $this->detectConfigDrift($allowlist, $notes);
      if (!empty($drift)) {
        $warnings[] = 'Config drift outside allowlist: ' . implode(', ', $drift);
      }
    }

    $stats = $this->collectTodayStats($notes);

    $totalOpenAiRuns = $stats['openai_imported'] + $stats['openai_failed'];
    $errorRate = $totalOpenAiRuns > 0
      ? round(($stats['openai_failed'] / $totalOpenAiRuns) * 100, 2)
      : 0.0;

    if ($errorRate > $maxErrorRate) {
      $warnings[] = "OpenAI error rate {$errorRate}% is above threshold {$maxErrorRate}%";
    }

    if ($stats['image_pending'] > $maxImagePending) {
      $warnings[] = "image_pending {$stats['image_pending']} is above threshold {$maxImagePending}";
    }

    $this->io()->section('MyShop Daily Guardrails');
    $this->io()->listing([
      'RAW today: ' . $stats['raw_today'],
      'READY imported today: ' . $stats['openai_imported'],
      'READY failed today: ' . $stats['openai_failed'],
      'OpenAI error rate today: ' . $errorRate . '%',
      'READY needs_review: ' . $stats['needs_review'],
      'READY ready: ' . $stats['ready'],
      'Dispatch dispatched: ' . $stats['dispatch_dispatched'],
      'Dispatch failed: ' . $stats['dispatch_failed'],
      'Image pending count: ' . $stats['image_pending'],
    ]);

    foreach ($errors as $msg) {
      $this->io()->error($msg);
      \Drupal::logger('myshop_pipeline')->error($msg);
    }
    foreach ($warnings as $msg) {
      $this->io()->warning($msg);
      \Drupal::logger('myshop_pipeline')->warning($msg);
    }
    foreach ($notes as $msg) {
      $this->io()->note($msg);
      \Drupal::logger('myshop_pipeline')->notice($msg);
    }

    if (empty($errors) && empty($warnings)) {
      $ok = 'Guardrails passed.';
      $this->io()->success($ok);
      \Drupal::logger('myshop_pipeline')->notice($ok);
      return 0;
    }

    return 1;
  }

  private function findClassDefinitionFiles(string $basePath, string $className): array {
    $files = [];
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($basePath));
    foreach ($it as $file) {
      if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
        continue;
      }
      $content = @file_get_contents($file->getPathname()) ?: '';
      if (preg_match('/class\s+' . preg_quote($className, '/') . '\s+extends\s+DrushCommands/', $content)) {
        $files[] = str_replace(DRUPAL_ROOT . '/', '', $file->getPathname());
      }
    }
    return $files;
  }

  private function readmeContainsPipelineContract(string $readmePath): bool {
    if (!file_exists($readmePath)) {
      return FALSE;
    }
    $content = (string) file_get_contents($readmePath);
    return str_contains($content, '## MyShop Pipeline Contract');
  }

  private function readAllowlist(string $path): array {
    if (!file_exists($path)) {
      return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      $out[] = $line;
    }
    return $out;
  }

  private function detectConfigDrift(array $allowlist, array &$notes): array {
    $gitPath = trim((string) shell_exec('command -v git 2>/dev/null'));
    if ($gitPath === '') {
      $notes[] = 'Git not available in runtime container; skipped config-drift diff check.';
      return [];
    }

    $allow = array_fill_keys($allowlist, TRUE);
    $cmd = 'cd ' . escapeshellarg(DRUPAL_ROOT) . ' && git status --porcelain sites/default/config/sync';
    $output = shell_exec($cmd);
    if (!is_string($output) || trim($output) === '') {
      return [];
    }

    $drift = [];
    foreach (preg_split('/\r?\n/', trim($output)) as $line) {
      if ($line === '') {
        continue;
      }
      $path = trim(substr($line, 3));
      if ($path !== '' && !isset($allow[$path])) {
        $drift[] = $path;
      }
    }
    return $drift;
  }

  private function collectTodayStats(array &$notes): array {
    $rawToday = $this->queryScalar(
      "SELECT COUNT(*) FROM {node_field_data} nfd
       WHERE nfd.type = :type
         AND DATE(FROM_UNIXTIME(nfd.created)) = CURRENT_DATE()",
      [':type' => 'raw_item']
    );

    $openaiImported = $this->queryScalarIfTableExists(
      'node__field_openai_batch_status',
      "SELECT COUNT(*) FROM {node__field_openai_batch_status} fobs
       INNER JOIN {node_field_data} nfd ON nfd.nid = fobs.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND DATE(FROM_UNIXTIME(nfd.changed)) = CURRENT_DATE()
         AND fobs.field_openai_batch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'imported'],
      $notes
    );

    $openaiFailed = $this->queryScalarIfTableExists(
      'node__field_openai_batch_status',
      "SELECT COUNT(*) FROM {node__field_openai_batch_status} fobs
       INNER JOIN {node_field_data} nfd ON nfd.nid = fobs.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND DATE(FROM_UNIXTIME(nfd.changed)) = CURRENT_DATE()
         AND fobs.field_openai_batch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'failed'],
      $notes
    );

    $needsReview = $this->queryScalarIfTableExists(
      'node__field_dispatch_status',
      "SELECT COUNT(*) FROM {node__field_dispatch_status} fds
       INNER JOIN {node_field_data} nfd ON nfd.nid = fds.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND fds.field_dispatch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'needs_review'],
      $notes
    );

    $ready = $this->queryScalarIfTableExists(
      'node__field_dispatch_status',
      "SELECT COUNT(*) FROM {node__field_dispatch_status} fds
       INNER JOIN {node_field_data} nfd ON nfd.nid = fds.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND fds.field_dispatch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'ready'],
      $notes
    );

    $dispatched = $this->queryScalarIfTableExists(
      'node__field_dispatch_status',
      "SELECT COUNT(*) FROM {node__field_dispatch_status} fds
       INNER JOIN {node_field_data} nfd ON nfd.nid = fds.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND fds.field_dispatch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'dispatched'],
      $notes
    );

    $dispatchFailed = $this->queryScalarIfTableExists(
      'node__field_dispatch_status',
      "SELECT COUNT(*) FROM {node__field_dispatch_status} fds
       INNER JOIN {node_field_data} nfd ON nfd.nid = fds.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND fds.field_dispatch_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'failed'],
      $notes
    );

    $imagePending = $this->queryScalarIfTableExists(
      'node__field_image_status',
      "SELECT COUNT(*) FROM {node__field_image_status} fis
       INNER JOIN {node_field_data} nfd ON nfd.nid = fis.entity_id
       WHERE nfd.type IN (:no, :fo)
         AND fis.field_image_status_value = :status",
      [':no' => 'ready_article_no', ':fo' => 'ready_article_fo', ':status' => 'image_pending'],
      $notes
    );

    return [
      'raw_today' => $rawToday,
      'openai_imported' => $openaiImported,
      'openai_failed' => $openaiFailed,
      'needs_review' => $needsReview,
      'ready' => $ready,
      'dispatch_dispatched' => $dispatched,
      'dispatch_failed' => $dispatchFailed,
      'image_pending' => $imagePending,
    ];
  }

  private function queryScalar(string $sql, array $args): int {
    return (int) \Drupal::database()->query($sql, $args)->fetchField();
  }

  private function queryScalarIfTableExists(string $table, string $sql, array $args, array &$notes): int {
    if (!\Drupal::database()->schema()->tableExists($table)) {
      $notes[] = "Table {$table} not found; metric defaulted to 0.";
      return 0;
    }
    return $this->queryScalar($sql, $args);
  }

}
