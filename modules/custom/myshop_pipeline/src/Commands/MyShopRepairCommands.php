<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\node\Entity\Node;
use Psr\Log\LoggerInterface;

/**
 * Repair / maintenance commands for MyShop pipeline.
 */
final class MyShopRepairCommands extends DrushCommands {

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

  private function env(string $key, string $default = ''): string {
    $v = getenv($key);
    if ($v === false || $v === null) {
      return $default;
    }
    return trim((string) $v);
  }

  private function normalizeBase(string $base, string $fallback): string {
    $base = trim($base);
    if ($base === '') {
      $base = $fallback;
    }
    return rtrim($base, "/ \t\n\r\0\x0B");
  }

  private function buildNodeUrl(string $base, int $nid): string {
    return $base . '/node/' . $nid;
  }

  private function getFieldString(Node $n, string $fieldName): string {
    if (!$n->hasField($fieldName)) {
      return '';
    }
    $item = $n->get($fieldName)->first();
    if (!$item) {
      return '';
    }
    // Link fields store uri/title/options. Text fields store value.
    if (isset($item->uri)) {
      return trim((string) $item->uri);
    }
    if (isset($item->value)) {
      return trim((string) $item->value);
    }
    return '';
  }

  private function setFieldString(Node $n, string $fieldName, string $value): void {
    if (!$n->hasField($fieldName)) {
      return;
    }
    $def = $n->getFieldDefinition($fieldName);
    $type = $def ? (string) $def->getType() : '';

    // If it's a link field, set uri property.
    if ($type === 'link') {
      $n->set($fieldName, ['uri' => $value]);
      return;
    }

    // Default: assume plain value field.
    $n->set($fieldName, $value);
  }

  /**
   * Fill missing remote URL fields based on stored remote node IDs.
   *
   * - ready_article_no: field_remote_no_nid -> field_remote_no_url
   * - ready_article_fo: field_remote_fo_nid -> field_remote_fo_url
   *
   * Uses NO_BASE / FO_BASE from environment (e.g. /etc/myshop-dispatch.env).
   *
   * @command myshop:repair-remote-urls
   * @aliases ms-repair-urls
   * @option limit Max number of nodes to scan
   * @usage myshop:repair-remote-urls --limit=200
   */
  public function repairRemoteUrls(array $options = ['limit' => 200]): void {
    $limit = (int) ($options['limit'] ?? 200);
    if ($limit < 1) {
      $limit = 200;
    }

    $noBase = $this->normalizeBase($this->env('NO_BASE', ''), 'https://newsonline24.com');
    $foBase = $this->normalizeBase($this->env('FO_BASE', ''), 'https://fairsonline.org');

    $this->io()->title('MyShop Repair Remote URLs');
    $this->io()->writeln(" limit=$limit");
    $this->io()->writeln(" NO_BASE=$noBase");
    $this->io()->writeln(" FO_BASE=$foBase");

    $storage = $this->entityTypeManager->getStorage('node');

    $nids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', ['ready_article_no', 'ready_article_fo'], 'IN')
      ->sort('nid', 'DESC')
      ->range(0, $limit)
      ->execute();

    $fixed = 0;
    $skipped = 0;

    foreach ($nids as $nid) {
      $n = $storage->load($nid);
      if (!$n instanceof Node) {
        $skipped++;
        continue;
      }

      $bundle = $n->bundle();

      if ($bundle === 'ready_article_no') {
        if (!$n->hasField('field_remote_no_nid') || !$n->hasField('field_remote_no_url')) {
          $skipped++;
          continue;
        }

        $remoteNid = (int) ($n->get('field_remote_no_nid')->value ?? 0);
        $remoteUrl = $this->getFieldString($n, 'field_remote_no_url');

        if ($remoteNid > 0 && $remoteUrl === '') {
          $url = $this->buildNodeUrl($noBase, $remoteNid);
          $this->setFieldString($n, 'field_remote_no_url', $url);
          $n->save();
          $fixed++;
          $this->drupalLogger->notice("Set field_remote_no_url for Ready {$nid} -> {$url}");
        }
        else {
          $skipped++;
        }

        continue;
      }

      if ($bundle === 'ready_article_fo') {
        if (!$n->hasField('field_remote_fo_nid') || !$n->hasField('field_remote_fo_url')) {
          $skipped++;
          continue;
        }

        $remoteNid = (int) ($n->get('field_remote_fo_nid')->value ?? 0);
        $remoteUrl = $this->getFieldString($n, 'field_remote_fo_url');

        if ($remoteNid > 0 && $remoteUrl === '') {
          $url = $this->buildNodeUrl($foBase, $remoteNid);
          $this->setFieldString($n, 'field_remote_fo_url', $url);
          $n->save();
          $fixed++;
          $this->drupalLogger->notice("Set field_remote_fo_url for Ready {$nid} -> {$url}");
        }
        else {
          $skipped++;
        }

        continue;
      }

      $skipped++;
    }

    $this->io()->success("Done. fixed=$fixed skipped=$skipped scanned=" . count($nids));
  }

}
