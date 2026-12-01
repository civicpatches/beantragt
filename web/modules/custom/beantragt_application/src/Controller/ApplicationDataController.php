<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Controller;

use Drupal\beantragt_application\Access\ApplicationCaseScope;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationDeletionLockedException;
use Drupal\beantragt_application\Exception\ApplicationLockedHttpException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationCorrectionTransferLock;
use Drupal\beantragt_application\Service\ApplicationDataCorrection;
use Drupal\beantragt_application\Service\ApplicationDataEditAccess;
use Drupal\beantragt_application\Service\ApplicationDataEditValidator;
use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\ApplicantScopeMutationLock;
use Drupal\beantragt_application\Service\ApplicationWorkflowMutation;
use Drupal\beantragt_application\Service\ApplicationWorkflowRead;
use Drupal\beantragt_application\Service\EffectiveWorkflowResolver;
use Drupal\beantragt_application\Service\ProtectedDataGate;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Handles administrative application data edits.
 */
final class ApplicationDataController extends ControllerBase {

  /**
   * Locales a submission may carry; each needs a profile consent text.
   */
  public const SUBMISSION_LOCALES = ApplicationWorkflowMutation::SUBMISSION_LOCALES;

  /**
   * Applies submitted application data corrections.
   */
  private readonly ApplicationDataCorrection $dataCorrection;

  /**
   * Checks case-based data correction eligibility.
   */
  private readonly ApplicationDataEditAccess $dataEditAccess;

  /**
   * Resolves available workflow status changes.
   */
  private readonly ApplicationWorkflowRead $workflowRead;

  /**
   * Applies application status and deadline changes.
   */
  private readonly ApplicationWorkflowMutation $workflowMutation;

  /**
   * Error code of an undo whose target the form's workflow no longer has.
   */
  public const ROLLBACK_TARGET_NOT_IN_WORKFLOW_CODE = ApplicationWorkflowMutation::ROLLBACK_TARGET_NOT_IN_WORKFLOW_CODE;

  /**
   * Reason of the rollback target endpoint for the same case.
   */
  public const ROLLBACK_TARGET_NOT_IN_WORKFLOW_REASON = 'target_not_in_workflow';

  /**
   * Constructs an ApplicationDataController.
   */
  public function __construct(
    AccountInterface $current_user,
    private readonly TimeInterface $time,
    private readonly EntityTypeManagerInterface $manager,
    private readonly ApplicationCaseScope $applicationCaseScope,
    private readonly ?ApplicationDataProtectionService $dataProtection = NULL,
    ?ApplicationDataEditValidator $data_edit_validator = NULL,
    private readonly ?ApplicationDependentMutationLock $applicationMutationLock = NULL,
    private readonly ?ApplicantScopeMutationLock $applicantScopeMutationLock = NULL,
    private readonly ?ProtectedDataGate $protectedDataGate = NULL,
    private readonly ?EffectiveWorkflowResolver $workflowResolver = NULL,
    ?ApplicationCorrectionTransferLock $correctionTransferLock = NULL,
    ?ApplicationDataEditAccess $data_edit_access = NULL,
    ?ApplicationWorkflowRead $workflow_read = NULL,
    ?ApplicationWorkflowMutation $workflow_mutation = NULL,
    ?ApplicationDataCorrection $data_correction = NULL,
  ) {
    $this->currentUser = $current_user;
    $this->dataEditAccess = $data_edit_access ?? new ApplicationDataEditAccess($manager, $applicationCaseScope, $dataProtection, $applicationMutationLock, $correctionTransferLock);
    $this->workflowRead = $workflow_read ?? new ApplicationWorkflowRead($manager, $applicationCaseScope, $workflowResolver);
    $this->workflowMutation = $workflow_mutation ?? new ApplicationWorkflowMutation($manager, $current_user, $time, $this->workflowRead, $workflowResolver);
    $this->dataCorrection = $data_correction ?? new ApplicationDataCorrection($manager, $current_user, $time, $this->dataEditAccess, $data_edit_validator ?? new ApplicationDataEditValidator(), $dataProtection, $applicationMutationLock, $this->workflowMutation);
  }

  /**
   * Checks scoped access for administrative application data edits.
   */
  public function access(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    return $this->dataEditAccess->access($application, $account);
  }

  /**
   * Checks tenant-scoped access for permanently deleting an application.
   */
  public function deleteAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    // The route also requires application.delete.
    if (!$account->hasPermission('delete any application entities')
      && !$account->hasPermission('administer application entities')
      && !$account->hasPermission('bypass beantragt group scope')) {
      return AccessResult::forbidden('Missing application delete permission.')
        ->cachePerPermissions()->addCacheableDependency($application);
    }
    return $this->applicationCaseScope->access($application, $account)->setCacheMaxAge(0);
  }

  /**
   * Checks scoped access for administrative application status changes.
   */
  public function statusAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    // The route also requires application.update.
    if (!$account->hasPermission('manage workflow transitions')
      && !$account->hasPermission('administer application entities')
      && !$account->hasPermission('bypass beantragt group scope')) {
      return AccessResult::forbidden('Missing workflow transition permission.')
        ->cachePerPermissions()->addCacheableDependency($application);
    }
    return $this->applicationCaseScope->access($application, $account);
  }

  /**
   * Checks scoped access for revealing protected application data values.
   */
  public function protectedDataAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    // The gate lives in a service so the Nachreichung case view asks the
    // same question (D15); the route behaves as before.
    return ($this->protectedDataGate ?? new ProtectedDataGate($this->applicationCaseScope))->access($application, $account);
  }

  /**
   * Checks staff access to the application's workflow.
   *
   * Entity view alone also admits the citizen who owns the application.
   */
  public function workflowAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    return $this->protectedDataAccess($application, $account);
  }

  /**
   * Returns the governing workflow of one application for the staff UI.
   *
   * Internal route for the Nuxt proxy only, not part of /api/v1. The list of
   * allowed targets is computed here, the same way WorkflowManager enforces
   * it; Nuxt only adds the attribute definitions from the definition text.
   */
  public function workflow(ApplicationInterface $application): JsonResponse {
    $resolver = $this->workflowResolver();
    $source = $resolver->workflowSource($application);
    $override = $resolver->hasOverride($application);
    $options = $this->workflowRead->statusOptions($application, $this->currentUser);
    $review = $options['reviewCode'] === NULL ? NULL : [
      'code' => $options['reviewCode'],
      'can_correct' => $options['canChangeStatus'],
      'targets' => $this->statusReferences($options['correctionTargets']),
    ];

    $response = new JsonResponse([
      'form' => $source,
      'override' => $override,
      'definition' => $override ? $resolver->workflowDefinition($application) : NULL,
      'can_change_status' => $options['canChangeStatus'],
      'allowed_next' => $this->statusReferences($options['allowedTargets']),
      'review' => $review,
    ]);
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    return $response;
  }

  /**
   * Sets a valid status for an application whose status left its workflow.
   *
   * A repair, not a decision: allowed only while the review
   * state holds, the target is a status of the current workflow that is no
   * decision status, and the change is saved as an administrative reset. It
   * therefore skips transition validation, never starts a transfer and the
   * citizen gets at most the generic status mail; the note stays internal.
   */
  public function correctStatus(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing status correction payload.');
    }

    $lock_owner = $application;
    $application_lock_acquired = FALSE;
    try {
      if ($this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
        if (!$this->applicationMutationLock->acquireApplication($lock_owner)) {
          throw new ApplicationLockedHttpException();
        }
        $application_lock_acquired = TRUE;
      }

      $application_id = (int) $application->id();
      $storage = $this->manager->getStorage('application');
      $storage->resetCache([$application_id]);
      $reloaded = $storage->load($application_id);
      if (!$reloaded instanceof ApplicationInterface
        || $reloaded->uuid() !== $application->uuid()) {
        throw new ConflictHttpException('Application no longer exists.');
      }
      $application = $reloaded;

      $expected_status_id = $payload['expected_status_id'] ?? NULL;
      if (!is_string($expected_status_id) && !is_int($expected_status_id)) {
        throw new HttpException(428, 'Missing expected workflow status.');
      }
      $expected_status_id = (int) $expected_status_id;
      $current_status_id = (int) ($application->get('field_workflow_status')->target_id ?? 0);
      if ($expected_status_id <= 0 || $expected_status_id !== $current_status_id) {
        throw new ConflictHttpException('Application workflow status changed since it was loaded.');
      }

      $expected_changed = $payload['expected_changed'] ?? NULL;
      if (!is_string($expected_changed) && !is_int($expected_changed)) {
        throw new HttpException(428, 'Missing expected changed timestamp.');
      }
      if ($this->normalizeChangedTimestamp($expected_changed) !== $application->getChangedTime()) {
        throw new ConflictHttpException('Application changed since it was loaded.');
      }

      $this->workflowMutation->assertInReview($application);

      $target_status_id = $payload['target_status_id'] ?? NULL;
      if (!is_string($target_status_id) && !is_int($target_status_id)) {
        throw new BadRequestHttpException('Missing target workflow status.');
      }
      $note = is_string($payload['note'] ?? NULL) ? mb_substr(trim($payload['note']), 0, 2000) : '';
      $this->workflowMutation->prepareCorrection($application, (int) $target_status_id, $note);
      $this->workflowMutation->saveUnlessLocked($application);

      return new JsonResponse(
            [
              'success' => TRUE,
              'revision_id' => (int) $application->getRevisionId(),
              'target_status' => $this->statusSummaryFromApplication($application),
            ]
        );
    }
    finally {
      if ($application_lock_acquired
        && $this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
        $this->applicationMutationLock->release($lock_owner);
      }
    }
  }

  /**
   * Builds legacy id/UUID pairs for statuses; labels come from the catalogue.
   *
   * @param \Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface[] $statuses
   *   Target statuses.
   *
   * @return array<int, array{id: int, uuid: string}>
   *   References in the order given.
   */
  private function statusReferences(array $statuses): array {
    $references = [];
    foreach ($statuses as $status) {
      $uuid = $status->uuid();
      if (is_string($uuid) && $uuid !== '') {
        $references[] = ['id' => (int) $status->id(), 'uuid' => $uuid];
      }
    }
    return $references;
  }

  /**
   * Returns the effective workflow resolver.
   */
  private function workflowResolver(): EffectiveWorkflowResolver {
    if (!$this->workflowResolver instanceof EffectiveWorkflowResolver) {
      throw new \LogicException('The effective workflow resolver is not available.');
    }
    return $this->workflowResolver;
  }

  /**
   * Updates submitted application data and writes a new revision.
   */
  public function update(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload) || !array_key_exists('data', $payload)) {
      throw new BadRequestHttpException('Missing application data.');
    }

    $data = $payload['data'];
    if (!is_array($data) || array_is_list($data)) {
      throw new BadRequestHttpException('Application data must be an object.');
    }

    try {
      $reason = $this->dataCorrection->normalizeReason($payload['reason'] ?? NULL);
      $expected_changed = $payload['expected_changed'] ?? NULL;
      if (!is_string($expected_changed) && !is_int($expected_changed)) {
        throw new HttpException(428, 'Missing expected changed timestamp.');
      }
      $saved = $this->dataCorrection->updateLegacy($application, $this->normalizeChangedTimestamp($expected_changed), $data, $reason);
      return new JsonResponse(['success' => TRUE, 'revision_id' => (int) $saved->getRevisionId()]);
    }
    catch (StaffApiException $exception) {
      return $this->dataEditError($exception->errorCode, $exception->getMessage(), $exception->getStatusCode());
    }
  }

  /**
   * Returns a stable refusal code for the staff data correction proxy.
   */
  private function dataEditError(string $code, string $message, int $status): JsonResponse {
    return new JsonResponse([
      'message' => $message,
      'error' => ['code' => $code, 'message' => $message],
    ], $status, ['Cache-Control' => 'private, no-store, max-age=0']);
  }

  /**
   * Permanently deletes an application and its locally owned dependents.
   */
  public function delete(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing application deletion payload.');
    }

    $expected_changed = $payload['expected_changed'] ?? NULL;
    if (!is_string($expected_changed) && !is_int($expected_changed)) {
      throw new HttpException(428, 'Missing expected changed timestamp.');
    }
    $expected_changed = $this->normalizeChangedTimestamp($expected_changed);
    $loaded_revision_id = (int) $application->getRevisionId();
    $scope_lock_acquired = FALSE;
    $application_lock_acquired = FALSE;

    try {
      if ($this->applicantScopeMutationLock instanceof ApplicantScopeMutationLock) {
        if (!$this->applicantScopeMutationLock->acquireForApplication($application)) {
          throw new ConflictHttpException('The applicant scope is currently being changed or deleted.');
        }
        $scope_lock_acquired = TRUE;
      }
      if ($this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
        if (!$this->applicationMutationLock->acquireApplication($application)) {
          throw new ConflictHttpException('Application is currently being changed, deleted, or delivered.');
        }
        $application_lock_acquired = TRUE;
      }

      $current = $application;
      if ($this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
        $application_id = (int) $application->id();
        $storage = $this->manager->getStorage('application');
        $storage->resetCache([$application_id]);
        $reloaded = $storage->load($application_id);
        if (!$reloaded instanceof ApplicationInterface
          || $reloaded->uuid() !== $application->uuid()) {
          throw new ConflictHttpException('Application no longer exists.');
        }
        $current = $reloaded;
      }
      if ($expected_changed !== $current->getChangedTime()) {
        throw new ConflictHttpException('Application changed since it was loaded.');
      }
      if ($loaded_revision_id !== (int) $current->getRevisionId()) {
        throw new ConflictHttpException('Application revision changed since it was loaded.');
      }
      if (!$this->deleteAccess($current, $this->currentUser)->isAllowed()) {
        throw new AccessDeniedHttpException('Application is no longer deletable in the active tenant scope.');
      }

      $uuid = (string) $current->uuid();
      $current->delete();
    }
    catch (EntityStorageException $exception) {
      $cause = $exception;
      while ($cause instanceof \Throwable) {
        if ($cause instanceof ApplicationDeletionLockedException) {
          throw new ConflictHttpException('Application delivery is currently in progress. Retry deletion after delivery has finished.', $exception);
        }
        $cause = $cause->getPrevious();
      }
      throw $exception;
    }
    finally {
      if ($application_lock_acquired
        && $this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
        $this->applicationMutationLock->release($application);
      }
      if ($scope_lock_acquired
        && $this->applicantScopeMutationLock instanceof ApplicantScopeMutationLock) {
        $this->applicantScopeMutationLock->release($application);
      }
    }

    return new JsonResponse([
      'success' => TRUE,
      'id' => $uuid,
    ]);
  }

  /**
   * Returns decrypted application data for administrative detail/edit views.
   */
  public function view(ApplicationInterface $application): JsonResponse {
    $sensitive = $this->dataEditAccess->requiresProtectedReveal($application);
    $can_reveal = !$sensitive || $this->accountCanRevealProtectedData($application, $this->currentUser);
    $data = $can_reveal
      ? $this->revealDataJson($application->getData())
      : $this->redactApplicationData($application);
    // Logged only after a successful decrypt, so failures leave no entry.
    if ($sensitive && $can_reveal && $this->dataProtection instanceof ApplicationDataProtectionService) {
      $this->dataProtection->logProtectedReveal($application, $this->currentUser, 'admin_data');
    }
    $schema = $this->dataEditAccess->schema($application);
    $blocked_reason = $this->dataEditAccess->blockedReason($application, $this->currentUser, $schema);
    $response = new JsonResponse(
          [
            'data' => $data,
            'changed' => (string) $application->getChangedTime(),
            'meta' => [
              'protected_data_redacted' => !$can_reveal,
              'schema' => $this->applicationSchemaMeta($schema),
              'can_edit_data' => $blocked_reason === NULL,
              'can_delete' => $this->applicationCaseScope->canDelete($application, $this->currentUser),
              'edit_data_blocked_reason' => $blocked_reason,
            ],
          ]
      );
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    return $response;
  }

  /**
   * Builds a revision-aware form schema projection for administrative clients.
   *
   * @return array<string, mixed>|null
   *   A JSON:API-like schema shape, or NULL when the application has no schema.
   */
  private function applicationSchemaMeta(?FormSchemaInterface $schema): ?array {
    if ($schema === NULL) {
      return NULL;
    }

    return [
      'id' => $schema->uuid(),
      'type' => 'form_schema--form_schema',
      'attributes' => [
        'label' => (string) $schema->label(),
        'field_schema' => ['value' => $schema->getSchema()],
        'field_workflow_definition' => $schema->getWorkflowDefinition() !== NULL
          ? ['value' => $schema->getWorkflowDefinition()]
          : NULL,
        'field_version' => $schema->getVersion(),
        'changed' => gmdate(DATE_ATOM, $schema->getChangedTime()),
      ],
    ];
  }

  /**
   * Updates the workflow status and writes a guarded new revision.
   */
  public function updateStatus(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing status update payload.');
    }

    $bound_revision = $application->getRevisionId();
    return $this->withWorkflowCaseLock($application, function (ApplicationInterface $application) use ($payload, $bound_revision): JsonResponse {
      $expected_status_id = $payload['expected_status_id'] ?? NULL;
      if (!is_string($expected_status_id) && !is_int($expected_status_id)) {
        throw new HttpException(428, 'Missing expected workflow status.');
      }
      $expected_status_id = (int) $expected_status_id;
      $current_status_id = (int) ($application->get('field_workflow_status')->target_id ?? 0);
      if ($expected_status_id <= 0 || $expected_status_id !== $current_status_id) {
        throw new ConflictHttpException('Application workflow status changed since it was loaded.');
      }

      $this->assertWorkflowChangedTimestamp($application, $bound_revision, $payload['expected_changed'] ?? NULL);

      $target_status_id = $payload['target_status_id'] ?? NULL;
      if (!is_string($target_status_id) && !is_int($target_status_id)) {
        throw new BadRequestHttpException('Missing target workflow status.');
      }
      $target_status_id = (int) $target_status_id;
      $this->workflowMutation->assertTransitionTarget($application, $target_status_id);

      $attributes = $payload['attributes'] ?? [];
      // An empty JSON object decodes to [] in PHP and is a valid "no
      // attributes" payload for transitions without attribute definitions.
      if (!is_array($attributes) || ($attributes !== [] && array_is_list($attributes))) {
        throw new BadRequestHttpException('Workflow attributes must be an object.');
      }
      $note = is_string($payload['note'] ?? NULL) ? substr(trim($payload['note']), 0, 2000) : '';
      $reason = $this->workflowMutation->prepareTransition($application, $target_status_id, $attributes, $note, $payload['public_rejection_reason'] ?? '');
      $this->workflowMutation->saveTransition($application, $reason);

      return new JsonResponse(
            [
              'success' => TRUE,
              'revision_id' => (int) $application->getRevisionId(),
              'target_status' => $this->statusSummaryFromApplication($application),
            ]
        );
    });
  }

  /**
   * Updates the internal due date and writes a guarded new revision.
   */
  public function updateDeadline(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing deadline update payload.');
    }

    $bound_revision = $application->getRevisionId();
    return $this->withWorkflowCaseLock($application, function (ApplicationInterface $application) use ($payload, $bound_revision): JsonResponse {
      $this->workflowMutation->assertDeadlineAvailable($application);

      $this->assertWorkflowChangedTimestamp($application, $bound_revision, $payload['expected_changed'] ?? NULL);

      if (!array_key_exists('due_date', $payload)) {
        throw new BadRequestHttpException('Missing due date.');
      }
      $due_date = $this->workflowMutation->normalizeDueDate($payload['due_date'], allow_blank: TRUE);
      $note = is_string($payload['note'] ?? NULL) ? substr(trim($payload['note']), 0, 2000) : '';
      $this->workflowMutation->prepareDeadline($application, $due_date, $note);
      $this->workflowMutation->saveUnlessLocked($application);

      return new JsonResponse(
            [
              'success' => TRUE,
              'revision_id' => (int) $application->getRevisionId(),
              'due_date' => $due_date,
            ]
        );
    });
  }

  /**
   * Returns the previous distinct workflow status from revision history.
   */
  public function statusRollbackTarget(ApplicationInterface $application): JsonResponse {
    $rollback_context = $this->workflowRead->rollbackContext($application, $this->currentUser);
    if ($rollback_context === NULL) {
      return new JsonResponse(
            [
              'available' => FALSE,
            ]
        );
    }

    $previous_revision = $rollback_context['targetRevision'];
    $target_status_id = (int) ($previous_revision->get('field_workflow_status')->target_id ?? 0);
    if (!$this->workflowRead->rollbackTargetInWorkflow($application, $target_status_id)) {
      // Said before the click: the page offers the status correction.
      return new JsonResponse([
        'available' => FALSE,
        'reason' => self::ROLLBACK_TARGET_NOT_IN_WORKFLOW_REASON,
        'currentStatus' => $this->statusSummaryFromApplication($application),
        'targetStatus' => $this->statusSummaryFromApplication($previous_revision),
      ]);
    }

    return new JsonResponse(
          [
            'available' => TRUE,
            'currentStatus' => $this->statusSummaryFromApplication($application),
            'targetStatus' => $this->statusSummaryFromApplication($previous_revision),
            'currentStatusRevision' => $this->revisionSummary($rollback_context['currentStatusRevision']),
          ]
      );
  }

  /**
   * Resets the application to the previous distinct workflow status.
   */
  public function rollbackStatus(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing status rollback payload.');
    }

    $bound_revision = $application->getRevisionId();
    return $this->withWorkflowCaseLock($application, function (ApplicationInterface $application) use ($payload, $bound_revision): JsonResponse {
      $expected_status_id = $payload['expected_status_id'] ?? NULL;
      if (!is_string($expected_status_id) && !is_int($expected_status_id)) {
        throw new HttpException(428, 'Missing expected workflow status.');
      }
      $expected_status_id = (int) $expected_status_id;
      if ($expected_status_id <= 0 || $expected_status_id !== (int) ($application->get('field_workflow_status')->target_id ?? 0)) {
        throw new ConflictHttpException('Application workflow status changed since it was loaded.');
      }

      $this->assertWorkflowChangedTimestamp($application, $bound_revision, $payload['expected_changed'] ?? NULL);

      $note = is_string($payload['note'] ?? NULL) ? substr(trim($payload['note']), 0, 2000) : '';
      if (!$this->workflowMutation->prepareRollback($application, $note)) {
        $message = ApplicationWorkflowMutation::ROLLBACK_TARGET_NOT_IN_WORKFLOW_MESSAGE;
        $response = new JsonResponse([
          'message' => $message,
          'error' => [
            'code' => self::ROLLBACK_TARGET_NOT_IN_WORKFLOW_CODE,
            'message' => $message,
          ],
        ], 422);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        return $response;
      }
      $this->workflowMutation->saveUnlessLocked($application);

      return new JsonResponse(
            [
              'success' => TRUE,
              'revision_id' => (int) $application->getRevisionId(),
              'target_status' => $this->statusSummaryFromApplication($application),
            ]
        );
    });
  }

  /**
   * Keeps the legacy workflow preconditions and save under the case lease.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application already loaded and checked by the route.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): \Symfony\Component\HttpFoundation\JsonResponse $write
   *   The legacy preconditions, mutation and response.
   */
  private function withWorkflowCaseLock(ApplicationInterface $application, callable $write): JsonResponse {
    if ($this->applicationMutationLock === NULL) {
      return $write($application);
    }

    $owner = new \stdClass();
    try {
      $current = $this->applicationMutationLock->acquireCurrentApplication($application, $owner);
      if ($current === NULL) {
        throw new ApplicationLockedHttpException();
      }
      return $write($current);
    }
    finally {
      $this->applicationMutationLock->release($owner);
    }
  }

  /**
   * Rejects a stale timestamp or a same-second write since route binding.
   */
  private function assertWorkflowChangedTimestamp(ApplicationInterface $application, int|string|null $bound_revision, mixed $expected_changed): void {
    if (!is_string($expected_changed) && !is_int($expected_changed)) {
      throw new HttpException(428, 'Missing expected changed timestamp.');
    }
    if ($this->normalizeChangedTimestamp($expected_changed) !== $application->getChangedTime()
      || $bound_revision !== $application->getRevisionId()) {
      throw new ConflictHttpException('Application changed since it was loaded.');
    }
  }

  /**
   * Decodes stored application data, decrypting protected values when possible.
   */
  private function revealDataJson(?string $data_json): array {
    if ($this->dataProtection instanceof ApplicationDataProtectionService) {
      return $this->dataProtection->revealDataJson($data_json);
    }

    if ($data_json === NULL || trim($data_json) === '') {
      return [];
    }

    try {
      $data = json_decode($data_json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return [];
    }

    return is_array($data) && !array_is_list($data) ? $data : [];
  }

  /**
   * Returns redacted application data for scoped users without reveal access.
   */
  private function redactApplicationData(ApplicationInterface $application): array {
    if ($this->dataProtection instanceof ApplicationDataProtectionService) {
      return $this->dataProtection->redactApplicationData($application);
    }

    $data = $this->revealDataJson($application->getData());
    return array_fill_keys(
          array_keys($data), [
            ApplicationDataProtectionService::REDACTED_MARKER => TRUE,
          ]
      );
  }

  /**
   * Returns TRUE when an account may reveal sensitive application data values.
   */
  private function accountCanRevealProtectedData(ApplicationInterface $application, AccountInterface $account): bool {
    if ($account->hasPermission('administer application entities')
          || $account->hasPermission('bypass beantragt group scope')
      ) {
      return TRUE;
    }
    if (!$account->hasPermission('view protected application data')) {
      return FALSE;
    }
    return $this->protectedDataAccess($application, $account)->isAllowed();
  }

  /**
   * Builds revision metadata for the admin status history UI.
   *
   * @return array<string, mixed>
   *   Revision id, timestamp and author (or authorSystem for automatic
   *   changes) for the status history UI.
   */
  private function revisionSummary(ApplicationInterface $application): array {
    $summary = [
      'id' => (int) $application->getRevisionId(),
    ];

    $created = (int) $application->getRevisionCreationTime();
    if ($created > 0) {
      $summary['created'] = $created;
    }

    $revision_user = $application->getRevisionUser();
    if ($revision_user instanceof AccountInterface && $revision_user->isAnonymous()) {
      // Automatic changes (uid 0) belong to the system, not to "Anonymous".
      $summary['authorSystem'] = TRUE;
    }
    elseif ($revision_user instanceof UserInterface && $revision_user->access('view label', $this->currentUser)) {
      // Core grants "view label" on every user; the check only honours a
      // module that forbids it via hook_user_access(). The real boundary is
      // the staff-only route, the same as for the applicant contact data.
      $summary['authorName'] = $revision_user->getDisplayName();
    }

    return $summary;
  }

  /**
   * Builds a small status summary from an application's workflow status.
   *
   * @return array<string, mixed>
   *   Status target information for the admin UI.
   */
  private function statusSummaryFromApplication(ApplicationInterface $application): array {
    $status_id = (int) ($application->get('field_workflow_status')->target_id ?? 0);
    $status = $application->get('field_workflow_status')->entity ?? NULL;
    if (!$status instanceof FieldableEntityInterface || !$status->access('view', $this->currentUser)) {
      return [
        'internalId' => $status_id,
      ];
    }

    return [
      'id' => $status->uuid(),
      'internalId' => $status_id,
      'label' => $status->label(),
      'machineName' => $status->hasField('field_machine_name') ? (string) ($status->get('field_machine_name')->value ?? '') : '',
      'color' => $status->hasField('field_color') ? (string) ($status->get('field_color')->value ?? '') : '',
      'icon' => $status->hasField('field_icon') ? (string) ($status->get('field_icon')->value ?? '') : '',
    ];
  }

  /**
   * Normalizes a JSON:API changed value or unix timestamp for comparison.
   */
  private function normalizeChangedTimestamp(string|int $value): int {
    if (is_int($value)) {
      return $value;
    }

    if (ctype_digit($value)) {
      return (int) $value;
    }

    $timestamp = strtotime($value);
    if ($timestamp === FALSE) {
      throw new BadRequestHttpException('Expected changed timestamp is invalid.');
    }
    return $timestamp;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
          $container->get('current_user'),
          $container->get('datetime.time'),
          $container->get('entity_type.manager'),
          $container->get('beantragt_application.application_case_scope'),
          $container->get('beantragt_application.data_protection'),
          $container->get('beantragt_application.data_edit_validator'),
          $container->get('beantragt_application.dependent_mutation_lock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
          $container->get('beantragt_application.applicant_scope_mutation_lock'),
          $container->get('beantragt_application.protected_data_gate'),
          $container->get('beantragt_application.effective_workflow_resolver'),
          $container->get('beantragt_application.correction_transfer_lock', ContainerInterface::NULL_ON_INVALID_REFERENCE),
          $container->get('beantragt_application.data_edit_access'),
          $container->get('beantragt_application.workflow_read'),
          $container->get('beantragt_application.workflow_mutation'),
          $container->get('beantragt_application.data_correction'),
      );
  }

}
