<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks application answers against the submitted form.
 */
#[Constraint(
  id: 'ApplicationData',
  label: new TranslatableMarkup('Valid application answers', [], ['context' => 'Validation']),
  type: 'entity',
)]
final class ApplicationDataConstraint extends SymfonyConstraint {
}
