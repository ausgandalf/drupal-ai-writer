<?php

namespace Drupal\ai_writer\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Thin wrapper around the OpenAI Chat Completions API.
 */
class OpenAiClient {

  const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

  /**
   * Environment variable checked for the API key before falling back to config.
   */
  const ENV_VAR = 'OPENAI_API_KEY';

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * Constructs an OpenAiClient.
   */
  public function __construct(ClientInterface $http_client, ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory) {
    $this->httpClient = $http_client;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('ai_writer');
  }

  /**
   * Whether the client has an API key from either the environment or config.
   */
  public function isConfigured() {
    return $this->getApiKey() !== '';
  }

  /**
   * Resolve the OpenAI API key.
   *
   * The OPENAI_API_KEY environment variable takes precedence; if it is not set,
   * the value stored in configuration is used.
   *
   * @return string
   *   The API key, or an empty string if none is available.
   */
  public function getApiKey() {
    $env = $this->readEnv();
    if ($env !== '') {
      return $env;
    }

    return trim((string) $this->configFactory->get('ai_writer.settings')->get('api_key'));
  }

  /**
   * Whether the active API key is being supplied by the environment.
   */
  public function isKeyFromEnvironment() {
    return $this->readEnv() !== '';
  }

  /**
   * Read the API key from the environment across the common exposure methods.
   *
   * Different hosts surface environment variables differently: some populate
   * the PHP process environment (getenv), others only populate the $_ENV or
   * $_SERVER superglobals (e.g. Apache SetEnv, some PaaS panels). Check all.
   *
   * @return string
   *   The trimmed value, or an empty string if not set anywhere.
   */
  protected function readEnv() {
    $sources = [
      getenv(self::ENV_VAR),
      $_ENV[self::ENV_VAR] ?? FALSE,
      $_SERVER[self::ENV_VAR] ?? FALSE,
    ];

    foreach ($sources as $value) {
      if (is_string($value) && trim($value) !== '') {
        return trim($value);
      }
    }

    return '';
  }

  /**
   * Generate content from a user instruction.
   *
   * @param string $prompt
   *   The user's writing instruction.
   *
   * @return string
   *   The generated HTML content.
   *
   * @throws \RuntimeException
   *   When the request cannot be completed.
   */
  public function generate($prompt) {
    $config = $this->configFactory->get('ai_writer.settings');
    $api_key = $this->getApiKey();

    if ($api_key === '') {
      throw new \RuntimeException('AI Writer is not configured. Set the OPENAI_API_KEY environment variable or add a key on the settings page.');
    }

    $payload = [
      'model' => $config->get('model') ?: 'gpt-4o-mini',
      'messages' => [
        [
          'role' => 'system',
          'content' => $config->get('system_prompt') ?: 'You are a helpful writing assistant. Respond with clean semantic HTML.',
        ],
        [
          'role' => 'user',
          'content' => $prompt,
        ],
      ],
      'max_tokens' => (int) ($config->get('max_tokens') ?: 1500),
      'temperature' => (float) ($config->get('temperature') ?? 0.7),
    ];

    try {
      $response = $this->httpClient->request('POST', self::ENDPOINT, [
        'headers' => [
          'Authorization' => 'Bearer ' . $api_key,
          'Content-Type' => 'application/json',
        ],
        'json' => $payload,
        'timeout' => 60,
      ]);
    }
    catch (GuzzleException $e) {
      $this->logger->error('OpenAI request failed: @message', ['@message' => $e->getMessage()]);
      throw new \RuntimeException('The request to OpenAI failed: ' . $this->extractApiError($e));
    }

    $data = json_decode((string) $response->getBody(), TRUE);
    $content = $data['choices'][0]['message']['content'] ?? NULL;

    if ($content === NULL || $content === '') {
      throw new \RuntimeException('OpenAI returned an empty response.');
    }

    return $this->stripCodeFences(trim($content));
  }

  /**
   * Pull a readable error message out of a Guzzle exception body.
   */
  protected function extractApiError(GuzzleException $e) {
    if (method_exists($e, 'getResponse') && $e->getResponse()) {
      $body = json_decode((string) $e->getResponse()->getBody(), TRUE);
      if (!empty($body['error']['message'])) {
        return $body['error']['message'];
      }
    }
    return $e->getMessage();
  }

  /**
   * Remove Markdown code fences the model may wrap the HTML in.
   */
  protected function stripCodeFences($content) {
    if (preg_match('/^```(?:html)?\s*(.*?)\s*```$/is', $content, $matches)) {
      return trim($matches[1]);
    }
    return $content;
  }

}
