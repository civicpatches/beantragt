<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

/**
 * Encodes unread scan positions without disclosing candidate IDs or dates.
 */
final class UnreadMessageCursor {

  private const PURPOSE = 'beantragt_unread_message_cursor_v1';

  /**
   * Authenticates a scan position and its account and query context.
   *
   * @param array{int, int, int}|array{string, string} $position
   *   Timestamp sort values and ID, or deadline sort value and UUID.
   * @param string $context
   *   Serialized account and query context.
   */
  public static function encode(array $position, string $context): string {
    return StaffApiCursor::encode(json_encode($position, JSON_THROW_ON_ERROR), $context, self::PURPOSE);
  }

  /**
   * Decodes a cursor issued for this account and query context.
   *
   * @return array{int, int, int}|array{string, string}|null
   *   The scan position or NULL for an invalid cursor.
   */
  public static function decode(mixed $cursor, string $context, bool $deadline_order = FALSE): ?array {
    $plaintext = StaffApiCursor::decode($cursor, $context, self::PURPOSE);
    if ($plaintext === NULL) {
      return NULL;
    }
    $position = json_decode($plaintext, TRUE);
    if (!is_array($position) || !array_is_list($position)) {
      return NULL;
    }
    if ($deadline_order) {
      return count($position) === 2 && is_string($position[0]) && is_string($position[1]) ? $position : NULL;
    }
    if (count($position) !== 3 || !is_int($position[0]) || !is_int($position[1]) || !is_int($position[2]) || $position[2] < 1) {
      return NULL;
    }
    return $position;
  }

}
