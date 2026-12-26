<?php

declare(strict_types=1);

namespace Drupal\beantragt_compute\Hook;

use Drupal\Core\Extension\ProceduralCall;
use Drupal\Core\Hook\Attribute\ReorderHook;
use Drupal\Core\Hook\Order\OrderBefore;

/**
 * Compute on plaintext even when install-time module weights are absent.
 */
#[ReorderHook(
  'application_presave',
  ProceduralCall::class,
  'beantragt_compute_application_presave',
  new OrderBefore(['beantragt_application', 'beantragt_workflow']),
)]
final class ComputeHookOrder {
}
