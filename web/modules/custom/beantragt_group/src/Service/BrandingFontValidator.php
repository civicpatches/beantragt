<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

/**
 * Validates font uploads and their stored theme assignments.
 */
final class BrandingFontValidator {

  public const MAX_BYTES = 512 * 1024;
  public const ROLES = ['heading', 'body'];
  public const HASH_PATTERN = '[a-f0-9]{64}';

  /**
   * Validates a file's extension, size and WOFF2 signature.
   */
  public static function fileError(string $filename, string $bytes): ?string {
    if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'woff2') {
      return 'invalidType';
    }
    if (strlen($bytes) > self::MAX_BYTES) {
      return 'tooLarge';
    }
    return str_starts_with($bytes, 'wOF2') ? NULL : 'invalidHeader';
  }

  /**
   * Validates the attributes of one uploaded font face.
   */
  public static function faceError(mixed $family, mixed $weight, mixed $style): ?string {
    if (!is_string($family) || preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9 ]{0,62}[A-Za-z0-9])?\z/', $family) !== 1) {
      return 'invalidFamily';
    }
    if (!is_int($weight) || $weight < 100 || $weight > 900 || $weight % 100 !== 0) {
      return 'invalidWeight';
    }
    return in_array($style, ['normal', 'italic'], TRUE) ? NULL : 'invalidStyle';
  }

  /**
   * Parses a weight from a multipart field or a CLI argument.
   */
  public static function parseWeight(mixed $value): ?int {
    return is_string($value) && preg_match('/\A[1-9]00\z/', $value) === 1 ? (int) $value : NULL;
  }

  /**
   * Validates the complete heading/body font assignment map.
   */
  public static function assignmentError(mixed $fonts): ?string {
    return self::assignmentViolation($fonts, stored: TRUE)['reason'] ?? NULL;
  }

  /**
   * Finds the first assignment error and its field path.
   *
   * PATCH may echo display metadata, which the controller replaces. Stored
   * faces must have valid metadata or predate the introduction of both keys.
   *
   * @return array{reason: string, field: string}|null
   *   The reason and field, or NULL for a valid assignment.
   */
  public static function assignmentViolation(mixed $fonts, bool $stored = FALSE): ?array {
    if (!is_array($fonts) || array_diff(array_keys($fonts), self::ROLES) !== []) {
      return ['reason' => 'invalidRole', 'field' => 'fonts'];
    }
    foreach ($fonts as $role => $entry) {
      $path = "fonts.$role";
      if (!is_array($entry) || count($entry) !== 2 || !is_array($entry['faces'] ?? NULL) || !array_is_list($entry['faces'])) {
        return ['reason' => 'invalidAssignment', 'field' => $path];
      }
      if ($entry['faces'] === [] || count($entry['faces']) > 4) {
        return ['reason' => 'faceCount', 'field' => "$path.faces"];
      }
      $seen = [];
      foreach ($entry['faces'] as $index => $face) {
        $facePath = "$path.faces.$index";
        if (!is_array($face) || !self::isHash($face['hash'] ?? NULL)
          || !array_key_exists('weight', $face) || !array_key_exists('style', $face)
          || array_diff_key($face, array_flip(['hash', 'weight', 'style', 'originalName', 'size'])) !== []) {
          return ['reason' => 'invalidAssignment', 'field' => $facePath];
        }
        if ($stored && count($face) > 3 && !self::hasValidMetadata($face)) {
          return ['reason' => 'invalidAssignment', 'field' => $facePath];
        }
        $error = self::faceError($entry['family'] ?? NULL, $face['weight'] ?? NULL, $face['style'] ?? NULL);
        if ($error !== NULL) {
          return ['reason' => $error, 'field' => $error === 'invalidFamily' ? "$path.family" : $facePath];
        }
        $slot = $face['weight'] . ':' . $face['style'];
        if (isset($seen[$slot])) {
          return ['reason' => 'duplicateFace', 'field' => $facePath];
        }
        $seen[$slot] = TRUE;
      }
    }
    return NULL;
  }

  /**
   * Sanitizes a filename for display while preserving its extension.
   */
  public static function originalName(string $filename): string {
    $name = basename(str_replace('\\', '/', $filename));
    $name = trim(preg_replace('/[\p{C}<>]/u', '', mb_scrub($name, 'UTF-8')) ?? '');
    $extension = '.woff2';
    $stem = mb_substr($name, 0, -strlen($extension), 'UTF-8');
    $stem = rtrim(mb_substr($stem, 0, 255 - strlen($extension), 'UTF-8'));
    return ($stem !== '' ? $stem : 'font') . substr($name, -strlen($extension));
  }

  /**
   * Checks the persisted display metadata pair.
   */
  private static function hasValidMetadata(array $face): bool {
    $name = $face['originalName'] ?? NULL;
    $size = $face['size'] ?? NULL;
    return is_string($name) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'woff2'
      && $name === self::originalName($name)
      && is_int($size) && $size >= 4 && $size <= self::MAX_BYTES;
  }

  /**
   * Checks for a complete lowercase SHA-256 digest.
   */
  public static function isHash(mixed $hash): bool {
    return is_string($hash) && preg_match('/\A' . self::HASH_PATTERN . '\z/', $hash) === 1;
  }

  /**
   * Builds a stable error key for the admin UI.
   */
  public static function errorKey(string $reason): string {
    return 'errors.admin.branding.fonts.' . $reason;
  }

}
