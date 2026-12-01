<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Exception;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Identifies a refused form field while preserving the legacy message.
 */
final class ApplicationDataValidationException extends UnprocessableEntityHttpException {

  public function __construct(
    string $message,
    public readonly string $field,
    public readonly ?string $section,
    public readonly ?int $entry,
    public readonly string $reason,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, $previous);
  }

}
