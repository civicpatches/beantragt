<?php

declare(strict_types=1);

namespace Drupal\beantragt_delivery\Exception;

/**
 * Safe exception for FIT-Connect transport failures.
 */
final class FitConnectTransportException extends \RuntimeException {

  /**
   * Constructs the exception.
   *
   * @param string $errorCode
   *   The stable transport error code.
   * @param string $message
   *   The safe human-readable error message.
   * @param int $statusCode
   *   The HTTP status code when available.
   * @param \Throwable|null $previous
   *   An optional safe cause.
   * @param array{type?: string, status?: int, fields?: list<string>}|null $apiProblem
   *   The bounded and sanitized provider problem, if available.
   */
  public function __construct(
    public readonly string $errorCode,
    string $message,
    public readonly int $statusCode = 0,
    ?\Throwable $previous = NULL,
    public readonly ?array $apiProblem = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

}
