<?php

declare(strict_types=1);

namespace Drupal\beantragt_applicant\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;

/**
 * Checks beantragt_applicant before its services are available.
 */
final class InstallRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    require_once dirname(__DIR__, 3) . '/beantragt_applicant.install';
    return _beantragt_applicant_requirements('install');
  }

}
