<?php

declare(strict_types=1);

namespace Drupal\beantragt_applicant\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;

/**
 * Check protected applicant fields after Field Encrypt has run.
 */
final class ApplicantEncryptionCheck {

  /**
   * Checks the stored representation after Field Encrypt runs.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function entityPresave(EntityInterface $entity): void {
    \beantragt_applicant_entity_presave($entity);
  }

}
