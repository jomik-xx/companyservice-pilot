<?php

namespace Drupal\myshop_pipeline\Service;

use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;

/**
 * Minimal OpenAI Batch API client for Drupal.
 *
 * - Upload JSONL to /v1/files (purpose=batch)
 * - Create batch via /v1/batches (endpoint=/v1/responses, completion_window=24h)
 * - Poll batch status
 * - Download output file via /v1/files/{id}/content
 */
class OpenAIBatchClient {

  private ClientInterface $httpClient;
  private string $apiKey;
  private ?string $orgId;
  private ?string $projectId;

  public function __construct(
    ClientInterface $httpClient,
    string $apiKey = '',
    ?string $orgId = NULL,
    ?string $projectId = NULL,
  ) {
    $this->httpClient = $httpClient;
    $this->apiKey = $apiKey;
    $this->orgId = $orgId;
    $this->projectId = $projectId;
  }

  private function headers(): array {
    // Robust: allow runtime env fallback (CLI), then settings.php fallback.
    $key = $this->apiKey ?: (string) getenv('OPENAI_API_KEY');

    if ($key === '' && class_exists(Settings::class)) {
      $key = (string) Settings::get('openai_api_key', '');
    }

    if ($key === '') {
      throw new \RuntimeException(
        'Missing OpenAI API key. Set OPENAI_API_KEY for the web17 shell (CLI) or set $settings["openai_api_key"] in settings.php.'
      );
    }

    $h = [
      'Authorization' => 'Bearer ' . $key,
    ];

    // Optional headers (only if you use them).
    if (!empty($this->orgId)) {
      $h['OpenAI-Organization'] = $this->orgId;
    }
    if (!empty($this->projectId)) {
      $h['OpenAI-Project'] = $this->projectId;
    }

    return $h;
  }

  public function uploadJsonl(string $absolutePath): array {
    $resp = $this->httpClient->request('POST', 'https://api.openai.com/v1/files', [
      'headers' => $this->headers(),
      'multipart' => [
        [
          'name' => 'purpose',
          'contents' => 'batch',
        ],
        [
          'name' => 'file',
          'contents' => fopen($absolutePath, 'rb'),
          'filename' => basename($absolutePath),
          'headers' => ['Content-Type' => 'application/jsonl'],
        ],
      ],
      'timeout' => 60,
    ]);

    return json_decode((string) $resp->getBody(), TRUE) ?? [];
  }

  public function createBatch(string $inputFileId, string $endpoint = '/v1/responses'): array {
    $resp = $this->httpClient->request('POST', 'https://api.openai.com/v1/batches', [
      'headers' => $this->headers() + ['Content-Type' => 'application/json'],
      'json' => [
        'input_file_id' => $inputFileId,
        'endpoint' => $endpoint,
        'completion_window' => '24h',
      ],
      'timeout' => 60,
    ]);

    return json_decode((string) $resp->getBody(), TRUE) ?? [];
  }

  public function getBatch(string $batchId): array {
    $resp = $this->httpClient->request('GET', "https://api.openai.com/v1/batches/$batchId", [
      'headers' => $this->headers(),
      'timeout' => 60,
    ]);

    return json_decode((string) $resp->getBody(), TRUE) ?? [];
  }

  public function downloadFileContent(string $fileId): string {
    $resp = $this->httpClient->request('GET', "https://api.openai.com/v1/files/$fileId/content", [
      'headers' => $this->headers(),
      'timeout' => 120,
    ]);

    return (string) $resp->getBody();
  }

}

