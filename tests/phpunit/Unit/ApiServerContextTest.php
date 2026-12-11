<?php

declare(strict_types=1);

namespace DrevOps\BehatPhpServer\Tests\Unit;

use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use DrevOps\BehatPhpServer\ApiServerContext;
use DrevOps\BehatPhpServer\Tests\Traits\BehatDefinitionTrait;
use DrevOps\BehatPhpServer\Tests\Traits\ReflectionTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Tests the API server context.
 *
 * @phpstan-type HistoryTransaction array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: mixed, options: array<array-key, mixed>}
 */
#[CoversClass(ApiServerContext::class)]
final class ApiServerContextTest extends TestCase {

  use BehatDefinitionTrait;
  use ReflectionTrait;

  /**
   * Test that the created client applies its options to a request.
   *
   * @param string $server_url
   *   Server URL to mock.
   * @param array<string, mixed> $additional_options
   *   Additional options for client.
   * @param string $expected_uri
   *   The URI the request is expected to be sent to.
   * @param array<string, mixed> $expected_options
   *   Request options expected to reach the handler.
   */
  #[DataProvider('dataProviderCreateHttpClient')]
  public function testCreateHttpClient(string $server_url, array $additional_options, string $expected_uri, array $expected_options): void {
    $context = $this->getMockBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getServerUrl'])
      ->getMock();

    $context->expects($this->once())
      ->method('getServerUrl')
      ->willReturn($server_url);

    $history = new \ArrayObject();
    $options = ['handler' => $this->createHandlerStack([new Response(500)], $history)] + $additional_options;

    $client = self::callProtectedMethod($context, 'createHttpClient', [$options]);

    $this->assertInstanceOf(Client::class, $client);

    $response = $client->request('GET', '/admin/status');

    $this->assertSame(500, $response->getStatusCode());
    $this->assertSame($expected_uri, (string) $this->getHistoryRequest($history, 0)->getUri());

    $sent_options = $this->getHistoryTransaction($history, 0)['options'];

    foreach ($expected_options as $name => $expected) {
      $this->assertArrayHasKey($name, $sent_options);
      $this->assertSame($expected, $sent_options[$name]);
    }
  }

  /**
   * Data provider for createHttpClient tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderCreateHttpClient(): \Iterator {
    yield 'defaults' => [
      'server_url' => 'http://test.example',
      'additional_options' => [],
      'expected_uri' => 'http://test.example/admin/status',
      'expected_options' => [
        RequestOptions::HTTP_ERRORS => FALSE,
        RequestOptions::CONNECT_TIMEOUT => ApiServerContext::DEFAULT_CONNECT_TIMEOUT,
        RequestOptions::TIMEOUT => ApiServerContext::DEFAULT_REQUEST_TIMEOUT,
        RequestOptions::READ_TIMEOUT => ApiServerContext::DEFAULT_READ_TIMEOUT,
      ],
    ];
    yield 'additional option' => [
      'server_url' => 'https://test.example',
      'additional_options' => [RequestOptions::VERIFY => FALSE],
      'expected_uri' => 'https://test.example/admin/status',
      'expected_options' => [
        RequestOptions::HTTP_ERRORS => FALSE,
        RequestOptions::CONNECT_TIMEOUT => ApiServerContext::DEFAULT_CONNECT_TIMEOUT,
        RequestOptions::TIMEOUT => ApiServerContext::DEFAULT_REQUEST_TIMEOUT,
        RequestOptions::READ_TIMEOUT => ApiServerContext::DEFAULT_READ_TIMEOUT,
        RequestOptions::VERIFY => FALSE,
      ],
    ];
    yield 'additional option replaces a default' => [
      'server_url' => 'http://test.example',
      'additional_options' => [RequestOptions::TIMEOUT => 30],
      'expected_uri' => 'http://test.example/admin/status',
      'expected_options' => [
        RequestOptions::HTTP_ERRORS => FALSE,
        RequestOptions::CONNECT_TIMEOUT => ApiServerContext::DEFAULT_CONNECT_TIMEOUT,
        RequestOptions::TIMEOUT => 30,
        RequestOptions::READ_TIMEOUT => ApiServerContext::DEFAULT_READ_TIMEOUT,
      ],
    ];
  }

  /**
   * Test prepareResponse method with various inputs.
   *
   * @param string $json_input
   *   JSON input to test.
   * @param array<string, mixed> $expected_values
   *   Expected values to check in the result.
   */
  #[DataProvider('dataProviderPrepareResponse')]
  public function testPrepareResponse(string $json_input, array $expected_values): void {
    $context = $this->getStubBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['printDebug'])
      ->getStub();

    $result = self::callProtectedMethod($context, 'prepareResponse', [$json_input]);

    $this->assertIsArray($result);
    $this->assertCount(1, $result);

    foreach ($expected_values as $key => $expected) {
      if ($key === 'body_raw') {
        $this->assertIsArray($result[0], 'Result should be an array');
        $this->assertArrayHasKey('body', $result[0], 'Result should have a body key');
        $this->assertIsString($expected, 'Body raw value should be a string');
        $this->assertEquals(base64_encode($expected), $result[0]['body'], 'Body should be base64 encoded correctly');

        continue;
      }

      $path = explode('.', $key);
      $value = $result[0];
      $this->assertIsArray($value, 'Result should be an array');

      foreach ($path as $segment) {
        $this->assertIsArray($value, 'Value should be an array before accessing key');
        $this->assertArrayHasKey($segment, $value, sprintf('Array should have key "%s"', $segment));
        $value = $value[$segment];
      }

      $this->assertEquals($expected, $value);
    }
  }

  /**
   * Data provider for prepareResponse tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderPrepareResponse(): \Iterator {
    yield 'code only' => [
      'json_input' => '{"code": 200}',
      'expected_values' => [
        'code' => 200,
        'reason' => 'OK',
        'body_raw' => '',
      ],
    ];
    yield 'full response' => [
      'json_input' => '{"code": 404, "reason": "Not Found", "headers": {"Content-Type": "application/json"}, "body": "test"}',
      'expected_values' => [
        'code' => 404,
        'reason' => 'Not Found',
        'headers.Content-Type' => 'application/json',
        'body_raw' => 'test',
      ],
    ];
    yield 'array body' => [
      'json_input' => '{"code": 200, "body": {"key": "value"}}',
      'expected_values' => [
        'code' => 200,
        'body_raw' => json_encode(['key' => 'value']),
      ],
    ];
  }

  /**
   * Test prepareResponse with invalid inputs.
   *
   * @param string $json_input
   *   JSON input to test.
   * @param class-string<\Throwable> $exception_class
   *   Expected exception class.
   * @param string $exception_message
   *   Expected exception message.
   */
  #[DataProvider('dataProviderPrepareResponseInvalid')]
  public function testPrepareResponseInvalid(string $json_input, string $exception_class, string $exception_message): void {
    $context = $this->getStubBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['printDebug'])
      ->getStub();

    if (!class_exists($exception_class)) {
      $this->fail(sprintf('Exception class %s does not exist', $exception_class));
    }

    $this->expectException($exception_class);
    $this->expectExceptionMessage($exception_message);

    self::callProtectedMethod($context, 'prepareResponse', [$json_input]);
  }

  /**
   * Data provider for prepareResponse with invalid inputs.
   *
   * @return \Iterator<string, array{json_input: string, exception_class: class-string<\Throwable>, exception_message: string}>
   *   Test cases.
   */
  public static function dataProviderPrepareResponseInvalid(): \Iterator {
    yield 'invalid JSON' => [
      'json_input' => 'invalid json',
      'exception_class' => \InvalidArgumentException::class,
      'exception_message' => 'Request data is not a valid JSON.',
    ];
    yield 'non-numeric code' => [
      'json_input' => '{"code": "not-a-number"}',
      'exception_class' => \InvalidArgumentException::class,
      'exception_message' => 'Status code must be a number.',
    ];
    yield 'empty reason' => [
      'json_input' => '{"code": 200, "reason": ""}',
      'exception_class' => \InvalidArgumentException::class,
      'exception_message' => 'Reason must be a non-empty string.',
    ];
    yield 'non-string reason' => [
      'json_input' => '{"code": 200, "reason": 404}',
      'exception_class' => \InvalidArgumentException::class,
      'exception_message' => 'Reason must be a non-empty string.',
    ];
    yield 'non-array headers' => [
      'json_input' => '{"code": 200, "headers": "not-an-array"}',
      'exception_class' => \InvalidArgumentException::class,
      'exception_message' => 'Headers must be an array.',
    ];
  }

  /**
   * Test apiWillRespondWithJson method with different scenarios.
   *
   * @param string $json_content
   *   JSON content for PyStringNode.
   * @param string|null $code
   *   Status code parameter or null.
   * @param int $expected_code
   *   Expected code in the result.
   */
  #[DataProvider('dataProviderApiWillRespondWithJson')]
  public function testApiWillRespondWithJson(string $json_content, ?string $code, int $expected_code): void {
    $context = $this->getMockBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['apiWillRespondWith'])
      ->getMock();

    $py_string_node = new PyStringNode([$json_content], 1);

    $context->expects($this->once())
      ->method('apiWillRespondWith')
      ->willReturnCallback(function (PyStringNode $node) use ($expected_code): null {
        $raw_data = $node->getRaw();
        $data = json_decode($raw_data, TRUE);
        $this->assertIsArray($data, 'Decoded data should be an array');
        $this->assertArrayHasKey('code', $data, 'Data should have a code key');
        $this->assertEquals($expected_code, $data['code']);
        $this->assertArrayHasKey('body', $data, 'Data should have a body key');
        $this->assertIsArray($data['body'], 'Body should be an array');

        return NULL;
      });

    $context->apiWillRespondWithJson($py_string_node, $code);
  }

  /**
   * Data provider for apiWillRespondWithJson tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiWillRespondWithJson(): \Iterator {
    yield 'default code' => [
      'json_content' => '{"key": "value"}',
      'code' => NULL,
      'expected_code' => 200,
    ];
    yield 'custom code' => [
      'json_content' => '{"key": "value"}',
      'code' => '201',
      'expected_code' => 201,
    ];
    yield 'custom code 404' => [
      'json_content' => '{"error": "not found"}',
      'code' => '404',
      'expected_code' => 404,
    ];
  }

  /**
   * Test that a body that is not valid JSON is rejected before it is queued.
   *
   * @param string $json_content
   *   JSON content for PyStringNode.
   */
  #[DataProvider('dataProviderApiWillRespondWithJsonThrowsOnInvalidJson')]
  public function testApiWillRespondWithJsonThrowsOnInvalidJson(string $json_content): void {
    $context = $this->getMockBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['apiWillRespondWith'])
      ->getMock();

    $context->expects($this->never())->method('apiWillRespondWith');

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Body must be valid JSON.');

    $context->apiWillRespondWithJson(new PyStringNode([$json_content], 1));
  }

  /**
   * Data provider for testApiWillRespondWithJsonThrowsOnInvalidJson().
   *
   * @return \Iterator<string, array<string, string>>
   *   Test cases.
   */
  public static function dataProviderApiWillRespondWithJsonThrowsOnInvalidJson(): \Iterator {
    yield 'not JSON' => [
      'json_content' => 'not json',
    ];
    yield 'empty' => [
      'json_content' => '',
    ];
    yield 'unterminated object' => [
      'json_content' => '{"key": "value"',
    ];
  }

  /**
   * Test fixture paths in constructor.
   *
   * @param array<string>|string|null $paths
   *   Fixture paths to test.
   * @param array<string> $expected_paths
   *   Expected fixture paths.
   */
  #[DataProvider('dataProviderConstructorFixturesPaths')]
  public function testConstructorFixturesPaths(array|string|null $paths, array $expected_paths): void {
    $context = new ApiServerContext(paths: $paths);

    $this->assertSame($expected_paths, self::getProtectedValue($context, 'fixturesPaths'));
  }

  /**
   * Data provider for testConstructorFixturesPaths.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderConstructorFixturesPaths(): \Iterator {
    yield 'no paths' => [
      'paths' => NULL,
      'expected_paths' => [],
    ];
    yield 'string path' => [
      'paths' => '/path/to/fixtures',
      'expected_paths' => ['/path/to/fixtures'],
    ];
    yield 'array of paths' => [
      'paths' => ['/path/to/fixtures1', '/path/to/fixtures2'],
      'expected_paths' => ['/path/to/fixtures1', '/path/to/fixtures2'],
    ];
    yield 'empty array' => [
      'paths' => [],
      'expected_paths' => [],
    ];
    yield 'empty string' => [
      'paths' => '',
      'expected_paths' => [],
    ];
    yield 'numeric string path' => [
      'paths' => '123',
      'expected_paths' => ['123'],
    ];
  }

  /**
   * Test that the webroot falls back to the bundled API server directory.
   *
   * @param string|null $webroot
   *   Webroot passed to the constructor.
   * @param string $expected_webroot
   *   Expected webroot.
   */
  #[DataProvider('dataProviderConstructorWebroot')]
  public function testConstructorWebroot(?string $webroot, string $expected_webroot): void {
    $context = new ApiServerContext($webroot);

    $this->assertSame($expected_webroot, self::getProtectedValue($context, 'webroot'));
  }

  /**
   * Data provider for testConstructorWebroot.
   *
   * @return \Iterator<string, array<string, string|null>>
   *   Test cases.
   */
  public static function dataProviderConstructorWebroot(): \Iterator {
    yield 'not set' => [
      'webroot' => NULL,
      'expected_webroot' => ApiServerContext::DEFAULT_WEBROOT,
    ];
    yield 'empty' => [
      'webroot' => '',
      'expected_webroot' => ApiServerContext::DEFAULT_WEBROOT,
    ];
    yield 'custom' => [
      'webroot' => __DIR__,
      'expected_webroot' => __DIR__,
    ];
  }

  /**
   * Create a context whose HTTP client returns a canned set of responses.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response> $queue
   *   Responses to return, in the order they are requested.
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Populated with the transactions the client performed.
   * @param string[] $fixtures_paths
   *   Fixture paths to configure on the context.
   *
   * @return \PHPUnit\Framework\MockObject\Stub&\DrevOps\BehatPhpServer\ApiServerContext
   *   Context with a canned client and stubbed server lifecycle methods.
   */
  protected function createContextWithClient(array $queue, \ArrayObject $history = new \ArrayObject(), array $fixtures_paths = []): ApiServerContext {
    $context = $this->getStubBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['isRunning', 'start'])
      ->getStub();

    $this->replaceClient($context, $queue, $history, $fixtures_paths);

    return $context;
  }

  /**
   * Create a context mock whose HTTP client returns a canned set of responses.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response> $queue
   *   Responses to return, in the order they are requested.
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Populated with the transactions the client performed.
   *
   * @return \PHPUnit\Framework\MockObject\MockObject&\DrevOps\BehatPhpServer\ApiServerContext
   *   Context with a canned client and mocked server lifecycle methods.
   */
  protected function createMockContextWithClient(array $queue, \ArrayObject $history = new \ArrayObject()): ApiServerContext {
    $context = $this->getMockBuilder(ApiServerContext::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['isRunning', 'start'])
      ->getMock();

    $this->replaceClient($context, $queue, $history);

    return $context;
  }

  /**
   * Replace the context's HTTP client with one that returns canned responses.
   *
   * @param \DrevOps\BehatPhpServer\ApiServerContext $context
   *   Context to configure.
   * @param array<int, \GuzzleHttp\Psr7\Response> $queue
   *   Responses to return, in the order they are requested.
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Populated with the transactions the client performed.
   * @param string[] $fixtures_paths
   *   Fixture paths to configure on the context.
   */
  protected function replaceClient(ApiServerContext $context, array $queue, \ArrayObject $history, array $fixtures_paths = []): void {
    // Mirror the production client, which reports failures through the status
    // code rather than by throwing.
    $client = new Client(['handler' => $this->createHandlerStack($queue, $history), 'http_errors' => FALSE]);

    self::setProtectedValue($context, 'client', $client);
    self::setProtectedValue($context, 'debug', FALSE);
    self::setProtectedValue($context, 'fixturesPaths', $fixtures_paths);
  }

  /**
   * Create a handler stack that returns canned responses and records history.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response> $queue
   *   Responses to return, in the order they are requested.
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Populated with the transactions the client performed.
   *
   * @return \GuzzleHttp\HandlerStack<callable(\Psr\Http\Message\RequestInterface, array<array-key, mixed>): \GuzzleHttp\Promise\PromiseInterface<\Psr\Http\Message\ResponseInterface, mixed>>
   *   The handler stack.
   */
  protected function createHandlerStack(array $queue, \ArrayObject $history): HandlerStack {
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));

    return $stack;
  }

  /**
   * Get the transaction recorded at the given position of the client history.
   *
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Transactions recorded by the client.
   * @param int $index
   *   Position to read.
   *
   * @return HistoryTransaction
   *   The recorded transaction.
   */
  protected function getHistoryTransaction(\ArrayObject $history, int $index): array {
    $transaction = $history[$index] ?? NULL;

    if ($transaction === NULL) {
      $this->fail(sprintf('No transaction was recorded at position %d.', $index));
    }

    return $transaction;
  }

  /**
   * Get the request recorded at the given position of the client history.
   *
   * @param \ArrayObject<int, HistoryTransaction> $history
   *   Transactions recorded by the client.
   * @param int $index
   *   Position to read.
   *
   * @return \Psr\Http\Message\RequestInterface
   *   The recorded request.
   */
  protected function getHistoryRequest(\ArrayObject $history, int $index): RequestInterface {
    return $this->getHistoryTransaction($history, $index)['request'];
  }

  /**
   * Decode the queued response carried by a recorded request.
   *
   * @param \Psr\Http\Message\RequestInterface $request
   *   The recorded request.
   *
   * @return array<mixed, mixed>
   *   The first queued response of the payload.
   */
  protected function decodeQueuedResponse(RequestInterface $request): array {
    $decoded = json_decode((string) $request->getBody(), TRUE);

    if (!is_array($decoded) || !isset($decoded[0]) || !is_array($decoded[0])) {
      $this->fail('Request body does not carry a queued response payload.');
    }

    return $decoded[0];
  }

  /**
   * Read a string value out of a queued response payload.
   *
   * @param array<mixed, mixed> $payload
   *   The queued response payload.
   * @param string $key
   *   Key to read.
   *
   * @return string
   *   The value.
   */
  protected function getQueuedResponseString(array $payload, string $key): string {
    $value = $payload[$key] ?? NULL;

    if (!is_string($value)) {
      $this->fail(sprintf('Queued response key "%s" is not a string.', $key));
    }

    return $value;
  }

  /**
   * Read the headers out of a queued response payload.
   *
   * @param array<mixed, mixed> $payload
   *   The queued response payload.
   *
   * @return array<mixed, mixed>
   *   The headers.
   */
  protected function getQueuedResponseHeaders(array $payload): array {
    $headers = $payload['headers'] ?? NULL;

    if (!is_array($headers)) {
      $this->fail('Queued response does not carry headers.');
    }

    return $headers;
  }

  /**
   * Test that an already running server only gets a status check.
   */
  public function testApiIsRunningWhenServerResponds(): void {
    $history = new \ArrayObject();
    $context = $this->createMockContextWithClient([new Response(200)], $history);
    $context->expects($this->once())->method('isRunning')->willReturn(TRUE);
    $context->expects($this->never())->method('start');

    $context->apiIsRunning();

    $this->assertCount(1, $history);
    $this->assertSame('/admin/status', (string) $this->getHistoryRequest($history, 0)->getUri());
  }

  /**
   * Test that a stopped server is started before the status check.
   */
  public function testApiIsRunningStartsStoppedServer(): void {
    $history = new \ArrayObject();
    $context = $this->createMockContextWithClient([new Response(200)], $history);
    $context->expects($this->once())->method('isRunning')->willReturn(FALSE);
    $context->expects($this->once())->method('start');

    $context->apiIsRunning();

    $this->assertCount(1, $history);
  }

  /**
   * Test that a non-200 status response is reported as a failure.
   */
  public function testApiIsRunningThrowsOnUnexpectedStatus(): void {
    $context = $this->createMockContextWithClient([new Response(503)]);
    $context->expects($this->once())->method('isRunning')->willReturn(TRUE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('API server is not up.');

    $context->apiIsRunning();
  }

  /**
   * Test that resetting clears both the responses and the requests.
   */
  public function testApiIsReset(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([new Response(200), new Response(200)], $history);

    $context->apiIsReset();

    $this->assertCount(2, $history);

    $responses_request = $this->getHistoryRequest($history, 0);
    $this->assertSame('DELETE', $responses_request->getMethod());
    $this->assertSame('/admin/responses', (string) $responses_request->getUri());

    $requests_request = $this->getHistoryRequest($history, 1);
    $this->assertSame('DELETE', $requests_request->getMethod());
    $this->assertSame('/admin/requests', (string) $requests_request->getUri());
  }

  /**
   * Test that a failure of either delete is reported.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response> $queue
   *   Responses the client returns, in the order they are requested.
   * @param string $expected_message
   *   The expected exception message.
   * @param int $expected_requests
   *   The number of requests expected to reach the server.
   */
  #[DataProvider('dataProviderApiIsResetThrowsOnFailure')]
  public function testApiIsResetThrowsOnFailure(array $queue, string $expected_message, int $expected_requests): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient($queue, $history);
    $exception = NULL;

    // The transaction count is asserted after the throw, so the exception is
    // captured instead of declared with expectException(). Nothing inside the
    // try block may call fail(): AssertionFailedError descends from
    // RuntimeException, so the catch below would absorb it.
    try {
      $context->apiIsReset();
    }
    catch (\RuntimeException $runtime_exception) {
      $exception = $runtime_exception;
    }

    $this->assertInstanceOf(\RuntimeException::class, $exception);
    $this->assertSame($expected_message, $exception->getMessage());
    $this->assertCount($expected_requests, $history);
  }

  /**
   * Data provider for reset failure tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiIsResetThrowsOnFailure(): \Iterator {
    yield 'responses delete fails' => [
      'queue' => [new Response(500)],
      'expected_message' => 'Failed to delete the API responses.',
      'expected_requests' => 1,
    ];
    yield 'requests delete fails' => [
      'queue' => [new Response(200), new Response(500)],
      'expected_message' => 'Failed to delete the API requests.',
      'expected_requests' => 2,
    ];
  }

  /**
   * Test clearing the queued responses.
   */
  public function testApiHasNoResponses(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([new Response(200)], $history);

    $context->apiHasNoResponses();

    $this->assertCount(1, $history);

    $request = $this->getHistoryRequest($history, 0);
    $this->assertSame('DELETE', $request->getMethod());
    $this->assertSame('/admin/responses', (string) $request->getUri());
  }

  /**
   * Test that a failure to clear the queued responses is reported.
   */
  public function testApiHasNoResponsesThrowsOnFailure(): void {
    $context = $this->createContextWithClient([new Response(500)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to delete the API responses.');

    $context->apiHasNoResponses();
  }

  /**
   * Test that a failure to fetch the received requests is reported.
   */
  public function testApiDebugRequestsThrowsOnFailure(): void {
    $context = $this->createContextWithClient([new Response(500)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to fetch the API requests.');

    $context->apiDebugRequests();
  }

  /**
   * Test queueing a response.
   */
  public function testApiWillRespondWith(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([new Response(201)], $history);

    $context->apiWillRespondWith(new PyStringNode(['{"code": 201, "body": "hello"}'], 1));

    $this->assertCount(1, $history);

    $request = $this->getHistoryRequest($history, 0);
    $this->assertSame('PUT', $request->getMethod());
    $this->assertSame('/admin/responses', (string) $request->getUri());

    $queued = $this->decodeQueuedResponse($request);
    $this->assertEquals(201, $queued['code']);
    $this->assertSame('hello', base64_decode($this->getQueuedResponseString($queued, 'body')));
  }

  /**
   * Test that a failure to queue a response is reported.
   */
  public function testApiWillRespondWithThrowsOnFailure(): void {
    $reason = 'Invalid response #1 payload: Response code must be a number between 100 and 599.';
    $context = $this->createContextWithClient([new Response(400, [], NULL, '1.1', $reason)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to set the API response: ' . $reason);

    $context->apiWillRespondWith(new PyStringNode(['{"code": 42}'], 1));
  }

  /**
   * Test that a file response carries the content type for its extension.
   *
   * @param string $file_path
   *   Fixture file to queue.
   * @param string $expected_type
   *   Expected Content-Type header.
   */
  #[DataProvider('dataProviderApiWillRespondWithFile')]
  public function testApiWillRespondWithFile(string $file_path, string $expected_type): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([new Response(201)], $history, [__DIR__ . '/../../behat/fixtures', __DIR__ . '/../../behat/fixtures2']);

    $context->apiWillRespondWithFile($file_path);

    $queued = $this->decodeQueuedResponse($this->getHistoryRequest($history, 0));

    $this->assertEquals(200, $queued['code']);
    $this->assertEquals($expected_type, $this->getQueuedResponseHeaders($queued)['Content-Type'] ?? NULL);
    $this->assertNotEmpty($queued['body']);
  }

  /**
   * Data provider for file response tests.
   *
   * @return \Iterator<string, array<string, string>>
   *   Test cases.
   */
  public static function dataProviderApiWillRespondWithFile(): \Iterator {
    yield 'json' => [
      'file_path' => 'test_data.json',
      'expected_type' => 'application/json',
    ];
    yield 'xml' => [
      'file_path' => 'test_content.xml',
      'expected_type' => 'application/xml',
    ];
    yield 'html' => [
      'file_path' => 'test_page.html',
      'expected_type' => 'text/html',
    ];
    yield 'txt found in the second path' => [
      'file_path' => 'secondary_data.txt',
      'expected_type' => 'text/plain',
    ];
    yield 'unknown extension falls back to binary' => [
      'file_path' => 'test_data.bin',
      'expected_type' => 'application/octet-stream',
    ];
  }

  /**
   * Test queueing a file response with a custom status code.
   */
  public function testApiWillRespondWithFileCustomCode(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([new Response(201)], $history, [__DIR__ . '/../../behat/fixtures']);

    $context->apiWillRespondWithFile('test_data.json', '404');

    $queued = $this->decodeQueuedResponse($this->getHistoryRequest($history, 0));

    $this->assertEquals(404, $queued['code']);
  }

  /**
   * Test that a file response without fixture paths is reported.
   */
  public function testApiWillRespondWithFileThrowsWithoutPaths(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([], $history);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('File "test_data.json" cannot be found because no fixture paths are configured. Set the "paths" option of the context.');

    $context->apiWillRespondWithFile('test_data.json');
  }

  /**
   * Test that a missing fixture file reports every path that was searched.
   *
   * @param string[] $fixtures_paths
   *   Fixture paths to configure on the context.
   * @param string $file_path
   *   Fixture file to queue.
   */
  #[DataProvider('dataProviderApiWillRespondWithFileThrowsWhenMissing')]
  public function testApiWillRespondWithFileThrowsWhenMissing(array $fixtures_paths, string $file_path): void {
    $context = $this->createContextWithClient([], new \ArrayObject(), $fixtures_paths);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(sprintf('File "%s" does not exist in any of the configured fixture paths: %s', $file_path, implode(', ', $fixtures_paths)));

    $context->apiWillRespondWithFile($file_path);
  }

  /**
   * Data provider for testApiWillRespondWithFileThrowsWhenMissing().
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiWillRespondWithFileThrowsWhenMissing(): \Iterator {
    yield 'missing file' => [
      'fixtures_paths' => ['/nonexistent/one', '/nonexistent/two'],
      'file_path' => 'missing.json',
    ];
    yield 'directory with the file name' => [
      'fixtures_paths' => [__DIR__ . '/../../behat'],
      'file_path' => 'fixtures',
    ];
  }

  /**
   * Test asserting the number of queued responses.
   *
   * @param string $header_value
   *   Value of the header returned by the server.
   * @param string $expected_count
   *   Count to assert against.
   * @param bool $expect_exception
   *   Whether the assertion is expected to fail.
   */
  #[DataProvider('dataProviderApiShouldHaveQueuedResponses')]
  public function testApiShouldHaveQueuedResponses(string $header_value, string $expected_count, bool $expect_exception): void {
    $context = $this->createContextWithClient([new Response(200, ['X-Queued-Responses' => $header_value])]);

    if ($expect_exception) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage(sprintf('Expected %s queued responses, got %s', $expected_count, $header_value));
    }

    $context->apiShouldHaveQueuedResponses($expected_count);

    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for queued response count tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldHaveQueuedResponses(): \Iterator {
    yield 'matching count' => [
      'header_value' => '3',
      'expected_count' => '3',
      'expect_exception' => FALSE,
    ];
    yield 'empty queue' => [
      'header_value' => '0',
      'expected_count' => '0',
      'expect_exception' => FALSE,
    ];
    yield 'mismatched count' => [
      'header_value' => '1',
      'expected_count' => '5',
      'expect_exception' => TRUE,
    ];
  }

  /**
   * Test that a failure to fetch the queued response count is reported.
   */
  public function testApiShouldHaveQueuedResponsesThrowsOnFailure(): void {
    $context = $this->createContextWithClient([new Response(500)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to fetch the API server status.');

    $context->apiShouldHaveQueuedResponses('0');
  }

  /**
   * Test asserting the number of received requests.
   *
   * @param string $header_value
   *   Value of the header returned by the server.
   * @param string $expected_count
   *   Count to assert against.
   * @param bool $expect_exception
   *   Whether the assertion is expected to fail.
   */
  #[DataProvider('dataProviderApiShouldHaveReceivedRequests')]
  public function testApiShouldHaveReceivedRequests(string $header_value, string $expected_count, bool $expect_exception): void {
    $context = $this->createContextWithClient([new Response(200, ['X-Received-Requests' => $header_value])]);

    if ($expect_exception) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage(sprintf('Expected %s received requests, got %s', $expected_count, $header_value));
    }

    $context->apiShouldHaveReceivedRequests($expected_count);

    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for received request count tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldHaveReceivedRequests(): \Iterator {
    yield 'matching count' => [
      'header_value' => '2',
      'expected_count' => '2',
      'expect_exception' => FALSE,
    ];
    yield 'no requests yet' => [
      'header_value' => '0',
      'expected_count' => '0',
      'expect_exception' => FALSE,
    ];
    yield 'mismatched count' => [
      'header_value' => '4',
      'expected_count' => '1',
      'expect_exception' => TRUE,
    ];
  }

  /**
   * Test that a failure to fetch the received request count is reported.
   */
  public function testApiShouldHaveReceivedRequestsThrowsOnFailure(): void {
    $context = $this->createContextWithClient([new Response(500)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to fetch the API server status.');

    $context->apiShouldHaveReceivedRequests('0');
  }

  /**
   * Test asserting that a request with a method and path was received.
   *
   * @param array<int, array<string, mixed>> $records
   *   Requests the server reports as received.
   * @param string $method
   *   Method to assert.
   * @param string $path
   *   Path to assert.
   * @param string|null $expected_message
   *   The expected exception message, or NULL when the assertion passes.
   */
  #[DataProvider('dataProviderApiShouldHaveReceivedRequestTo')]
  public function testApiShouldHaveReceivedRequestTo(array $records, string $method, string $path, ?string $expected_message): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([$this->createRequestsResponse($records)], $history);

    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    $context->apiShouldHaveReceivedRequestTo($method, $path);

    $request = $this->getHistoryRequest($history, 0);
    $this->assertSame('GET', $request->getMethod());
    $this->assertSame('/admin/requests', (string) $request->getUri());
  }

  /**
   * Data provider for received request tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldHaveReceivedRequestTo(): \Iterator {
    $records = [
      ['method' => 'GET', 'uri' => '/v1/items', 'query' => 'sort=name&page=2&tags[]=a&tags[]=b', 'headers' => [], 'body' => ''],
      ['method' => 'DELETE', 'uri' => '/v1/items/1', 'query' => '', 'headers' => [], 'body' => ''],
    ];

    yield 'method and path match' => [
      'records' => $records,
      'method' => 'DELETE',
      'path' => '/v1/items/1',
      'expected_message' => NULL,
    ];
    yield 'method matches case-insensitively' => [
      'records' => $records,
      'method' => 'delete',
      'path' => '/v1/items/1',
      'expected_message' => NULL,
    ];
    yield 'path without query matches any query' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items',
      'expected_message' => NULL,
    ];
    yield 'query matches in any parameter order' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items?page=2&tags[]=a&tags[]=b&sort=name',
      'expected_message' => NULL,
    ];
    yield 'query matches with different encoding' => [
      'records' => [['method' => 'GET', 'uri' => '/search', 'query' => 'q=two+words', 'headers' => [], 'body' => '']],
      'method' => 'GET',
      'path' => '/search?q=two%20words',
      'expected_message' => NULL,
    ];
    yield 'parameter without a value matches an empty value' => [
      'records' => [['method' => 'GET', 'uri' => '/search', 'query' => 'flag=&q=x', 'headers' => [], 'body' => '']],
      'method' => 'GET',
      'path' => '/search?q=x&flag',
      'expected_message' => NULL,
    ];
    yield 'dots in parameter names are kept' => [
      'records' => [['method' => 'GET', 'uri' => '/search', 'query' => 'filter_name=x', 'headers' => [], 'body' => '']],
      'method' => 'GET',
      'path' => '/search?filter.name=x',
      'expected_message' => 'No GET request to "/search?filter.name=x" was received.',
    ];
    yield 'repeated parameter keeps every value' => [
      'records' => [['method' => 'GET', 'uri' => '/search', 'query' => 'a=1&a=2', 'headers' => [], 'body' => '']],
      'method' => 'GET',
      'path' => '/search?a=2',
      'expected_message' => 'No GET request to "/search?a=2" was received.',
    ];
    yield 'query with different value' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items?page=3&tags[]=a&tags[]=b&sort=name',
      'expected_message' => "No GET request to \"/v1/items?page=3&tags[]=a&tags[]=b&sort=name\" was received. Received requests:\n#1: GET /v1/items?sort=name&page=2&tags[]=a&tags[]=b\n#2: DELETE /v1/items/1",
    ];
    yield 'query with list in different order' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items?page=2&tags[]=b&tags[]=a&sort=name',
      'expected_message' => 'No GET request to "/v1/items?page=2&tags[]=b&tags[]=a&sort=name" was received.',
    ];
    yield 'query with missing parameter' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items?page=2',
      'expected_message' => 'No GET request to "/v1/items?page=2" was received.',
    ];
    yield 'empty query expected' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items?',
      'expected_message' => 'No GET request to "/v1/items?" was received.',
    ];
    yield 'empty query matches request without one' => [
      'records' => $records,
      'method' => 'DELETE',
      'path' => '/v1/items/1?',
      'expected_message' => NULL,
    ];
    yield 'different method' => [
      'records' => $records,
      'method' => 'post',
      'path' => '/v1/items',
      'expected_message' => 'No POST request to "/v1/items" was received.',
    ];
    yield 'different path' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items/1',
      'expected_message' => 'No GET request to "/v1/items/1" was received.',
    ];
    yield 'path is not a prefix match' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1',
      'expected_message' => 'No GET request to "/v1" was received.',
    ];
    yield 'no requests received' => [
      'records' => [],
      'method' => 'GET',
      'path' => '/v1/items',
      'expected_message' => 'No GET request to "/v1/items" was received. The API server received no requests.',
    ];
  }

  /**
   * Test asserting that a request with a method and path was not received.
   *
   * @param array<int, array<string, mixed>> $records
   *   Requests the server reports as received.
   * @param string $method
   *   Method to assert.
   * @param string $path
   *   Path to assert.
   * @param string|null $expected_message
   *   The expected exception message, or NULL when the assertion passes.
   */
  #[DataProvider('dataProviderApiShouldNotHaveReceivedRequestTo')]
  public function testApiShouldNotHaveReceivedRequestTo(array $records, string $method, string $path, ?string $expected_message): void {
    $context = $this->createContextWithClient([$this->createRequestsResponse($records)]);

    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    $context->apiShouldNotHaveReceivedRequestTo($method, $path);

    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for not received request tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldNotHaveReceivedRequestTo(): \Iterator {
    $records = [
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => 'page=1', 'headers' => [], 'body' => ''],
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => '', 'headers' => [], 'body' => ''],
    ];

    yield 'no requests received' => [
      'records' => [],
      'method' => 'POST',
      'path' => '/v1/items',
      'expected_message' => NULL,
    ];
    yield 'different method' => [
      'records' => $records,
      'method' => 'GET',
      'path' => '/v1/items',
      'expected_message' => NULL,
    ];
    yield 'different query' => [
      'records' => $records,
      'method' => 'POST',
      'path' => '/v1/items?page=2',
      'expected_message' => NULL,
    ];
    yield 'one matching request' => [
      'records' => $records,
      'method' => 'POST',
      'path' => '/v1/items?page=1',
      'expected_message' => 'Expected no POST request to "/v1/items?page=1", but received 1.',
    ];
    yield 'several matching requests' => [
      'records' => $records,
      'method' => 'post',
      'path' => '/v1/items',
      'expected_message' => 'Expected no POST request to "/v1/items", but received 2.',
    ];
  }

  /**
   * Test asserting that a request with a JSON body was received.
   *
   * @param array<int, array<string, mixed>> $records
   *   Requests the server reports as received.
   * @param string $json
   *   The expected JSON body.
   * @param string|null $expected_message
   *   The expected exception message, or NULL when the assertion passes.
   */
  #[DataProvider('dataProviderApiShouldHaveReceivedRequestToWithJson')]
  public function testApiShouldHaveReceivedRequestToWithJson(array $records, string $json, ?string $expected_message): void {
    $context = $this->createContextWithClient([$this->createRequestsResponse($records)]);

    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    $context->apiShouldHaveReceivedRequestToWithJson('PATCH', '/v1/programs/1', new PyStringNode([$json], 1));

    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for received JSON body tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldHaveReceivedRequestToWithJson(): \Iterator {
    $records = [
      ['method' => 'PATCH', 'uri' => '/v1/programs/1', 'query' => '', 'headers' => [], 'body' => '{"Name":"Program 0"}'],
      ['method' => 'PATCH', 'uri' => '/v1/programs/1', 'query' => '', 'headers' => [], 'body' => '{"Name":"Program 1","Settings":{"Public":true,"Order":3}}'],
      ['method' => 'POST', 'uri' => '/v1/programs/1', 'query' => '', 'headers' => [], 'body' => '{"Name":"Program 2"}'],
    ];

    yield 'subset of a later request' => [
      'records' => $records,
      'json' => '{"Name": "Program 1", "Settings": {"Public": true}}',
      'expected_message' => NULL,
    ];
    yield 'subset of an earlier request' => [
      'records' => $records,
      'json' => '{"Name": "Program 0"}',
      'expected_message' => NULL,
    ];
    yield 'empty object matches any object body' => [
      'records' => $records,
      'json' => '{}',
      'expected_message' => NULL,
    ];
    yield 'body of a request with another method is ignored' => [
      'records' => $records,
      'json' => '{"Name": "Program 2"}',
      'expected_message' => "No PATCH request to \"/v1/programs/1\" had a body matching the expected JSON. Bodies of the PATCH requests to \"/v1/programs/1\":\n#1: {\"Name\":\"Program 0\"}\n#2: {\"Name\":\"Program 1\",\"Settings\":{\"Public\":true,\"Order\":3}}",
    ];
    yield 'nested value differs' => [
      'records' => $records,
      'json' => '{"Settings": {"Public": false}}',
      'expected_message' => 'No PATCH request to "/v1/programs/1" had a body matching the expected JSON.',
    ];
    yield 'empty body is listed as empty' => [
      'records' => [['method' => 'PATCH', 'uri' => '/v1/programs/1', 'query' => '', 'headers' => [], 'body' => '']],
      'json' => '{}',
      'expected_message' => "Bodies of the PATCH requests to \"/v1/programs/1\":\n#1: (empty)",
    ];
    yield 'body that is not JSON never matches' => [
      'records' => [['method' => 'PATCH', 'uri' => '/v1/programs/1', 'query' => '', 'headers' => [], 'body' => 'Name=Program']],
      'json' => '{}',
      'expected_message' => '#1: Name=Program',
    ];
    yield 'no request with the method and path' => [
      'records' => [],
      'json' => '{}',
      'expected_message' => 'No PATCH request to "/v1/programs/1" was received. The API server received no requests.',
    ];
  }

  /**
   * Test that an invalid expected JSON body is refused before any request.
   */
  public function testApiShouldHaveReceivedRequestToWithJsonThrowsOnInvalidJson(): void {
    $history = new \ArrayObject();
    $context = $this->createContextWithClient([], $history);
    $exception = NULL;

    try {
      $context->apiShouldHaveReceivedRequestToWithJson('POST', '/v1/items', new PyStringNode(['{invalid'], 1));
    }
    catch (\InvalidArgumentException $invalid_argument_exception) {
      $exception = $invalid_argument_exception;
    }

    $this->assertInstanceOf(\InvalidArgumentException::class, $exception);
    $this->assertSame('Expected body must be valid JSON.', $exception->getMessage());
    $this->assertCount(0, $history);
  }

  /**
   * Test matching a decoded JSON value against an expected one.
   *
   * @param string $expected
   *   The expected JSON.
   * @param string $actual
   *   The actual JSON.
   * @param bool $subset
   *   Whether objects may carry unlisted keys.
   * @param bool $expected_result
   *   Whether the values are expected to match.
   */
  #[DataProvider('dataProviderJsonMatches')]
  public function testJsonMatches(string $expected, string $actual, bool $subset, bool $expected_result): void {
    $result = self::callProtectedMethod(ApiServerContext::class, 'jsonMatches', [json_decode($expected), json_decode($actual), $subset]);

    $this->assertSame($expected_result, $result);
  }

  /**
   * Data provider for JSON matching tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderJsonMatches(): \Iterator {
    yield 'identical objects' => ['expected' => '{"a": 1}', 'actual' => '{"a": 1}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'object subset' => ['expected' => '{"a": 1}', 'actual' => '{"a": 1, "b": 2}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'object subset in exact mode' => ['expected' => '{"a": 1}', 'actual' => '{"a": 1, "b": 2}', 'subset' => FALSE, 'expected_result' => FALSE];
    yield 'object key order is ignored' => ['expected' => '{"b": 2, "a": 1}', 'actual' => '{"a": 1, "b": 2}', 'subset' => FALSE, 'expected_result' => TRUE];
    yield 'missing key' => ['expected' => '{"c": 1}', 'actual' => '{"a": 1, "b": 2}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'expected null matches null' => ['expected' => '{"a": null}', 'actual' => '{"a": null}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'expected null does not match missing key' => ['expected' => '{"a": null}', 'actual' => '{}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'nested object subset' => ['expected' => '{"a": {"b": true}}', 'actual' => '{"a": {"b": true, "c": false}, "d": 1}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'nested value differs' => ['expected' => '{"a": {"b": true}}', 'actual' => '{"a": {"b": false}}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'numeric keys' => ['expected' => '{"0": "x"}', 'actual' => '{"0": "x", "1": "y"}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'empty object matches object' => ['expected' => '{}', 'actual' => '{"a": 1}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'empty object does not match empty list' => ['expected' => '{}', 'actual' => '[]', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'empty list does not match empty object' => ['expected' => '[]', 'actual' => '{}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'object does not match scalar' => ['expected' => '{"a": {}}', 'actual' => '{"a": "x"}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'identical lists' => ['expected' => '[1, "a", true]', 'actual' => '[1, "a", true]', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'list is not a subset' => ['expected' => '[1, 2]', 'actual' => '[1, 2, 3]', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'list order matters' => ['expected' => '[1, 2]', 'actual' => '[2, 1]', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'list does not match object' => ['expected' => '{"a": [1]}', 'actual' => '{"a": {"0": 1}}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'objects in lists match exactly' => ['expected' => '[{"a": 1}]', 'actual' => '[{"a": 1, "b": 2}]', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'objects in lists ignore key order' => ['expected' => '[{"b": 2, "a": 1}]', 'actual' => '[{"a": 1, "b": 2}]', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'integer matches equal float' => ['expected' => '{"a": 1}', 'actual' => '{"a": 1.0}', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'large integers differ' => ['expected' => '{"a": 9007199254740992}', 'actual' => '{"a": 9007199254740993}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'float differs' => ['expected' => '{"a": 1.5}', 'actual' => '{"a": 1}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'number does not match numeric string' => ['expected' => '{"a": 1}', 'actual' => '{"a": "1"}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'true does not match 1' => ['expected' => '{"a": true}', 'actual' => '{"a": 1}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'null does not match false' => ['expected' => '{"a": null}', 'actual' => '{"a": false}', 'subset' => TRUE, 'expected_result' => FALSE];
    yield 'scalar root' => ['expected' => '"text"', 'actual' => '"text"', 'subset' => TRUE, 'expected_result' => TRUE];
    yield 'scalar root differs' => ['expected' => '"text"', 'actual' => '"other"', 'subset' => TRUE, 'expected_result' => FALSE];
  }

  /**
   * Test asserting that a request with a header value was received.
   *
   * @param array<int, array<string, mixed>> $records
   *   Requests the server reports as received.
   * @param string $name
   *   Header name to assert.
   * @param string $value
   *   Header value to assert.
   * @param string|null $expected_message
   *   The expected exception message, or NULL when the assertion passes.
   */
  #[DataProvider('dataProviderApiShouldHaveReceivedRequestToWithHeader')]
  public function testApiShouldHaveReceivedRequestToWithHeader(array $records, string $name, string $value, ?string $expected_message): void {
    $context = $this->createContextWithClient([$this->createRequestsResponse($records)]);

    if ($expected_message !== NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    $context->apiShouldHaveReceivedRequestToWithHeader('POST', '/v1/items', $name, $value);

    $this->addToAssertionCount(1);
  }

  /**
   * Data provider for received header tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderApiShouldHaveReceivedRequestToWithHeader(): \Iterator {
    $records = [
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => '', 'headers' => ['Host' => '127.0.0.1'], 'body' => ''],
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => '', 'headers' => ['Authorization' => 'Bearer token', 'content-type' => 'application/json'], 'body' => ''],
      ['method' => 'GET', 'uri' => '/v1/items', 'query' => '', 'headers' => ['X-Other' => 'value'], 'body' => ''],
    ];

    yield 'header on a later request' => [
      'records' => $records,
      'name' => 'Authorization',
      'value' => 'Bearer token',
      'expected_message' => NULL,
    ];
    yield 'name matches case-insensitively' => [
      'records' => $records,
      'name' => 'Content-Type',
      'value' => 'application/json',
      'expected_message' => NULL,
    ];
    yield 'value matches exactly' => [
      'records' => $records,
      'name' => 'Authorization',
      'value' => 'bearer token',
      'expected_message' => "No POST request to \"/v1/items\" had the header \"Authorization\" with value \"bearer token\". Headers of the POST requests to \"/v1/items\":\n#1: {\"Host\":\"127.0.0.1\"}\n#2: {\"Authorization\":\"Bearer token\",\"content-type\":\"application/json\"}",
    ];
    yield 'header of a request with another method is ignored' => [
      'records' => $records,
      'name' => 'X-Other',
      'value' => 'value',
      'expected_message' => 'No POST request to "/v1/items" had the header "X-Other" with value "value".',
    ];
    yield 'no request with the method and path' => [
      'records' => [],
      'name' => 'Authorization',
      'value' => 'Bearer token',
      'expected_message' => 'No POST request to "/v1/items" was received. The API server received no requests.',
    ];
  }

  /**
   * Test that the received requests are normalised.
   */
  public function testFetchRequestsNormalizesRecords(): void {
    $records = [
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => 'page=1', 'headers' => ['X-Number' => 42, 'X-List' => ['a']], 'body' => 'payload'],
      ['method' => 1, 'headers' => 'invalid'],
    ];
    $context = $this->createContextWithClient([$this->createRequestsResponse($records)]);

    $requests = self::callProtectedMethod($context, 'fetchRequests');

    $expected = [
      ['method' => 'POST', 'uri' => '/v1/items', 'query' => 'page=1', 'headers' => ['X-Number' => '42'], 'body' => 'payload'],
      ['method' => '', 'uri' => '', 'query' => '', 'headers' => [], 'body' => ''],
    ];
    $this->assertSame($expected, $requests);
  }

  /**
   * Test that a malformed list of received requests is reported.
   *
   * @param string $body
   *   The body the server returns for the received requests.
   * @param string $expected_message
   *   The expected exception message.
   */
  #[DataProvider('dataProviderFetchRequestsThrowsOnMalformedRequests')]
  public function testFetchRequestsThrowsOnMalformedRequests(string $body, string $expected_message): void {
    $context = $this->createContextWithClient([new Response(200, [], $body)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($expected_message);

    self::callProtectedMethod($context, 'fetchRequests');
  }

  /**
   * Data provider for malformed received request tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderFetchRequestsThrowsOnMalformedRequests(): \Iterator {
    yield 'not JSON' => [
      'body' => 'not json',
      'expected_message' => 'The API server returned malformed requests: Expected a list of requests.',
    ];
    yield 'object instead of list' => [
      'body' => '{"method": "GET"}',
      'expected_message' => 'The API server returned malformed requests: Expected a list of requests.',
    ];
    yield 'empty object instead of list' => [
      'body' => '{}',
      'expected_message' => 'The API server returned malformed requests: Expected a list of requests.',
    ];
    yield 'request is not an object' => [
      'body' => '[{"method": "GET"}, "GET"]',
      'expected_message' => 'The API server returned malformed requests: Request #2 is not an object.',
    ];
    yield 'request is a list' => [
      'body' => '[[]]',
      'expected_message' => 'The API server returned malformed requests: Request #1 is not an object.',
    ];
  }

  /**
   * Test that each received request step reports a failed fetch.
   *
   * @param string $method
   *   Step method name.
   * @param array<int, mixed> $arguments
   *   Step method arguments.
   */
  #[DataProvider('dataProviderReceivedRequestStepsThrowOnFailure')]
  public function testReceivedRequestStepsThrowOnFailure(string $method, array $arguments): void {
    $context = $this->createContextWithClient([new Response(500)]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Failed to fetch the API requests.');

    $context->{$method}(...$arguments);
  }

  /**
   * Data provider for received request fetch failure tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderReceivedRequestStepsThrowOnFailure(): \Iterator {
    yield 'received' => [
      'method' => 'apiShouldHaveReceivedRequestTo',
      'arguments' => ['GET', '/'],
    ];
    yield 'received with JSON' => [
      'method' => 'apiShouldHaveReceivedRequestToWithJson',
      'arguments' => ['GET', '/', new PyStringNode(['{}'], 1)],
    ];
    yield 'received with header' => [
      'method' => 'apiShouldHaveReceivedRequestToWithHeader',
      'arguments' => ['GET', '/', 'Accept', '*/*'],
    ];
    yield 'not received' => [
      'method' => 'apiShouldNotHaveReceivedRequestTo',
      'arguments' => ['GET', '/'],
    ];
  }

  /**
   * Create a response that lists received requests.
   *
   * @param array<int, array<string, mixed>> $records
   *   The received requests.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   The response.
   */
  protected function createRequestsResponse(array $records): Response {
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($records));
  }

  /**
   * Test that each step method is declared with its step attributes.
   *
   * @param string $method
   *   Step method name.
   * @param array<int, array{0: string, 1: array<int|string, mixed>}> $expected_attributes
   *   Expected attribute class names paired with their arguments, in
   *   declaration order.
   */
  #[DataProvider('dataProviderStepAttributes')]
  public function testStepAttributes(string $method, array $expected_attributes): void {
    $this->assertSame($expected_attributes, self::getMethodAttributes(ApiServerContext::class, $method));
  }

  /**
   * Data provider for step attribute tests.
   *
   * @return \Iterator<string, array<string, mixed>>
   *   Test cases.
   */
  public static function dataProviderStepAttributes(): \Iterator {
    yield 'server is running' => [
      'method' => 'apiIsRunning',
      'expected_attributes' => [[Given::class, ['(the )API server is running']]],
    ];
    yield 'server is reset' => [
      'method' => 'apiIsReset',
      'expected_attributes' => [[Given::class, ['(the )API server is reset']]],
    ];
    yield 'no responses' => [
      'method' => 'apiHasNoResponses',
      'expected_attributes' => [[Given::class, ['(the )API has no responses']]],
    ];
    yield 'debug requests' => [
      'method' => 'apiDebugRequests',
      'expected_attributes' => [[When::class, ['I debug API requests']]],
    ];
    yield 'respond with' => [
      'method' => 'apiWillRespondWith',
      'expected_attributes' => [[Given::class, ['(the )API will respond with:']]],
    ];
    yield 'respond with JSON' => [
      'method' => 'apiWillRespondWithJson',
      'expected_attributes' => [
        [Given::class, ['(the )API will respond with JSON:']],
        [Given::class, ['(the )API will respond with JSON and :code code:']],
      ],
    ];
    yield 'respond with file' => [
      'method' => 'apiWillRespondWithFile',
      'expected_attributes' => [
        [Given::class, ['(the )API will respond with file :file_path']],
        [Given::class, ['(the )API will respond with file :file_path and :code code']],
      ],
    ];
    yield 'queued responses' => [
      'method' => 'apiShouldHaveQueuedResponses',
      'expected_attributes' => [
        [Then::class, ['(the )API server should have :count queued response(s)']],
        [Then::class, ['(the )API server should have :count response(s) queued']],
      ],
    ];
    yield 'received requests' => [
      'method' => 'apiShouldHaveReceivedRequests',
      'expected_attributes' => [
        [Then::class, ['(the )API server should have received :count request(s)']],
        [Then::class, ['(the )API server should have :count received request(s)']],
      ],
    ];
    yield 'received request to' => [
      'method' => 'apiShouldHaveReceivedRequestTo',
      'expected_attributes' => [[Then::class, ['(the )API server should have received a :method request to :path']]],
    ];
    yield 'received request to with JSON' => [
      'method' => 'apiShouldHaveReceivedRequestToWithJson',
      'expected_attributes' => [[Then::class, ['(the )API server should have received a :method request to :path with JSON:']]],
    ];
    yield 'received request to with header' => [
      'method' => 'apiShouldHaveReceivedRequestToWithHeader',
      'expected_attributes' => [[Then::class, ['(the )API server should have received a :method request to :path with header :name with value :value']]],
    ];
    yield 'not received request to' => [
      'method' => 'apiShouldNotHaveReceivedRequestTo',
      'expected_attributes' => [[Then::class, ['(the )API server should not have received a :method request to :path']]],
    ];
  }

  /**
   * Test that the context declares no Behat annotations.
   */
  public function testDeclaresNoBehatAnnotations(): void {
    $this->assertSame([], self::getBehatAnnotations(ApiServerContext::class));
  }

}
