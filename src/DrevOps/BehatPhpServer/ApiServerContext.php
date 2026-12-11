<?php

declare(strict_types=1);

namespace DrevOps\BehatPhpServer;

use Behat\Gherkin\Node\PyStringNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;

/**
 * Behat context to enable ApiServer support in tests.
 *
 * @see \DrevOps\BehatPhpServer\ApiServer\ApiServer
 *
 * @phpstan-type ReceivedRequest array{method: string, uri: string, query: string, headers: array<string, string>, body: string}
 */
class ApiServerContext extends PhpServerContext {

  /**
   * {@inheritdoc}
   */
  const TAG = 'apiserver';

  /**
   * Default webroot directory.
   */
  const DEFAULT_WEBROOT = __DIR__ . '/../../../apiserver';

  /**
   * Default connect timeout in seconds.
   */
  const DEFAULT_CONNECT_TIMEOUT = 5;

  /**
   * Default request timeout in seconds.
   */
  const DEFAULT_REQUEST_TIMEOUT = 10;

  /**
   * Default read timeout in seconds.
   */
  const DEFAULT_READ_TIMEOUT = 10;

  /**
   * Guzzle HTTP client.
   */
  protected Client $client;

  /**
   * The fixtures directory paths.
   *
   * @var string[]
   */
  protected array $fixturesPaths = [];

  /**
   * Constructs the ApiServerContext.
   *
   * @param string|null $webroot
   *   The webroot to use, or NULL for the bundled API server directory.
   * @param string $host
   *   The host to use.
   * @param int $port
   *   The port to use.
   * @param string $protocol
   *   The protocol to use.
   * @param bool $debug
   *   Whether to enable debug mode.
   * @param int|null $connection_timeout
   *   The connection timeout.
   * @param int|null $retry_delay
   *   The retry delay.
   * @param string[]|string|null $paths
   *   An array of fixture paths or a single path string. File responses need
   *   at least one.
   */
  public function __construct(
    ?string $webroot = NULL,
    string $host = '127.0.0.1',
    int $port = 8888,
    string $protocol = 'http',
    bool $debug = FALSE,
    ?int $connection_timeout = NULL,
    ?int $retry_delay = NULL,
    array|string|null $paths = NULL,
  ) {
    parent::__construct($webroot ?: static::DEFAULT_WEBROOT, $host, $port, $protocol, $debug, $connection_timeout, $retry_delay);

    $this->client = $this->createHttpClient();

    if (is_array($paths)) {
      $this->fixturesPaths = array_map(strval(...), $paths);
    }
    elseif (is_string($paths) && $paths !== '') {
      $this->fixturesPaths[] = $paths;
    }
  }

  /**
   * Start the API server if it is not running, then check its status.
   */
  #[Given('(the )API server is running')]
  public function apiIsRunning(): void {
    if (!$this->isRunning()) {
      $this->printDebug('API server process is not running. Attempting to start.');
      $this->start();
    }

    $response = $this->client->request('GET', '/admin/status');

    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('API server is not up.');
    }
  }

  /**
   * Reset the API server by clearing all responses and requests.
   */
  #[Given('(the )API server is reset')]
  public function apiIsReset(): void {
    $responses = $this->client->request('DELETE', '/admin/responses');

    if ($responses->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to delete the API responses.');
    }

    $requests = $this->client->request('DELETE', '/admin/requests');

    if ($requests->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to delete the API requests.');
    }

    $this->printDebug('API server responses and requests have been reset.');
  }

  /**
   * Clear expected responses queue in the API server.
   *
   * @code
   * Given the API has no responses
   * @endcode
   */
  #[Given('(the )API has no responses')]
  public function apiHasNoResponses(): void {
    $response = $this->client->request('DELETE', '/admin/responses');

    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to delete the API responses.');
    }

    $this->printDebug('API server responses have been cleared.');
  }

  /**
   * Fetch debug information about API requests made.
   *
   * @code
   * When I debug API requests
   * @endcode
   */
  #[When('I debug API requests')]
  public function apiDebugRequests(): void {
    $message = json_encode($this->fetchRequests(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    fwrite(STDOUT, "\nAPI Requests Debug Info:\n" . $message . "\n");
  }

  /**
   * Put expected response data to the API server.
   *
   * @code
   * Given API will respond with:
   * """
   * {
   *   "code": 200,
   *   "reason": "OK",
   *   "headers": {
   *     "Content-Type": "application/json"
   *   },
   *   "body": {
   *     "Id": "test-id-1",
   *     "Slug": "test-slug-1"
   *   }
   * }
   * """
   * @endcode
   */
  #[Given('(the )API will respond with:')]
  public function apiWillRespondWith(PyStringNode $data): void {
    $responses = $this->prepareResponse($data->getRaw());

    $response = $this->client->request('PUT', '/admin/responses', [
      RequestOptions::JSON => $responses,
    ]);

    if ($response->getStatusCode() !== 201) {
      throw new \RuntimeException(sprintf('Failed to set the API response: %s', $response->getReasonPhrase()));
    }

    $this->printDebug('Successfully queued API response.');
  }

  /**
   * Put expected JSON response data to the API server.
   *
   * Shorthand for the API response with JSON body.
   *
   * @throws \InvalidArgumentException
   *   If the body is not valid JSON.
   *
   * @code
   * Given API will respond with JSON:
   * """
   * {
   *   "Id": "test-id-1",
   *   "Slug": "test-slug-1"
   * }
   * """
   * @endcode
   *
   * @code
   * Given API will respond with JSON and 200 code:
   * """
   * {
   *   "Id": "test-id-1",
   *   "Slug": "test-slug-1"
   * }
   * """
   * @endcode
   */
  #[Given('(the )API will respond with JSON:')]
  #[Given('(the )API will respond with JSON and :code code:')]
  public function apiWillRespondWithJson(PyStringNode $json, ?string $code = NULL): void {
    if (!json_validate($json->getRaw())) {
      throw new \InvalidArgumentException('Body must be valid JSON.');
    }

    $data = json_encode([
      'body' => json_decode($json->getRaw()),
      'code' => $code ?? 200,
    ]);

    $this->apiWillRespondWith(new PyStringNode([$data ?: ''], $json->getLine()));
  }

  /**
   * Put expected file response data to the API server.
   *
   * @param string $file_path
   *   The path to the file, relative to the fixtures directory.
   * @param string|null $code
   *   The response code.
   *
   * @throws \RuntimeException
   *   If no fixture paths are configured, or the file cannot be found or read.
   *
   * @code
   * Given API will respond with file "test_data.json"
   * @endcode
   *
   * @code
   * Given API will respond with file "test_content.xml" and 201 code
   * @endcode
   */
  #[Given('(the )API will respond with file :file_path')]
  #[Given('(the )API will respond with file :file_path and :code code')]
  public function apiWillRespondWithFile(string $file_path, ?string $code = NULL): void {
    if ($this->fixturesPaths === []) {
      throw new \RuntimeException(sprintf('File "%s" cannot be found because no fixture paths are configured. Set the "paths" option of the context.', $file_path));
    }

    $absolute_path = '';

    foreach ($this->fixturesPaths as $fixtures_path) {
      $path = $fixtures_path . '/' . $file_path;

      if (is_file($path)) {
        $absolute_path = $path;
        break;
      }
    }

    if ($absolute_path === '') {
      throw new \RuntimeException(sprintf(
        'File "%s" does not exist in any of the configured fixture paths: %s',
        $file_path,
        implode(', ', $this->fixturesPaths)
      ));
    }

    $content = file_get_contents($absolute_path);

    if ($content === FALSE) {
      throw new \RuntimeException(sprintf('Failed to read file "%s".', $absolute_path));
    }

    $extension = pathinfo($file_path, PATHINFO_EXTENSION);
    $content_type = match (strtolower($extension)) {
      'json' => 'application/json',
      'xml' => 'application/xml',
      'html', 'htm' => 'text/html',
      'txt' => 'text/plain',
      default => 'application/octet-stream',
    };

    $data = json_encode([
      'body' => $content,
      'code' => $code ?? 200,
      'headers' => [
        'Content-Type' => $content_type,
      ],
    ]);

    $this->apiWillRespondWith(new PyStringNode([$data ?: ''], 0));
  }

  /**
   * Process the response data.
   *
   * @param string $data
   *   The response data.
   *
   * @return array<int, array<string, mixed>>
   *   The response data.
   */
  protected function prepareResponse(string $data): array {
    $data = json_decode($data, TRUE);

    if ($data === NULL || !is_array($data)) {
      throw new \InvalidArgumentException('Request data is not a valid JSON.');
    }

    $data += [
      'code' => 200,
      'reason' => 'OK',
      'headers' => [],
      'body' => '',
    ];

    if (!is_numeric($data['code'])) {
      throw new \InvalidArgumentException('Status code must be a number.');
    }

    $data['code'] = (int) $data['code'];

    if (!is_string($data['reason']) || $data['reason'] === '') {
      throw new \InvalidArgumentException('Reason must be a non-empty string.');
    }

    if (!is_array($data['headers'])) {
      throw new \InvalidArgumentException('Headers must be an array.');
    }

    foreach ($data['headers'] as $header_name => $header_value) {
      if (!is_string($header_name) || !is_string($header_value)) {
        throw new \InvalidArgumentException(sprintf('Header %s value must be a string.', $header_name));
      }
    }

    if (isset($data['body'])) {
      if (is_array($data['body'])) {
        $data['body'] = json_encode($data['body']) ?: '';
      }

      if (is_string($data['body'])) {
        $data['body'] = base64_encode($data['body']);
      }
    }

    return [$data];
  }

  /**
   * Create an HTTP client configured with the server base URI and timeouts.
   *
   * @param array<string, mixed> $options
   *   Additional client options to merge with defaults.
   *
   * @return \GuzzleHttp\Client
   *   Configured Guzzle client.
   */
  protected function createHttpClient(array $options = []): Client {
    $defaults = [
      'base_uri' => $this->getServerUrl(),
      RequestOptions::HTTP_ERRORS => FALSE,
      RequestOptions::CONNECT_TIMEOUT => static::DEFAULT_CONNECT_TIMEOUT,
      RequestOptions::TIMEOUT => static::DEFAULT_REQUEST_TIMEOUT,
      RequestOptions::READ_TIMEOUT => static::DEFAULT_READ_TIMEOUT,
    ];

    return new Client(array_merge($defaults, $options));
  }

  /**
   * Assert that the API server has a specific number of queued responses.
   *
   * @param string $count
   *   The expected number of queued responses.
   */
  #[Then('(the )API server should have :count queued response(s)')]
  #[Then('(the )API server should have :count response(s) queued')]
  public function apiShouldHaveQueuedResponses(string $count): void {
    $response = $this->client->request('GET', '/admin/status');

    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to fetch the API server status.');
    }

    $queued_responses = $response->getHeaderLine('X-Queued-Responses');

    if ($queued_responses !== $count) {
      throw new \RuntimeException(sprintf('Expected %s queued responses, got %s.', $count, $queued_responses));
    }

    $this->printDebug(sprintf('Verified API server has %s queued responses', $count));
  }

  /**
   * Assert that the API server has received a specific number of requests.
   *
   * @param string $count
   *   The expected number of received requests.
   */
  #[Then('(the )API server should have received :count request(s)')]
  #[Then('(the )API server should have :count received request(s)')]
  public function apiShouldHaveReceivedRequests(string $count): void {
    $response = $this->client->request('GET', '/admin/status');

    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to fetch the API server status.');
    }

    $received_requests = $response->getHeaderLine('X-Received-Requests');

    if ($received_requests !== $count) {
      throw new \RuntimeException(sprintf('Expected %s received requests, got %s.', $count, $received_requests));
    }

    $this->printDebug(sprintf('Verified API server has received %s requests', $count));
  }

  /**
   * Assert that the API server received a request with a method and path.
   *
   * @code
   * Then the API server should have received a "POST" request to "/v1/items"
   * @endcode
   *
   * @code
   * Then the API server should have received a "GET" request to "/v1/items?page=2"
   * @endcode
   *
   * @param string $method
   *   The expected request method, matched case-insensitively.
   * @param string $path
   *   The expected path. A query string in it must match the received one.
   */
  #[Then('(the )API server should have received a :method request to :path')]
  public function apiShouldHaveReceivedRequestTo(string $method, string $path): void {
    $this->findRequests($method, $path);

    $this->printDebug(sprintf('Verified API server has received a %s request to %s', strtoupper($method), $path));
  }

  /**
   * Assert that the API server received a request with a JSON body.
   *
   * The expected JSON is matched as a subset: an object matches when every
   * listed key holds a matching value, and unlisted keys may hold anything.
   * Nested objects match the same way. Lists and scalars must match exactly.
   *
   * @param string $method
   *   The expected request method, matched case-insensitively.
   * @param string $path
   *   The expected path. A query string in it must match the received one.
   * @param \Behat\Gherkin\Node\PyStringNode $json
   *   The expected JSON body.
   *
   * @throws \InvalidArgumentException
   *   If the expected body is not valid JSON.
   *
   * @code
   * Then the API server should have received a "PATCH" request to "/v1/programs/1" with JSON:
   * """
   * {"Name": "Program 1", "Settings": {"Public": true}}
   * """
   * @endcode
   */
  #[Then('(the )API server should have received a :method request to :path with JSON:')]
  public function apiShouldHaveReceivedRequestToWithJson(string $method, string $path, PyStringNode $json): void {
    if (!json_validate($json->getRaw())) {
      throw new \InvalidArgumentException('Expected body must be valid JSON.');
    }

    $expected = json_decode($json->getRaw());
    $requests = $this->findRequests($method, $path);

    foreach ($requests as $request) {
      // Objects are decoded as stdClass, so {} and [] stay distinct.
      if (json_validate($request['body']) && static::jsonMatches($expected, json_decode($request['body']), TRUE)) {
        $this->printDebug(sprintf('Verified API server has received a %s request to %s with the expected JSON', strtoupper($method), $path));

        return;
      }
    }

    $bodies = array_map(static fn(array $request): string => $request['body'] === '' ? '(empty)' : $request['body'], $requests);

    throw new \RuntimeException(sprintf("No %s request to \"%s\" had a body matching the expected JSON. Bodies of the %s requests to \"%s\":\n%s", strtoupper($method), $path, strtoupper($method), $path, static::formatList($bodies)));
  }

  /**
   * Assert that the API server received a request with a header value.
   *
   * @code
   * Then the API server should have received a "POST" request to "/v1/items" with header "Content-Type" with value "application/json"
   * @endcode
   *
   * @param string $method
   *   The expected request method, matched case-insensitively.
   * @param string $path
   *   The expected path. A query string in it must match the received one.
   * @param string $name
   *   The header name, matched case-insensitively.
   * @param string $value
   *   The exact header value.
   */
  #[Then('(the )API server should have received a :method request to :path with header :name with value :value')]
  public function apiShouldHaveReceivedRequestToWithHeader(string $method, string $path, string $name, string $value): void {
    $requests = $this->findRequests($method, $path);

    foreach ($requests as $request) {
      foreach ($request['headers'] as $header_name => $header_value) {
        if (strcasecmp($header_name, $name) === 0 && $header_value === $value) {
          $this->printDebug(sprintf('Verified API server has received a %s request to %s with header %s', strtoupper($method), $path, $name));

          return;
        }
      }
    }

    $headers = array_map(static fn(array $request): string => (string) json_encode($request['headers'], JSON_UNESCAPED_SLASHES), $requests);

    throw new \RuntimeException(sprintf("No %s request to \"%s\" had the header \"%s\" with value \"%s\". Headers of the %s requests to \"%s\":\n%s", strtoupper($method), $path, $name, $value, strtoupper($method), $path, static::formatList($headers)));
  }

  /**
   * Assert that the API server received no request with a method and path.
   *
   * @code
   * Then the API server should not have received a "DELETE" request to "/v1/items/1"
   * @endcode
   *
   * @param string $method
   *   The request method, matched case-insensitively.
   * @param string $path
   *   The path. A query string in it must match the received one.
   */
  #[Then('(the )API server should not have received a :method request to :path')]
  public function apiShouldNotHaveReceivedRequestTo(string $method, string $path): void {
    $matches = $this->filterRequests($this->fetchRequests(), $method, $path);

    if ($matches !== []) {
      throw new \RuntimeException(sprintf('Expected no %s request to "%s", but received %d.', strtoupper($method), $path, count($matches)));
    }

    $this->printDebug(sprintf('Verified API server has not received a %s request to %s', strtoupper($method), $path));
  }

  /**
   * Fetch the requests the API server received.
   *
   * @return array<int, ReceivedRequest>
   *   The received requests, in the order they arrived.
   *
   * @throws \RuntimeException
   *   If the requests cannot be fetched or are malformed.
   */
  protected function fetchRequests(): array {
    $response = $this->client->request('GET', '/admin/requests');

    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('Failed to fetch the API requests.');
    }

    // Objects are decoded as stdClass, so an object is not mistaken for a list.
    $records = json_decode((string) $response->getBody());

    if (!is_array($records)) {
      throw new \RuntimeException('The API server returned malformed requests: Expected a list of requests.');
    }

    $requests = [];

    foreach ($records as $index => $record) {
      if (!$record instanceof \stdClass) {
        throw new \RuntimeException(sprintf('The API server returned malformed requests: Request #%d is not an object.', $index + 1));
      }

      $record = get_object_vars($record);
      $record_headers = $record['headers'] ?? NULL;
      $record_headers = $record_headers instanceof \stdClass ? get_object_vars($record_headers) : $record_headers;
      $headers = [];

      foreach (is_array($record_headers) ? $record_headers : [] as $header_name => $header_value) {
        if (is_scalar($header_value)) {
          $headers[(string) $header_name] = (string) $header_value;
        }
      }

      $requests[] = [
        'method' => is_string($record['method'] ?? NULL) ? $record['method'] : '',
        'uri' => is_string($record['uri'] ?? NULL) ? $record['uri'] : '',
        'query' => is_string($record['query'] ?? NULL) ? $record['query'] : '',
        'headers' => $headers,
        'body' => is_string($record['body'] ?? NULL) ? $record['body'] : '',
      ];
    }

    return $requests;
  }

  /**
   * Find the received requests with a method and path.
   *
   * @param string $method
   *   The request method, matched case-insensitively.
   * @param string $path
   *   The path. A query string in it must match the received one.
   *
   * @return non-empty-array<int, ReceivedRequest>
   *   The matching requests, in the order they arrived.
   *
   * @throws \RuntimeException
   *   If no received request matches.
   */
  protected function findRequests(string $method, string $path): array {
    $requests = $this->fetchRequests();
    $matches = $this->filterRequests($requests, $method, $path);

    if ($matches === []) {
      $received = array_map(static fn(array $request): string => $request['method'] . ' ' . $request['uri'] . ($request['query'] === '' ? '' : '?' . $request['query']), $requests);
      $summary = $received === [] ? 'The API server received no requests.' : "Received requests:\n" . static::formatList($received);

      throw new \RuntimeException(sprintf('No %s request to "%s" was received. %s', strtoupper($method), $path, $summary));
    }

    return $matches;
  }

  /**
   * Filter requests by method and path.
   *
   * @param array<int, ReceivedRequest> $requests
   *   The requests to filter.
   * @param string $method
   *   The request method, matched case-insensitively.
   * @param string $path
   *   The path. When it holds a query string, the received query string must
   *   carry the same parameters, in any order. Without one, any query string
   *   matches.
   *
   * @return array<int, ReceivedRequest>
   *   The matching requests, in the order they arrived.
   */
  protected function filterRequests(array $requests, string $method, string $path): array {
    [$expected_uri, $expected_query] = explode('?', $path, 2) + [1 => NULL];

    $matches = array_filter($requests, static function (array $request) use ($method, $expected_uri, $expected_query): bool {
      if (strcasecmp($request['method'], $method) !== 0 || $request['uri'] !== $expected_uri) {
        return FALSE;
      }

      return $expected_query === NULL || static::parseQuery($request['query']) === static::parseQuery($expected_query);
    });

    return array_values($matches);
  }

  /**
   * Parse a query string into the values of each parameter name.
   *
   * Names are decoded but otherwise kept as sent, so "a.b" and "a_b" stay
   * distinct, unlike with parse_str().
   *
   * @param string $query
   *   The query string, without the leading "?".
   *
   * @return array<string, array<int, string>>
   *   The values of each name in the order they were sent, sorted by name.
   */
  protected static function parseQuery(string $query): array {
    $parameters = [];

    foreach (explode('&', $query) as $pair) {
      if ($pair === '') {
        continue;
      }

      [$name, $value] = explode('=', $pair, 2) + [1 => ''];
      $parameters[urldecode($name)][] = urldecode($value);
    }

    ksort($parameters, SORT_STRING);

    return $parameters;
  }

  /**
   * Check whether a decoded JSON value matches an expected one.
   *
   * @param mixed $expected
   *   The expected value, decoded with objects as \stdClass.
   * @param mixed $actual
   *   The actual value, decoded with objects as \stdClass.
   * @param bool $subset
   *   TRUE to let objects carry keys the expected object does not list.
   *   Values inside lists are always matched exactly.
   *
   * @return bool
   *   TRUE if the actual value matches, FALSE otherwise.
   */
  protected static function jsonMatches(mixed $expected, mixed $actual, bool $subset): bool {
    if ($expected instanceof \stdClass) {
      if (!$actual instanceof \stdClass) {
        return FALSE;
      }

      $expected_fields = get_object_vars($expected);
      $actual_fields = get_object_vars($actual);

      if (!$subset && count($expected_fields) !== count($actual_fields)) {
        return FALSE;
      }

      foreach ($expected_fields as $key => $value) {
        if (!array_key_exists($key, $actual_fields) || !static::jsonMatches($value, $actual_fields[$key], $subset)) {
          return FALSE;
        }
      }

      return TRUE;
    }

    if (is_array($expected)) {
      if (!is_array($actual) || count($expected) !== count($actual)) {
        return FALSE;
      }

      foreach ($expected as $index => $value) {
        if (!static::jsonMatches($value, $actual[$index], FALSE)) {
          return FALSE;
        }
      }

      return TRUE;
    }

    // A float cast merges large distinct integers, so integer pairs compare
    // as they are.
    if (is_int($expected) && is_int($actual)) {
      return $expected === $actual;
    }

    // JSON has a single number type, so 1 and 1.0 are the same value.
    if ((is_int($expected) || is_float($expected)) && (is_int($actual) || is_float($actual))) {
      return (float) $expected === (float) $actual;
    }

    return $expected === $actual;
  }

  /**
   * Format values as a numbered list, one value per line.
   *
   * @param array<int, string> $items
   *   The values to list.
   *
   * @return string
   *   The list.
   */
  protected static function formatList(array $items): string {
    $lines = [];

    foreach (array_values($items) as $index => $item) {
      $lines[] = sprintf('#%d: %s', $index + 1, $item);
    }

    return implode("\n", $lines);
  }

}
