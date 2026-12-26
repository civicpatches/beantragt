<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\Core\Session\AccountInterface;

/**
 * Provides state-based counts of open agent findings for authorized cases.
 *
 * The open backend ships no implementation. An optional extension module may
 * register a service implementing this interface to surface open findings
 * alongside the built-in case event indicators.
 */
interface AgentEventSourceInterface {

  /**
   * Returns open finding counts for already-authorized applications.
   *
   * Implementations must count only findings matching each application's
   * current revision and visible to the given account (excluding shadow-mode
   * records and enforcing protected-data access where required).
   *
   * @param array<int, \Drupal\beantragt_application\Entity\ApplicationInterface> $applications
   *   Authorized applications keyed by numeric entity ID.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Authenticated staff account.
   *
   * @return array<int, int>
   *   Positive open finding counts keyed by numeric application ID.
   */
  public function openCountsForApplications(array $applications, AccountInterface $account): array;

}
