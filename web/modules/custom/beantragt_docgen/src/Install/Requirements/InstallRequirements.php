<?php

declare(strict_types=1);

namespace Drupal\beantragt_docgen\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;

/**
 * Checks beantragt_docgen before its services are available.
 */
final class InstallRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    require_once dirname(__DIR__, 3) . '/beantragt_docgen.install';
    return _beantragt_docgen_requirements('install');
  }

}
