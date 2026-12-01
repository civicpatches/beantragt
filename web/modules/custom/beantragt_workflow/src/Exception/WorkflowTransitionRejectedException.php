<?php

declare(strict_types=1);

namespace Drupal\beantragt_workflow\Exception;

/**
 * Refuses an application save when its pending transition fails validation.
 */
final class WorkflowTransitionRejectedException extends \InvalidArgumentException {

  /**
   * Constructs a rejection with the transition and any invalid attributes.
   *
   * @param string $message
   *   The validation message.
   * @param array{from: string, to: string, attributes?: string[]} $details
   *   Source and target machine names and any invalid attribute codes.
   */
  public function __construct(string $message, public readonly array $details) {
    parent::__construct($message);
  }

}
