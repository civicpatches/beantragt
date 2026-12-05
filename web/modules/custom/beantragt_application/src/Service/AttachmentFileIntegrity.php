<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationAttachmentInterface;

/**
 * Compares authenticated attachment bytes with their business records.
 */
final class AttachmentFileIntegrity {

  /**
   * Checks the recorded plaintext size and scan digest when available.
   */
  public static function matchesOriginal(ApplicationAttachmentInterface $attachment, string $bytes): bool {
    $size = $attachment->hasField('field_size') ? $attachment->get('field_size')->value : NULL;
    $digest = $attachment->hasField('field_scan_sha256') ? $attachment->get('field_scan_sha256')->value : NULL;
    return ($size === NULL || (int) $size === strlen($bytes))
      && ($digest === NULL || $digest === '' || hash_equals((string) $digest, hash('sha256', $bytes)));
  }

  /**
   * Checks a persisted PDF derivative against the guard report.
   */
  public static function matchesDerivative(ApplicationAttachmentInterface $attachment, string $bytes): bool {
    if (!$attachment->hasField('field_guard_report')) {
      return FALSE;
    }
    $report = json_decode((string) $attachment->get('field_guard_report')->value, TRUE, 64);
    $metadata = is_array($report) ? ($report['derivative'] ?? NULL) : NULL;
    return is_array($metadata)
      && in_array($report['status'] ?? NULL, ['clean', 'redacted'], TRUE)
      && ($metadata['mediaType'] ?? NULL) === 'application/pdf'
      && ($metadata['size'] ?? NULL) === strlen($bytes)
      && is_string($metadata['sha256'] ?? NULL)
      && hash_equals($metadata['sha256'], hash('sha256', $bytes))
      && str_starts_with($bytes, '%PDF-');
  }

}
