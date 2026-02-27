<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class MyShopPipelineDashboardController extends ControllerBase {

  public function __construct(private readonly Connection $database) {}

  public static function create(ContainerInterface $container): self {
    return new self($container->get('database'));
  }

  public function overview(): array {
    $siteTz = new \DateTimeZone((string) date_default_timezone_get());
    $todayStartTs = (new \DateTimeImmutable('today', $siteTz))->getTimestamp();
    $readyBundles = ['ready_article_no', 'ready_article_fo'];

    $rawToday = (int) $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'raw_item')
      ->condition('created', $todayStartTs, '>=')
      ->count()
      ->execute();

    $readyNeedsReview = (int) $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $readyBundles, 'IN')
      ->condition('field_dispatch_status', 'needs_review')
      ->count()
      ->execute();

    $readyReady = (int) $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $readyBundles, 'IN')
      ->condition('field_dispatch_status', 'ready')
      ->count()
      ->execute();

    $dispatchSuccess = (int) $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $readyBundles, 'IN')
      ->condition('field_dispatch_status', 'dispatched')
      ->count()
      ->execute();

    $dispatchFail = (int) $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $readyBundles, 'IN')
      ->condition('field_dispatch_status', 'failed')
      ->count()
      ->execute();

    $imagePending = 0;
    try {
      $query = $this->database->select('node_field_data', 'n');
      $query->leftJoin('node__field_dispatch_note', 'fdn', 'fdn.entity_id = n.nid');
      $query->leftJoin('node__field_openai_batch_error', 'fbe', 'fbe.entity_id = n.nid');
      $query->condition('n.type', $readyBundles, 'IN');
      $group = $query->orConditionGroup()
        ->condition('fdn.field_dispatch_note_value', '%[lead-image-retry] status=image_pending%', 'LIKE')
        ->condition('fbe.field_openai_batch_error_value', '%[lead-image-retry] status=image_pending%', 'LIKE');
      $query->condition($group);
      $query->addExpression('COUNT(DISTINCT n.nid)', 'c');
      $imagePending = (int) $query->execute()->fetchField();
    }
    catch (\Throwable) {
      $imagePending = 0;
    }

    $items = [
      'RAW today' => $rawToday,
      'READY needs_review' => $readyNeedsReview,
      'READY ready' => $readyReady,
      'Dispatch successes' => $dispatchSuccess,
      'Dispatch fails' => $dispatchFail,
      'Image pending count' => $imagePending,
    ];

    $rows = '';
    foreach ($items as $label => $value) {
      $rows .= '<tr><td><strong>' . $this->t($label) . '</strong></td><td>' . (int) $value . '</td></tr>';
    }

    $markup = '<p><strong>MyShop Daily Pipeline Dashboard</strong></p>'
      . '<p>Snapshot time: ' . (new \DateTimeImmutable('now', $siteTz))->format('Y-m-d H:i:s T') . '</p>'
      . '<table><thead><tr><th>Metric</th><th>Count</th></tr></thead><tbody>' . $rows . '</tbody></table>';

    return [
      '#type' => 'markup',
      '#markup' => $markup,
      '#cache' => ['max-age' => 0],
    ];
  }

}
