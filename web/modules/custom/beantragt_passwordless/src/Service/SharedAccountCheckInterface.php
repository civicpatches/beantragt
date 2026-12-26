<?php

declare(strict_types=1);

namespace Drupal\beantragt_passwordless\Service;

use Drupal\Core\Session\AccountInterface;

/**
 * Identifies accounts that several people use at the same time.
 *
 * The open backend ships no implementation, every account is personal there.
 * An optional extension module may provide shared demo accounts; their data
 * cannot be erased by a single visitor.
 */
interface SharedAccountCheckInterface {

  /**
   * Tells whether the account is a shared demo account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   *
   * @return bool
   *   TRUE when the account is shared and must not be erased.
   */
  public function isSharedDemoAccount(AccountInterface $account): bool;

}
