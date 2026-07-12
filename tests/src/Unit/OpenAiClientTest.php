<?php

namespace Drupal\Tests\ai_writer\Unit;

use Drupal\ai_writer\Service\OpenAiClient;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Unit tests for the OpenAI client service.
 *
 * These tests drive the real Guzzle client through a MockHandler, so the
 * service's request building, response parsing and error handling are all
 * exercised without making a real network call.
 *
 * @coversDefaultClass \Drupal\ai_writer\Service\OpenAiClient
 * @group ai_writer
 */
class OpenAiClientTest extends UnitTestCase {

  /**
   * Captured Guzzle transactions (request/response history).
   *
   * @var array
   */
  protected $history = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Make sure no ambient environment key leaks into the tests.
    $this->clearEnvKey();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->clearEnvKey();
    parent::tearDown();
  }

  /**
   * Builds a service whose HTTP client returns the queued responses.
   *
   * @param array $queue
   *   Responses/exceptions for the MockHandler to return in order.
   * @param array $config
   *   Overrides for the ai_writer.settings config values.
   *
   * @return \Drupal\ai_writer\Service\OpenAiClient
   *   The configured service.
   */
  protected function buildService(array $queue, array $config = []) {
    $this->history = [];

    $mock = new MockHandler($queue);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($this->history));
    $http_client = new Client(['handler' => $stack]);

    $config += [
      'api_key' => 'sk-config-key',
      'model' => 'gpt-4o-mini',
      'system_prompt' => 'You are a test assistant.',
      'max_tokens' => 1500,
      'temperature' => 0.7,
    ];

    $config_object = $this->createMock(ImmutableConfig::class);
    $config_object->method('get')->willReturnCallback(function ($key) use ($config) {
      return $config[$key] ?? NULL;
    });

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')
      ->with('ai_writer.settings')
      ->willReturn($config_object);

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    return new OpenAiClient($http_client, $config_factory, $logger_factory);
  }

  /**
   * Builds a well-formed OpenAI chat completion response body.
   */
  protected function completion($content) {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
      'choices' => [
        ['message' => ['role' => 'assistant', 'content' => $content]],
      ],
    ]));
  }

  /**
   * Returns the last captured outgoing request.
   */
  protected function lastRequest(): RequestInterface {
    $this->assertNotEmpty($this->history, 'An HTTP request was made.');
    return end($this->history)['request'];
  }

  /**
   * @covers ::generate
   */
  public function testGenerateReturnsContentAndSendsCorrectRequest() {
    $html = '<h2>Result</h2><p>Maharabali won the slap fight.</p>';
    $service = $this->buildService([$this->completion($html)]);

    $result = $service->generate('Write about the slap fight result.');

    // The parsed content is returned verbatim.
    $this->assertSame($html, $result);

    // The request hit the OpenAI endpoint with the right method.
    $request = $this->lastRequest();
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame(OpenAiClient::ENDPOINT, (string) $request->getUri());

    // The API key from config is sent as a Bearer token.
    $this->assertSame('Bearer sk-config-key', $request->getHeaderLine('Authorization'));

    // The JSON payload carries the model, prompt and system prompt.
    $payload = json_decode((string) $request->getBody(), TRUE);
    $this->assertSame('gpt-4o-mini', $payload['model']);
    $this->assertSame('system', $payload['messages'][0]['role']);
    $this->assertSame('You are a test assistant.', $payload['messages'][0]['content']);
    $this->assertSame('user', $payload['messages'][1]['role']);
    $this->assertSame('Write about the slap fight result.', $payload['messages'][1]['content']);
    $this->assertSame(1500, $payload['max_tokens']);
    $this->assertSame(0.7, $payload['temperature']);
  }

  /**
   * @covers ::stripCodeFences
   * @covers ::generate
   */
  public function testMarkdownCodeFencesAreStripped() {
    $service = $this->buildService([
      $this->completion("```html\n<p>Fenced content.</p>\n```"),
    ]);

    $this->assertSame('<p>Fenced content.</p>', $service->generate('Anything.'));
  }

  /**
   * @covers ::generate
   */
  public function testMissingApiKeyThrows() {
    $service = $this->buildService([], ['api_key' => '']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('not configured');
    $service->generate('Anything.');
  }

  /**
   * @covers ::generate
   */
  public function testEmptyContentThrows() {
    $service = $this->buildService([$this->completion('')]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('empty response');
    $service->generate('Anything.');
  }

  /**
   * @covers ::generate
   * @covers ::extractApiError
   */
  public function testApiErrorMessageIsSurfaced() {
    // A 401 with a JSON error body — Guzzle throws, the service unwraps it.
    $service = $this->buildService([
      new Response(401, ['Content-Type' => 'application/json'], json_encode([
        'error' => ['message' => 'Incorrect API key provided.'],
      ])),
    ]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Incorrect API key provided.');
    $service->generate('Anything.');
  }

  /**
   * @covers ::getApiKey
   * @covers ::isKeyFromEnvironment
   */
  public function testEnvironmentKeyTakesPrecedenceOverConfig() {
    putenv('OPENAI_API_KEY=sk-env-key');

    $service = $this->buildService([$this->completion('<p>ok</p>')], [
      'api_key' => 'sk-config-key',
    ]);

    $this->assertTrue($service->isKeyFromEnvironment());
    $this->assertSame('sk-env-key', $service->getApiKey());

    $service->generate('Anything.');
    $this->assertSame('Bearer sk-env-key', $this->lastRequest()->getHeaderLine('Authorization'));
  }

  /**
   * @covers ::getApiKey
   * @covers ::isConfigured
   */
  public function testConfigKeyUsedWhenNoEnvironmentKey() {
    $service = $this->buildService([], ['api_key' => 'sk-config-key']);

    $this->assertFalse($service->isKeyFromEnvironment());
    $this->assertTrue($service->isConfigured());
    $this->assertSame('sk-config-key', $service->getApiKey());
  }

  /**
   * Removes the API key from every environment source.
   */
  protected function clearEnvKey() {
    putenv('OPENAI_API_KEY');
    unset($_ENV['OPENAI_API_KEY'], $_SERVER['OPENAI_API_KEY']);
  }

}
