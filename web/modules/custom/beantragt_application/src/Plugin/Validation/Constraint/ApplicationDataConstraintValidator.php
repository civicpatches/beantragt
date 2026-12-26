<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Plugin\Validation\Constraint;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationWriteValidator;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Attaches answer issues to field_data for Drupal's field access filtering.
 */
final class ApplicationDataConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly ApplicationWriteValidator $validator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('beantragt_application.write_validator'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof ApplicationInterface) {
      return;
    }
    $error = $this->validator->refusal($value);
    if ($error !== NULL) {
      $this->context->buildViolation('Application data failed validation.')
        ->atPath('field_data')
        ->setCode($error->reason)
        ->setCause(['field' => $error->field, 'entry' => $error->entry])
        ->addViolation();
    }
  }

}
