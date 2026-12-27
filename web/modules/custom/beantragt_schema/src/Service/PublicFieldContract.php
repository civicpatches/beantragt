<?php

declare(strict_types=1);

namespace Drupal\beantragt_schema\Service;

/**
 * Shared rules of the public form contract for projection and submission.
 *
 * The public form projection and the public submission read the same stored
 * schema. Every rule both sides must agree on lives here, so a field the
 * projection shows is exactly a field the submission treats as public, and
 * every limit the submission enforces is the limit the projection publishes.
 */
final class PublicFieldContract {

  /**
   * Field types exposed by the public form contract.
   */
  public const FIELD_TYPES = [
    'text',
    'textarea',
    'email',
    'tel',
    'number',
    'date',
    'select',
    'radio',
    'checkbox',
    'address',
    'file',
  ];

  /**
   * Hard cap and default of attachments per file field.
   */
  public const MAX_FILES_PER_FIELD = 5;

  /**
   * Hard cap and default of bytes per attachment.
   */
  public const MAX_FILE_BYTES = 10485760;

  /**
   * Longest stored validation pattern, in bytes, that submission applies.
   */
  public const MAX_VALIDATION_PATTERN_LENGTH = 160;

  /**
   * PCRE backtracking limit for one validation pattern match.
   */
  public const VALIDATION_PATTERN_MATCH_LIMIT = 10000;

  /**
   * PCRE recursion limit for one validation pattern match.
   */
  public const VALIDATION_PATTERN_RECURSION_LIMIT = 1000;

  /**
   * Delimiter of the compiled validation regex.
   *
   * Stored patterns carry no delimiters. A control character that a pattern
   * practically never contains lets the pattern reach PCRE byte for byte, so
   * an escaped slash such as `\/` keeps its meaning.
   */
  private const VALIDATION_PATTERN_DELIMITER = "\x01";

  /**
   * Returns TRUE when a stored field is part of the public projection.
   */
  public static function isPublicField(mixed $field): bool {
    return is_array($field)
      && !array_is_list($field)
      && self::nonEmptyString($field['id'] ?? NULL)
      && self::nonEmptyString($field['label'] ?? NULL)
      && is_string($field['type'] ?? NULL)
      && in_array($field['type'], self::FIELD_TYPES, TRUE);
  }

  /**
   * Returns the IDs of all fields the public projection exposes.
   *
   * A section is projected when it has an ID, a title and at least one public
   * field, so the IDs collected here cover every section of the form.
   *
   * @param mixed $sections
   *   Stored schema sections.
   *
   * @return array<string, true>
   *   Public field ID lookup for the whole form.
   */
  public static function publicFieldIds(mixed $sections): array {
    if (!is_array($sections) || !array_is_list($sections)) {
      return [];
    }
    $ids = [];
    foreach ($sections as $section) {
      if (!is_array($section)
        || array_is_list($section)
        || !self::nonEmptyString($section['id'] ?? NULL)
        || !self::nonEmptyString($section['title'] ?? NULL)
        || !is_array($section['fields'] ?? NULL)
        || !array_is_list($section['fields'])) {
        continue;
      }
      foreach ($section['fields'] as $field) {
        if (self::isPublicField($field)) {
          $ids[$field['id']] = TRUE;
        }
      }
    }
    return $ids;
  }

  /**
   * Returns the stored pattern that submission applies, or NULL.
   *
   * Submission checks a trimmed string answer with an unanchored PCRE match
   * in UTF-8 mode; longer patterns are ignored there and so stay unpublished.
   */
  public static function validationPattern(mixed $validation): ?string {
    if (!is_array($validation)) {
      return NULL;
    }
    $pattern = $validation['pattern'] ?? NULL;
    return is_string($pattern) && $pattern !== '' && strlen($pattern) <= self::MAX_VALIDATION_PATTERN_LENGTH
      ? $pattern
      : NULL;
  }

  /**
   * Compiles a stored validation pattern into a bounded UTF-8 PCRE regex.
   *
   * The pattern is PCRE without delimiters. It is wrapped in a delimiter it
   * does not contain, and only unescaped occurrences of that delimiter are
   * escaped, so every escape sequence of the pattern stays as written.
   */
  public static function validationRegex(string $pattern): string {
    $delimiter = self::VALIDATION_PATTERN_DELIMITER;
    $escaped = '';
    $length = strlen($pattern);
    for ($index = 0; $index < $length; $index++) {
      $byte = $pattern[$index];
      if ($byte === '\\') {
        // Keep an escape sequence whole, including an escaped delimiter.
        $escaped .= $byte . ($pattern[$index + 1] ?? '');
        $index++;
        continue;
      }
      $escaped .= $byte === $delimiter ? '\\' . $byte : $byte;
    }
    return sprintf(
      '%s(*LIMIT_MATCH=%d)(*LIMIT_RECURSION=%d)%s%su',
      $delimiter,
      self::VALIDATION_PATTERN_MATCH_LIMIT,
      self::VALIDATION_PATTERN_RECURSION_LIMIT,
      $escaped,
      $delimiter,
    );
  }

  /**
   * Matches a value against a stored validation pattern.
   *
   * @return bool|null
   *   Whether the value matches, or NULL when the pattern does not compile or
   *   the match exhausts the PCRE limits. Callers reject the value then.
   */
  public static function matchValidationPattern(string $pattern, string $value): ?bool {
    set_error_handler(static fn(): bool => TRUE);
    try {
      $result = preg_match(self::validationRegex($pattern), $value);
    }
    finally {
      restore_error_handler();
    }
    return $result === FALSE ? NULL : $result === 1;
  }

  /**
   * Checks the shape and the check digits of an IBAN (ISO 13616, mod 97).
   *
   * Spaces and lower case are fine. The check digits catch a typing error
   * before a payment fails; whether the account exists stays unknown.
   */
  public static function isValidIban(string $value): bool {
    if (preg_match('/^[A-Za-z]{2}[0-9]{2}[A-Za-z0-9 ]{11,30}$/D', $value) !== 1) {
      return FALSE;
    }
    $iban = strtoupper(str_replace(' ', '', $value));
    $remainder = 0;
    foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $character) {
      $remainder = ctype_digit($character)
        ? ($remainder * 10 + (int) $character) % 97
        : ($remainder * 100 + ord($character) - 55) % 97;
    }
    return $remainder === 1;
  }

  /**
   * Resolves the effective number of attachments for one file field.
   *
   * @param array<string, mixed> $field
   *   Stored schema field.
   */
  public static function fileFieldMaxFiles(array $field): int {
    return min(self::declaredMaxFiles($field) ?? self::MAX_FILES_PER_FIELD, self::MAX_FILES_PER_FIELD);
  }

  /**
   * Returns only the schema limit, independent of public upload transport.
   */
  public static function declaredMaxFiles(array $field): ?int {
    $validation = is_array($field['validation'] ?? NULL) ? $field['validation'] : [];
    foreach ([$validation['maxFiles'] ?? NULL, $field['maxFiles'] ?? NULL] as $candidate) {
      $value = self::positiveInteger($candidate);
      if ($value !== NULL) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * Resolves the effective byte size per attachment for one file field.
   *
   * @param array<string, mixed> $field
   *   Stored schema field.
   */
  public static function fileFieldMaxBytes(array $field): int {
    $validation = is_array($field['validation'] ?? NULL) ? $field['validation'] : [];
    $candidates = [
      $validation['maxSizeBytes'] ?? NULL,
      $validation['maxFileSizeBytes'] ?? NULL,
      $field['maxSizeBytes'] ?? NULL,
      $field['maxFileSizeBytes'] ?? NULL,
    ];
    foreach ($candidates as $candidate) {
      $value = self::positiveInteger($candidate);
      if ($value !== NULL) {
        return min($value, self::MAX_FILE_BYTES);
      }
    }
    return self::MAX_FILE_BYTES;
  }

  /**
   * Normalizes a positive integer-like schema value.
   */
  private static function positiveInteger(mixed $value): ?int {
    if (is_int($value) && $value > 0) {
      return $value;
    }
    if (is_string($value) && preg_match('/^[1-9][0-9]{0,11}$/', $value) === 1) {
      return (int) $value;
    }
    return NULL;
  }

  /**
   * Returns TRUE for a non-empty string.
   */
  private static function nonEmptyString(mixed $value): bool {
    return is_string($value) && $value !== '';
  }

}
