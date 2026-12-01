<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

/**
 * Shares the replay window and JSON fingerprint between application APIs.
 */
final class ApplicationIdempotency {

  public const TTL = 900;

  /**
   * Hashes a decoded JSON body after recursively sorting object keys.
   *
   * @param array<string, mixed> $body
   *   Decoded request body.
   *
   * @throws \JsonException
   *   When canonical JSON encoding fails.
   */
  public static function hashBody(array $body): string {
    return hash(
      'sha256',
      json_encode(
        self::canonicalJsonValue($body),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
      ),
    );
  }

  /**
   * Recursively normalizes decoded JSON arrays for stable hashing.
   */
  private static function canonicalJsonValue(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }

    $normalized = [];
    foreach ($value as $key => $item) {
      $normalized[$key] = self::canonicalJsonValue($item);
    }
    if (!array_is_list($normalized)) {
      ksort($normalized, SORT_STRING);
    }
    return $normalized;
  }

}
