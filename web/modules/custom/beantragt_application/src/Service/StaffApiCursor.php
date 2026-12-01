<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\Core\Site\Settings;

/**
 * Encrypts a Staff API pagination position scoped to its endpoint and context.
 */
final class StaffApiCursor {

  private const CIPHER = 'aes-256-gcm';
  private const NONCE_LENGTH = 12;
  private const TAG_LENGTH = 16;
  private const PREFIX_LENGTH = self::NONCE_LENGTH + self::TAG_LENGTH;

  /**
   * Encrypts a position and binds it to its query context.
   */
  public static function encode(string $position, string $context, string $purpose): string {
    $nonce = random_bytes(self::NONCE_LENGTH);
    $ciphertext = openssl_encrypt(
      $position,
      self::CIPHER,
      self::key($purpose),
      OPENSSL_RAW_DATA,
      $nonce,
      $tag,
      $context,
      self::TAG_LENGTH,
    );
    if ($ciphertext === FALSE) {
      throw new \RuntimeException('Could not encrypt the staff API cursor.');
    }
    return self::base64Url($nonce . $tag . $ciphertext);
  }

  /**
   * Decrypts a cursor issued for this purpose and query context.
   */
  public static function decode(mixed $cursor, string $context, string $purpose): ?string {
    if (!is_string($cursor) || strlen($cursor) > 128 || !preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor)) {
      return NULL;
    }
    $bytes = base64_decode(strtr($cursor, '-_', '+/'), TRUE);
    if ($bytes === FALSE || strlen($bytes) <= self::PREFIX_LENGTH || self::base64Url($bytes) !== $cursor) {
      return NULL;
    }
    $plaintext = openssl_decrypt(
      substr($bytes, self::PREFIX_LENGTH),
      self::CIPHER,
      self::key($purpose),
      OPENSSL_RAW_DATA,
      substr($bytes, 0, self::NONCE_LENGTH),
      substr($bytes, self::NONCE_LENGTH, self::TAG_LENGTH),
      $context,
    );
    return $plaintext === FALSE ? NULL : $plaintext;
  }

  /**
   * Derives a site-local cursor key independently of other encryption keys.
   */
  private static function key(string $purpose): string {
    return hash_hkdf('sha256', Settings::getHashSalt(), 32, $purpose);
  }

  /**
   * Encodes bytes as unpadded base64url.
   */
  private static function base64Url(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

}
