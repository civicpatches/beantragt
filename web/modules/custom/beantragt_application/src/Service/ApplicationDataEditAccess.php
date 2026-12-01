<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Access\ApplicationCaseScope;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\PublicSubmission;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Checks whether staff may correct the submitted data of an application.
 */
final class ApplicationDataEditAccess {

  private const PROTECTED_DATA_EDIT_DENIAL = 'Missing protected application data permission.';

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly ApplicationCaseScope $applicationCaseScope,
    private readonly ?ApplicationDataProtectionService $dataProtection,
    private readonly ?ApplicationDependentMutationLock $applicationMutationLock,
    private readonly ?ApplicationCorrectionTransferLock $correctionTransferLock,
  ) {}

  /**
   * Checks scoped access for administrative application data edits.
   */
  public function access(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    if ($account->hasPermission('administer application entities')
          || $account->hasPermission('bypass beantragt group scope')
      ) {
      return AccessResult::allowed()
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($application);
    }

    if (!$account->hasPermission('edit application data entities')) {
      return AccessResult::forbidden('Missing application data edit permission.')
        ->cachePerPermissions()
        ->cachePerUser()
        ->addCacheableDependency($application);
    }

    if ($this->requiresProtectedReveal($application)
          && !$account->hasPermission('view protected application data')
      ) {
      return AccessResult::forbidden(self::PROTECTED_DATA_EDIT_DENIAL)
        ->cachePerPermissions()
        ->cachePerUser()
        ->setCacheMaxAge(0)
        ->addCacheableDependency($application);
    }

    return $this->applicationCaseScope->access($application, $account)->setCacheMaxAge(0);
  }

  /**
   * Returns the first case-based barrier to correcting submitted data.
   */
  public function blockedReason(ApplicationInterface $application, AccountInterface $account, ?FormSchemaInterface $schema): ?string {
    $failure = $this->accessFailure($application, $account);
    if ($failure !== NULL) {
      return $failure;
    }
    if ($this->transferBlocksCorrection($application)) {
      return 'transfer';
    }
    return $schema === NULL ? 'schema' : NULL;
  }

  /**
   * Checks the permission and access parts of correction eligibility.
   */
  public function accessFailure(ApplicationInterface $application, AccountInterface $account): ?string {
    if (!$account->hasPermission('edit application data entities') || !$application->access('update', $account)) {
      return 'permission';
    }
    $access = $this->access($application, $account);
    if ($access->isAllowed()) {
      return NULL;
    }
    return $access instanceof AccessResultReasonInterface && $access->getReason() === self::PROTECTED_DATA_EDIT_DENIAL
      ? 'protected'
      : 'permission';
  }

  /**
   * Checks if a transfer has made the submitted data immutable.
   */
  public function transferBlocksCorrection(ApplicationInterface $application): bool {
    return $this->applicationMutationLock === NULL || $this->correctionTransferLock?->blocksCorrection((int) $application->id()) !== FALSE;
  }

  /**
   * Loads the form schema pinned to the case.
   */
  public function schema(ApplicationInterface $application): ?FormSchemaInterface {
    return PublicSubmission::protectedSchema($application, $this->manager);
  }

  /**
   * Determines whether viewing the data requires the protected reveal gate.
   */
  public function requiresProtectedReveal(ApplicationInterface $application): bool {
    try {
      return $this->dataProtection?->applicationRequiresProtectedReveal($application) ?? TRUE;
    }
    catch (\Throwable) {
      return TRUE;
    }
  }

}
