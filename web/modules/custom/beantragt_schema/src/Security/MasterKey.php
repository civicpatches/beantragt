<?php

declare(strict_types=1);

namespace Drupal\beantragt_schema\Security;

/**
 * Reads the shared application data master key.
 */
final class MasterKey {

  private const KEY_ENV = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';

  /**
   * Returns validated binary key material.
   */
  public static function material(): string {
    $raw = getenv(self::KEY_ENV);
    $raw = is_string($raw) ? trim($raw) : '';
    if ($raw === '') {
      throw new \RuntimeException(self::KEY_ENV . ' is not configured.');
    }

    if (str_starts_with($raw, 'base64:')) {
      $decoded = base64_decode(substr($raw, 7), TRUE);
      if ($decoded === FALSE) {
        throw new \RuntimeException(self::KEY_ENV . ' is not valid base64 key material.');
      }
      $raw = $decoded;
    }
    elseif (strlen($raw) >= 64 && strlen($raw) % 2 === 0 && ctype_xdigit($raw)) {
      $decoded = hex2bin($raw);
      if ($decoded === FALSE) {
        throw new \RuntimeException(self::KEY_ENV . ' is not valid hex key material.');
      }
      $raw = $decoded;
    }

    if (strlen($raw) < 32) {
      throw new \RuntimeException(self::KEY_ENV . ' must provide at least 32 bytes of key material.');
    }
    return $raw;
  }

}
