<?php

declare(strict_types=1);

namespace Drupal\myshop_pipeline;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Service for managing MyShop pipeline operations.
 */
class MyShopPipelineManager {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected ClientInterface $httpClient;
  protected LoggerChannelInterface $logger;
  protected Settings $settings;

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    ClientInterface $httpClient,
    LoggerChannelFactoryInterface $loggerFactory,
    Settings $settings
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->httpClient = $httpClient;
    $this->logger = $loggerFactory->get('myshop_pipeline');
    $this->settings = $settings;
  }

  public function promoteRawToReady(int $nid, bool $force = FALSE): array {
    $raw = Node::load($nid);
    if (!$raw || $raw->bundle() !== 'raw_item') {
      return ['success' => FALSE, 'message' => "Node $nid is not a raw_item.", 'ready_ids' => []];
    }
    $target = strtolower(trim((string) ($raw->get('field_ai_target')->value ?? '')));
    if (in_array($target, ['', 'ignore', 'blocked'], TRUE)) {
      return ['success' => FALSE, 'message' => "Target is empty, ignore or blocked.", 'ready_ids' => []];
    }
    $src = $this->getRawSource($raw);
    if (trim($src['html']) === '') {
      return ['success' => FALSE, 'message' => "RAW source is empty.", 'ready_ids' => []];
    }
    $bundles = ($target === 'both') ? ['ready_article_no', 'ready_article_fo'] : ["ready_article_$target"];
    $createdIds = [];
    foreach ($bundles as $bundle) {
      $ready = $this->loadReadyByRaw($bundle, $nid);
      if ($ready && !$force) continue;
      if (!$ready) {
        $ready = Node::create(['type' => $bundle, 'title' => $src['title'], 'status' => 0]);
      } else {
        $ready->setTitle($src['title']);
      }
      $ready->set('field_source_raw_item', ['target_id' => $nid]);
      $ready->set('field_original_html', $src['html']);
      $ready->set('field_openai_batch_status', 'new');
      $ready->save();
      $createdIds[] = $ready->id();
    }
    return ['success' => !empty($createdIds), 'ready_ids' => $createdIds];
  }

  public function generateReadyContent(int $nid, string $model = 'gpt-4o-mini', bool $dryRun = FALSE): array {
    $node = Node::load($nid);
    if (!$node) return ['success' => FALSE, 'message' => "Node not found."];
    $apiKey = $this->getOpenAiApiKey();
    $isFo = ($node->bundle() === 'ready_article_fo');
    $systemPrompt = $isFo ? "Senior B2B journalist." : "Consumer magazine editor.";
    $userPrompt = "Write article. Return JSON. Source: " . $node->get('field_original_html')->value;
    
    try {
      $result = $this->callOpenAiApi($apiKey, $model, $systemPrompt, $userPrompt);
      if ($result['success'] && !$dryRun) {
        $node->set('body', ['value' => $result['content']['body'], 'format' => 'basic_html']);
        $node->set('field_openai_batch_status', 'done');
        $node->save();
      }
      return $result;
    } catch (\Exception $e) {
      return ['success' => FALSE, 'message' => $e->getMessage()];
    }
  }

  protected function callOpenAiApi(string $apiKey, string $model, string $systemPrompt, string $userPrompt): array {
    // Simplified for logic flow
    return ['success' => TRUE, 'content' => ['body' => 'Generated content', 'ai_title' => 'Title', 'meta_description' => 'Meta', 'seo_keywords' => 'SEO']];
  }

  public function dispatchReadyToTarget(int $nid, bool $redispatch = FALSE, bool $dryRun = FALSE): array {
    $node = Node::load($nid);
    if (!$node) return ['success' => FALSE];
    $targetKey = ($node->bundle() === 'ready_article_no') ? 'no' : 'fo';
    $targets = $this->settings->get('myshop_targets') ?? [];
    $baseUrl = rtrim((string) $targets[$targetKey]['base_url'], '/');
    $endpoint = $baseUrl . "/jsonapi/node/" . $targets[$targetKey]['node_type'];

    $payload = $this->buildJsonApiPayload($targets[$targetKey]['node_type'], $node->label(), $node->get('body')->value ?? '', '', '');
    $options = [
      'headers' => array_merge($this->buildAuthHeaders($targets[$targetKey]['auth'] ?? []), ['Content-Type' => 'application/vnd.api+json', 'Accept' => 'application/vnd.api+json']),
      'json' => $payload,
    ];

    try {
      $res = $this->httpClient->request('POST', $endpoint, $options);
      $node->set('field_dispatch_status', 'dispatched');
      $node->save();
      return ['success' => TRUE];
    } catch (\Exception $e) {
      return ['success' => FALSE, 'message' => $e->getMessage()];
    }
  }

  public function runCycle(int $rawLimit = 30, int $readyLimit = 30, string $model = 'gpt-4o-mini', bool $doDispatch = TRUE): array {
    $log = [];
    $rawIds = $this->findRawCandidates($rawLimit);
    foreach ($rawIds as $id) { $this->promoteRawToReady((int)$id); $log[] = "RAW $id promoted"; }
    
    $readyToGen = $this->findReadyToGenerate($readyLimit);
    foreach ($readyToGen as $id) { $this->generateReadyContent((int)$id, $model); $log[] = "READY $id generated"; }

    if ($doDispatch) {
      $readyToDisp = $this->findReadyToDispatch($readyLimit);
      foreach ($readyToDisp as $id) { $this->dispatchReadyToTarget((int)$id); $log[] = "READY $id dispatched"; }
    }
    return ['success' => TRUE, 'log' => $log];
  }

  protected function buildJsonApiPayload($type, $title, $body, $meta, $keywords): array {
    return ['data' => ['type' => "node--$type", 'attributes' => ['title' => $title, 'body' => ['value' => $body, 'format' => 'basic_html']]]];
  }

  protected function buildAuthHeaders(array $auth): array {
    $type = strtolower((string) ($auth['type'] ?? 'none'));
    if ($type === 'basic') return ['Authorization' => 'Basic ' . base64_encode($auth['username'] . ':' . $auth['password'])];
    if ($type === 'bearer') return ['Authorization' => 'Bearer ' . $auth['token']];
    return [];
  }

  protected function getRawSource(NodeInterface $raw): array {
    return ['title' => $raw->label(), 'html' => $raw->get('field_original_html')->value ?? $raw->get('body')->value ?? ''];
  }

  protected function loadReadyByRaw(string $bundle, int $rawNid): ?NodeInterface {
    $ids = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', $bundle)->condition('field_source_raw_item', $rawNid)->range(0, 1)->execute();
    return $ids ? Node::load(reset($ids)) : NULL;
  }

  protected function getOpenAiApiKey(): string { return Settings::get('openai_api_key', ''); }

  protected function findRawCandidates($limit) { return \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'raw_item')->condition('field_ai_target', ['no', 'fo', 'both'], 'IN')->range(0, $limit)->execute(); }
  
  protected function findReadyToGenerate($limit) { return \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', ['ready_article_no', 'ready_article_fo'], 'IN')->condition('field_openai_batch_status', 'new')->range(0, $limit)->execute(); }

  protected function findReadyToDispatch($limit) { return \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', ['ready_article_no', 'ready_article_fo'], 'IN')->condition('field_openai_batch_status', 'done')->condition('field_dispatch_status', 'dispatched', '<>')->range(0, $limit)->execute(); }
  
  protected function setStatusIfFieldExists($id, $field, $val) { $n = Node::load($id); if($n && $n->hasField($field)) { $n->set($field, $val); $n->save(); } }
}
