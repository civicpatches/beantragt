<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

use Drupal\group\Entity\GroupInterface;

/**
 * A single municipality-wide preference for staff event navigation.
 */
final class EventRailMode {

  /**
   * Only the three explicit choices are writable.
   */
  public static function valid(mixed $value): bool {
    return in_array($value, ['off', 'static', 'dynamic'], TRUE);
  }

  /**
   * Expose only the resolved preference, never the underlying tenant config.
   */
  public static function read(GroupInterface $jurisdiction): string {
    if (!$jurisdiction->hasField(JurisdictionConfigService::CONFIG_FIELD)) {
      return 'dynamic';
    }
    $raw = $jurisdiction->getUntranslated()->get(JurisdictionConfigService::CONFIG_FIELD)->value;
    $value = json_decode((string) $raw, TRUE)['staffForms']['eventRailMode'] ?? NULL;
    return self::valid($value) ? $value : 'dynamic';
  }

}
