<?php

declare(strict_types=1);

namespace Drupal\beantragt_notification\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;

/**
 * Apply the recipient restrictions after other mail alterations.
 */
final class MailRouting {

  /**
   * Applies the recipient fence after all other mail changes.
   */
  #[Hook('mail_alter', order: Order::Last)]
  public function mailAlter(array &$message): void {
    \beantragt_notification_mail_alter($message);
  }

}
