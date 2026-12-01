<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Exception;

/**
 * Stops route access checking at the first contractual staff API error.
 */
final class StaffApiAccessException extends StaffApiException {

}
