<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;

/**
 * Normalize the workspace before context validation.
 */
final class FormSchemaScope {

  /**
   * Normalizes the workspace before context validation.
   */
  #[Hook('form_schema_presave', order: Order::First)]
  public function formSchemaPresave(EntityInterface $entity): void {
    \beantragt_group_form_schema_presave($entity);
  }

}
