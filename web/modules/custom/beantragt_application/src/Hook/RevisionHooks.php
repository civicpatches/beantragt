<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\ApplicationAssignmentPolicy;
use Drupal\beantragt_application\Service\StaffRevisionSignIn;
use Drupal\Core\Entity\EntityStorageException;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Captures the final domain state with explicit Drupal 11 hook ordering.
 */
final class RevisionHooks {

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly StaffRevisionSignIn $staffSignIn,
  ) {}

  /**
   * Clears old login metadata during core login and logout.
   *
   * The verified login flow sets its marker after core regenerates the session
   * and invokes this hook. Other login flows leave the method unknown.
   */
  #[Hook('user_login')]
  #[Hook('user_logout')]
  public function clearSignIn(): void {
    $request = $this->requestStack->getCurrentRequest();
    if ($request?->hasSession()) {
      $request->getSession()->remove('beantragt_passwordless.last_login');
      $request->getSession()->remove('beantragt_sso.last_login');
    }
  }

  /**
   * Builds action metadata after the other domain presave hooks.
   */
  #[Hook('entity_presave', order: Order::Last)]
  public function entityPresave(EntityInterface $entity): void {
    if (!$entity instanceof ApplicationInterface) {
      return;
    }
    // Scope normalization and routing can run after the entity-type guard.
    // Enforce the opt-out again against the final state before it is stored.
    if ($entity->hasField('field_assigned_to') && !$entity->get('field_assigned_to')->isEmpty()
      && !ApplicationAssignmentPolicy::personalAssignmentEnabled($entity)
      && !ApplicationAssignmentPolicy::retainsExistingAssignment($entity)) {
      throw new EntityStorageException('Personal assignment is disabled for this tenant.');
    }
    [$sign_in, $sso] = $this->signIn($entity);
    // Reset on every revision so a later write cannot inherit SSO details.
    $entity->set('revision_sso_context', $sso === [] ? NULL : json_encode($sso, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    $entity->setRevisionLogMessage(RevisionLog::build($entity, [
      'field_organisation' => 'responsibility',
      'field_assigned_to' => 'person',
      'field_assigned_team' => 'team',
      'field_workflow_status' => 'status',
    ], $sign_in));
  }

  /**
   * Resolves staff sign-in for the revision being written.
   *
   * @return array{array{authenticationMethod?: string, signInProviderLabel?: string}, array<string, string>}
   *   Staff-visible audit metadata and private SSO details, respectively.
   */
  private function signIn(ApplicationInterface $entity): array {
    if ($entity->isNew()) {
      return [[], []];
    }
    $revision_uid = (int) $entity->getRevisionUserId();
    if ($revision_uid === 0) {
      return RevisionLog::takeStaffSignIn($entity) ?? StaffRevisionSignIn::UNKNOWN;
    }
    return $this->staffSignIn->forAccount($revision_uid);
  }

}
