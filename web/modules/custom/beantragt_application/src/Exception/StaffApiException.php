<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Exception;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Carries a public error code and optional details for staff v1 responses.
 */
class StaffApiException extends HttpException {

  public function __construct(
    int $status,
    public readonly string $errorCode,
    string $message,
    public readonly ?array $details = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($status, $message, $previous);
  }

}
