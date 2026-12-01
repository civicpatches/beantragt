<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Access\ApplicationCaseScope;
use Drupal\beantragt_application\Access\ApplicationMembershipBatch;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\beantragt_roles_api\BeantragtRoles;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupMembershipInterface;
use Drupal\group\Entity\Storage\GroupRoleStorageInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves staff workspaces and the cases visible in them.
 */
final class StaffApplicationAccess {

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
    private readonly TenantScopedEntityQuery $tenantScopedEntityQuery,
  ) {}

  /**
   * Binds a UUID visible in the selected workspace and checks case access.
   *
   * @return array{scope: array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}, application: \Drupal\beantragt_application\Entity\ApplicationInterface}|\Symfony\Component\HttpFoundation\JsonResponse
   *   The authorized workspace and case, or the first access error.
   */
  public function bindApplication(Request $request, string $uuid, string $operation = 'view'): array|JsonResponse {
    $scope = $this->resolveWorkspace($request);
    if ($scope instanceof JsonResponse) {
      return $scope;
    }

    $ids = $this->scopedApplicationIds($uuid, $scope['jurisdiction'], $scope['organisation'] ?? NULL);
    $application = $ids === [] ? NULL : $this->manager->getStorage('application')->load(reset($ids));
    if (!$application instanceof ApplicationInterface || !$application->access('view', $this->account)) {
      return StaffApiResponse::error('application.not_found', 'Application not found.', Response::HTTP_NOT_FOUND);
    }
    if ($operation !== 'view' && !$application->access($operation, $this->account)) {
      return StaffApiResponse::error('application.forbidden', 'The authenticated staff account cannot access this application.', Response::HTTP_FORBIDDEN);
    }
    return ['scope' => $scope, 'application' => $application];
  }

  /**
   * Resolves the workspace again and checks visibility on the fresh case.
   */
  public function requireCurrentApplicationVisible(Request $request, ?ApplicationInterface $application, bool $locking_read = FALSE): ApplicationInterface {
    $this->refreshAccessCaches($application);
    return $this->requireBoundApplicationVisible($this->requireWorkspace($request), $application, $locking_read);
  }

  /**
   * Rechecks case visibility using the workspace authorized at request entry.
   *
   * @param array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface} $scope
   *   The workspace already resolved and authorized for this request.
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface|null $application
   *   The current case from the version guard, if it still exists.
   * @param bool $locking_read
   *   Whether the version guard already holds the case row lock.
   */
  public function requireBoundApplicationVisible(array $scope, ?ApplicationInterface $application, bool $locking_read): ApplicationInterface {
    $this->manager->getAccessControlHandler('application')->resetCache();
    if ($application === NULL
      || $this->scopedApplicationIds((string) $application->uuid(), $scope['jurisdiction'], $scope['organisation'] ?? NULL, $locking_read ? (int) $application->id() : NULL) === []
      || !$application->access('view', $this->account)) {
      throw new StaffApiException(Response::HTTP_NOT_FOUND, 'application.not_found', 'Application not found.');
    }
    return $application;
  }

  /**
   * Clears access inputs cached before the request waited for the case.
   */
  public function refreshAccessCaches(?ApplicationInterface $application): void {
    $uid = (int) $this->account->id();
    if ($this->account instanceof AccountProxyInterface && $uid > 0) {
      $users = $this->manager->getStorage('user');
      // loadUnchanged() can still reuse the persistent entity cache.
      $users->resetCache([$uid]);
      $account = $users->load($uid);
      if (!$account instanceof UserInterface || !$account->isActive()) {
        $this->account->setAccount(new AnonymousUserSession());
      }
      else {
        $this->manager->getStorage('user_role')->resetCache($account->getRoles());
        $this->account->setAccount($account);
      }
    }
    ApplicationMembershipBatch::invalidate($uid);
    Cache::invalidateTags(["group_relationship_list:plugin:group_membership:entity:$uid"]);

    $memberships = $this->manager->getStorage('group_relationship');
    $ids = $memberships->getQuery()->accessCheck(FALSE)
      ->condition('plugin_id', 'group_membership')
      ->condition('entity_id', $uid)
      ->execute();
    if ($ids !== []) {
      $memberships->resetCache(array_values($ids));
    }

    $roles = $this->manager->getStorage('group_role');
    assert($roles instanceof GroupRoleStorageInterface);
    $roles->resetUserGroupRoleCache($this->account);
    $this->manager->getAccessControlHandler('application')->resetCache();

    $group_ids = [];
    foreach (['field_organisation', 'field_group', 'field_jurisdiction'] as $field) {
      if ($application !== NULL && $application->hasField($field) && !$application->get($field)->isEmpty()) {
        $group_ids[] = (int) $application->get($field)->target_id;
      }
    }
    if ($group_ids !== []) {
      $this->manager->getStorage('group')->resetCache($group_ids);
    }
  }

  /**
   * Finds a case by UUID, constrained to visibility in the selected workspace.
   *
   * @return array<int|string, int|string>
   *   Matching application IDs.
   */
  private function scopedApplicationIds(string $uuid, GroupInterface $jurisdiction, ?GroupInterface $organisation, ?int $locked_id = NULL): array {
    $query = $this->tenantScopedEntityQuery->getQuery('application', $this->account)
      ->condition('uuid', $uuid)
      ->range(0, 1);
    $this->tenantScopedEntityQuery->applyWorkspaceScope($query, 'application', $jurisdiction, $organisation);
    if ($locked_id !== NULL) {
      // Read the same row the version guard already locked by primary key.
      $query->condition('id', $locked_id)->addTag('beantragt_application_locked_visibility');
    }
    return $query->execute();
  }

  /**
   * Identifies the staff account profile accepted by the API.
   */
  public static function supportsAccount(AccountInterface $account): bool {
    return !BeantragtRoles::isServiceAccount($account)
      && ((int) $account->id() === 1 || BeantragtRoles::isStaffAccount($account));
  }

  /**
   * Checks staff profile and read rights for direct controller calls.
   */
  private function authorizeStaff(): void {
    if ((int) $this->account->id() <= 0) {
      throw new StaffApiException(Response::HTTP_UNAUTHORIZED, 'auth.required', 'Authentication required.');
    }
    if (!self::supportsAccount($this->account)) {
      throw new StaffApiException(Response::HTTP_FORBIDDEN, 'auth.unsupported_profile', 'This endpoint requires a staff account.');
    }
    if (!$this->accountCanViewApplications($this->account)) {
      throw new StaffApiException(Response::HTTP_FORBIDDEN, 'application.forbidden', 'The authenticated staff account is not allowed to read applications.');
    }
  }

  /**
   * Resolves the required staff workspace scope.
   *
   * @return array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Resolved workspace scope, or an error response.
   */
  public function resolveWorkspace(Request $request): array|JsonResponse {
    try {
      return $this->requireWorkspace($request);
    }
    catch (StaffApiException $exception) {
      return StaffApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->getStatusCode());
    }
  }

  /**
   * Resolves the jurisdiction and its optional office as a single workspace.
   *
   * @return array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}
   *   The authorized workspace.
   */
  private function requireWorkspace(Request $request): array {
    $this->authorizeStaff();
    $query = $request->query->all();
    if (!array_key_exists('jurisdiction', $query)) {
      throw new StaffApiException(Response::HTTP_BAD_REQUEST, 'workspace.required', 'Query parameter jurisdiction is required.');
    }

    foreach (['jurisdiction', 'organisation', 'organization', 'org'] as $parameter) {
      if (array_key_exists($parameter, $query) && !is_string($query[$parameter])) {
        throw new StaffApiException(Response::HTTP_BAD_REQUEST, 'request.invalid', "Query parameter $parameter must be a string.");
      }
    }

    $jurisdiction_slug = $this->normalizeSlug($query['jurisdiction']);
    if ($jurisdiction_slug === NULL) {
      throw $this->workspaceNotFound();
    }

    $jurisdiction = $this->loadGroupBySlug('jur', $jurisdiction_slug);
    if (!$jurisdiction instanceof GroupInterface) {
      throw $this->workspaceNotFound();
    }

    $scope = ['jurisdiction' => $jurisdiction];
    $organisation_value = $query['organisation'] ?? $query['organization'] ?? $query['org'] ?? NULL;
    if ($organisation_value !== NULL) {
      $organisation_slug = $this->normalizeSlug($organisation_value);
      if ($organisation_slug === NULL) {
        throw $this->workspaceNotFound();
      }
      $organisation = $this->loadOrganisationBySlug($organisation_slug, (int) $jurisdiction->id());
      if (!$organisation instanceof GroupInterface) {
        throw $this->workspaceNotFound();
      }
      $scope['organisation'] = $organisation;
    }

    if (!$this->accountCanReadScope($jurisdiction, $scope['organisation'] ?? NULL)) {
      throw new StaffApiException(Response::HTTP_FORBIDDEN, 'workspace.forbidden', 'The authenticated staff account cannot read this workspace scope.');
    }
    return $scope;
  }

  /**
   * Returns TRUE when the account can read the requested workspace scope.
   */
  public function accountCanReadScope(GroupInterface $jurisdiction, ?GroupInterface $organisation = NULL): bool {
    if ($this->account->hasPermission('administer application entities')
      || $this->account->hasPermission('bypass beantragt group scope')) {
      return TRUE;
    }

    if ($organisation instanceof GroupInterface) {
      return $this->accountIsGroupMember($organisation)
        || $this->accountHasGroupAdminRole($jurisdiction);
    }

    return $this->accountHasGroupAdminRole($jurisdiction);
  }

  /**
   * Returns TRUE when the account has any membership in a group.
   */
  public function accountIsGroupMember(GroupInterface $group): bool {
    return $this->membership($group) !== NULL;
  }

  /**
   * Returns TRUE when the account has an explicit Group admin role.
   */
  private function accountHasGroupAdminRole(GroupInterface $group): bool {
    return ApplicationCaseScope::hasAdminGroupRole($this->membership($group)?->getRoles(FALSE) ?? []);
  }

  /**
   * Loads the current user's membership of one workspace.
   */
  private function membership(GroupInterface $group): ?GroupMembershipInterface {
    return ApplicationMembershipBatch::loadMembership($this->manager, (int) $group->id(), $this->account);
  }

  /**
   * Loads a jurisdiction or organisation group by public slug.
   */
  private function loadGroupBySlug(string $bundle, string $slug): ?GroupInterface {
    $storage = $this->manager->getStorage('group');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->condition('field_slug', $slug)
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    $group = $storage->load(reset($ids));
    return $group instanceof GroupInterface ? $group : NULL;
  }

  /**
   * Loads an organisation group by public slug and jurisdiction.
   */
  private function loadOrganisationBySlug(string $slug, int $jurisdiction_id): ?GroupInterface {
    $storage = $this->manager->getStorage('group');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'org')
      ->condition('field_slug', $slug)
      ->condition('field_jurisdiction', $jurisdiction_id)
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }
    $group = $storage->load(reset($ids));
    return $group instanceof GroupInterface ? $group : NULL;
  }

  /**
   * Normalizes a public workspace slug.
   */
  private function normalizeSlug(string $value): ?string {
    $slug = strtolower(trim($value));
    return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,126}[a-z0-9])?$/', $slug) === 1 ? $slug : NULL;
  }

  /**
   * Returns TRUE when an account has application view permissions.
   */
  private function accountCanViewApplications(AccountInterface $account): bool {
    return $account->hasPermission('administer application entities')
      || $account->hasPermission('bypass beantragt group scope')
      || $account->hasPermission('view published application entities')
      || $account->hasPermission('view unpublished application entities');
  }

  /**
   * Creates the v1 workspace-not-found error.
   */
  private function workspaceNotFound(): StaffApiException {
    return new StaffApiException(Response::HTTP_NOT_FOUND, 'workspace.not_found', 'Workspace scope not found.');
  }

}
