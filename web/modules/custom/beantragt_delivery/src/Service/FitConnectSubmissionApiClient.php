<?php

declare(strict_types=1);

namespace Drupal\beantragt_delivery\Service;

use Drupal\beantragt_delivery\Exception\FitConnectTransportException;
use Drupal\beantragt_delivery\Value\FitConnectSettings;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends authenticated requests exclusively to the FIT-Connect TEST API.
 */
final class FitConnectSubmissionApiClient {

  private const PROBLEM_BODY_LIMIT = 16 * 1024;
  private const PROBLEM_FIELDS = [
    'destinationId',
    'announcedAttachments',
    'publicService',
    'publicService.name',
    'publicService.identifier',
    'encryptedMetadata',
    'encryptedData',
    'attachmentId',
    'contentStructure',
    'data',
    'metadata',
  ];
  private const SECRET_PATTERN = '~\bBearer\s+[A-Za-z0-9._\~+/=-]+|eyJ[A-Za-z0-9_-]*(?:\.[A-Za-z0-9_-]*)+[=]*|[A-Za-z0-9+/_-]{41,}={0,2}~i';

  /**
   * Constructs the API client.
   */
  public function __construct(private readonly ClientInterface $httpClient) {}

  /**
   * Sends one request without redirects or unsafe exception details.
   *
   * @param \Drupal\beantragt_delivery\Value\FitConnectSettings $settings
   *   The TEST transport configuration.
   * @param string $token
   *   The in-memory bearer token.
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   An allowed API resource path.
   * @param int $expected_status
   *   The exact required response status.
   * @param array<string, mixed> $options
   *   JSON or raw body and optional content type headers.
   *
   * @return array<string, mixed>
   *   The decoded response, or an empty array for an empty response.
   */
  public function request(FitConnectSettings $settings, string $token, string $method, string $path, int $expected_status, array $options = []): array {
    $settings->assertTestTransportAllowed();
    $segment = '[A-Za-z0-9_-]+';
    $pattern = '#^/v2/(?:destinations/' . $segment . '(?:/keys/' . $segment . ')?|submissions(?:/' . $segment . '(?:/attachments/' . $segment . ')?)?|cases/' . $segment . '/events)$#D';
    if (!in_array($method, ['GET', 'POST', 'PUT'], TRUE) || !preg_match($pattern, $path)) {
      throw new FitConnectTransportException('fit_connect.api_path_not_allowed', 'FIT-Connect API path or method is not allowed.');
    }
    if (array_diff(array_keys($options), ['json', 'body', 'headers']) !== []) {
      throw new FitConnectTransportException('fit_connect.api_options_not_allowed', 'FIT-Connect API request options are not allowed.');
    }
    $headers = [
      'Accept' => 'application/json',
      'Authorization' => 'Bearer ' . $token,
    ];
    if (isset($options['headers']['Content-Type'])) {
      $headers['Content-Type'] = $options['headers']['Content-Type'];
    }
    $options['headers'] = $headers;
    $options['allow_redirects'] = FALSE;
    $options['http_errors'] = FALSE;
    $options['verify'] = TRUE;
    $options['auth'] = NULL;
    $options['connect_timeout'] = 5;
    $options['timeout'] = 60;

    try {
      $response = $this->httpClient->request($method, $settings->submissionApiBase . $path, $options);
      $status = $response->getStatusCode();
      $body = $status === $expected_status ? (string) $response->getBody() : '';
    }
    catch (\Throwable) {
      // Guzzle exceptions may contain bearer credentials and submitted bodies.
      throw new FitConnectTransportException('fit_connect.api_request_failed', 'FIT-Connect API request failed.');
    }
    if ($status !== $expected_status) {
      throw new FitConnectTransportException('fit_connect.api_rejected', 'FIT-Connect API returned an unexpected status.', $status, apiProblem: $this->apiProblem($response, $token));
    }
    if ($status === 204 || $body === '') {
      return [];
    }
    $payload = json_decode($body, TRUE);
    if (!is_array($payload)) {
      throw new FitConnectTransportException('fit_connect.api_invalid_response', 'FIT-Connect API returned an invalid response.', $status);
    }
    return $payload;
  }

  /**
   * Extracts diagnostic metadata without retaining the provider response.
   *
   * @return array{type?: string, status?: int, fields?: list<string>}|null
   *   The sanitized problem, or NULL if no diagnostic fields are available.
   */
  private function apiProblem(ResponseInterface $response, string $token): ?array {
    try {
      $content_type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
      if (!in_array($content_type, ['application/problem+json', 'application/json'], TRUE)) {
        return NULL;
      }
      $stream = $response->getBody();
      $size = $stream->getSize();
      if ($size !== NULL && $size > self::PROBLEM_BODY_LIMIT) {
        return NULL;
      }
      if ($stream->isSeekable()) {
        $stream->rewind();
      }
      $body = '';
      while (!$stream->eof()) {
        // Read at most one byte past the limit to detect unknown sizes.
        $chunk = $stream->read(self::PROBLEM_BODY_LIMIT + 1 - strlen($body));
        $body .= $chunk;
        if ($chunk === '' || strlen($body) > self::PROBLEM_BODY_LIMIT) {
          return NULL;
        }
      }
    }
    catch (\Throwable) {
      // An unreadable problem must not mask the original HTTP rejection.
      return NULL;
    }

    $payload = json_decode($body, TRUE);
    if (!is_array($payload)) {
      return NULL;
    }
    $problem = [];
    $type = $payload['type'] ?? NULL;
    if (is_string($type) && strlen($type) <= 200
      && preg_match('~^[a-z][a-z0-9+.-]*://(?:[a-z0-9._\~:/\[\]@!$&\x27()*+,;=-]|%[a-f0-9]{2})+$~iD', $type)
      && filter_var($type, FILTER_VALIDATE_URL, FILTER_FLAG_PATH_REQUIRED) !== FALSE) {
      $uri = parse_url($type);
      if (isset($uri['host']) && !isset($uri['user']) && $this->isSafeProblemIdentifier(rawurldecode($type), $token)) {
        $problem['type'] = $type;
      }
    }
    if (is_int($payload['status'] ?? NULL)) {
      $problem['status'] = $payload['status'];
    }
    $fields = $this->problemFields($payload);
    if ($fields !== []) {
      $problem['fields'] = $fields;
    }
    return $problem ?: NULL;
  }

  /**
   * Projects validation entries to known request fields.
   *
   * @param array<mixed> $payload
   *   The decoded provider response.
   *
   * @return list<string>
   *   Distinct allowlisted field names.
   */
  private function problemFields(array $payload): array {
    $fields = [];
    foreach (['violations', 'invalid-params', 'errors'] as $key) {
      $entries = $payload[$key] ?? NULL;
      if (!is_array($entries)) {
        continue;
      }
      foreach ($entries as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        foreach (['field', 'name', 'pointer', 'path'] as $attribute) {
          $field = $entry[$attribute] ?? NULL;
          if (!is_string($field)) {
            continue;
          }
          if (str_starts_with($field, '/') || str_starts_with($field, '#/')) {
            $pointer = str_starts_with($field, '#/') ? substr($field, 2) : substr($field, 1);
            $field = str_replace('/', '.', $pointer);
          }
          $field = preg_replace('/(?:\[\d+\]|\.\d+)(?=\.|$)/D', '', $field);
          if (in_array($field, self::PROBLEM_FIELDS, TRUE)) {
            $fields[$field] = $field;
            break;
          }
        }
      }
    }
    return array_values($fields);
  }

  /**
   * Drops identifiers that could contain a credential.
   */
  private function isSafeProblemIdentifier(string $identifier, string $token): bool {
    return ($token === '' || !str_contains($identifier, $token))
      && preg_match(self::SECRET_PATTERN, $identifier) === 0;
  }

  /**
   * Projects event names without storing tokens or trusting their signatures.
   *
   * @return array{eventTypes: list<string>, signaturesVerified: bool}
   *   Informational sender events, never evidence of recipient acceptance.
   */
  public function events(FitConnectSettings $settings, string $token, string $case_id): array {
    $response = $this->request($settings, $token, 'GET', '/v2/cases/' . rawurlencode($case_id) . '/events', 200);
    $types = [];
    $event_log = $response['eventLog'] ?? [];
    if (!is_array($event_log)) {
      throw new FitConnectTransportException('fit_connect.events_invalid_response', 'FIT-Connect event log is invalid.');
    }
    foreach ($event_log as $signed_event) {
      if (!is_string($signed_event)) {
        continue;
      }
      $parts = explode('.', $signed_event);
      if (count($parts) !== 3) {
        continue;
      }
      $decoded = base64_decode(strtr($parts[1], '-_', '+/'), TRUE);
      $payload = $decoded === FALSE ? NULL : json_decode($decoded, TRUE);
      if (!is_array($payload) || !is_array($payload['events'] ?? NULL)) {
        continue;
      }
      foreach (array_keys($payload['events']) as $uri) {
        $name = basename((string) $uri);
        if (in_array($name, ['create-submission', 'submit-submission'], TRUE)) {
          $types[] = $name;
        }
      }
    }
    return [
      'eventTypes' => array_values(array_unique($types)),
      'signaturesVerified' => FALSE,
    ];
  }

}
