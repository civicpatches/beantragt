<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationLockedHttpException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\PublicRejectionReason;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_workflow\Service\WorkflowManager;
use Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Applies the workflow changes shared by the admin and staff v1 routes.
 */
final class ApplicationWorkflowMutation {

  public const ROLLBACK_TARGET_NOT_IN_WORKFLOW_CODE = 'workflow.rollback_target_not_in_workflow';
  public const ROLLBACK_TARGET_NOT_IN_WORKFLOW_MESSAGE = 'The previous status is not part of the workflow that governs this form.';
  public const SUBMISSION_LOCALES = ['de' => TRUE, 'en' => TRUE];

  private const SUBMISSION_LOCALE_WORKFLOW_ATTRIBUTE = 'submissionLocale';

  /**
   * Constructs the workflow mutation service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ApplicationWorkflowRead $workflowRead,
    private readonly ?EffectiveWorkflowResolver $resolver,
    private readonly ?WorkflowManager $workflowManager = NULL,
  ) {}

  /**
   * Rejects a missing status or a no-op transition.
   */
  public function assertTransitionTarget(ApplicationInterface $application, int $target_status_id): void {
    if ($target_status_id <= 0 || $target_status_id === (int) ($application->get('field_workflow_status')->target_id ?? 0)) {
      throw new BadRequestHttpException('Target workflow status is invalid.');
    }
  }

  /**
   * Prepares a transition and returns its normalized applicant-facing reason.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application being changed.
   * @param int $target_status_id
   *   The selected internal status ID.
   * @param array<string, mixed> $attributes
   *   Submitted workflow attributes.
   * @param string $note
   *   The normalized internal revision note.
   * @param mixed $reason
   *   The supplied applicant-facing reason.
   */
  public function prepareTransition(ApplicationInterface $application, int $target_status_id, array $attributes, string $note, mixed $reason): string {
    if (array_key_exists(self::SUBMISSION_LOCALE_WORKFLOW_ATTRIBUTE, $attributes)) {
      throw new BadRequestHttpException('Workflow attributes contain reserved submission metadata.');
    }
    $attributes_json = $this->transitionAttributesJson($application, $attributes);

    if (!is_string($reason) || mb_strlen($reason) > 1000) {
      throw new BadRequestHttpException('The public rejection reason must be text of at most 1000 characters.');
    }
    $reason = trim(preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($reason)) ?? '');

    $this->prepareStatus($application, $target_status_id, $attributes_json, $note);
    return $reason;
  }

  /**
   * Ensures attributes fit the stored JSON before checking a v1 precondition.
   */
  public function assertTransitionAttributeSize(ApplicationInterface $application, array $attributes): void {
    $this->transitionAttributesJson($application, $attributes);
  }

  /**
   * Encodes and bounds transition attributes with durable submission metadata.
   */
  private function transitionAttributesJson(ApplicationInterface $application, array $attributes): string {
    $attributes = $this->withPreservedSubmissionLocale($application, $attributes);
    try {
      $json = $this->encodeWorkflowAttributes($attributes);
    }
    catch (\JsonException $exception) {
      throw new BadRequestHttpException('Workflow attributes are not valid JSON.', $exception);
    }
    if (strlen($json) > 16384) {
      throw new BadRequestHttpException('Workflow attributes are too large.');
    }
    return $json;
  }

  /**
   * Pre-validates the locked v1 transition before applying the common change.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application being changed.
   * @param \Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface|null $target
   *   The target status resolved from the supplied UUID.
   * @param array<string, mixed> $attributes
   *   Submitted workflow attributes.
   * @param string $note
   *   The normalized internal revision note.
   * @param string $reason
   *   The supplied applicant-facing reason.
   */
  public function prepareStaffTransition(ApplicationInterface $application, ?WorkflowStatusInterface $target, array $attributes, string $note, string $reason): string {
    $target_id = (int) $target?->id();
    try {
      $this->assertTransitionTarget($application, $target_id);
    }
    catch (BadRequestHttpException $exception) {
      throw new UnprocessableEntityHttpException('Target workflow status is invalid.', $exception);
    }
    if ($target === NULL || $this->workflowManager === NULL) {
      throw new UnprocessableEntityHttpException('Target workflow status is invalid.');
    }

    $from = $this->workflowManager->resolveStatusEntity($application);
    if ($from === NULL || $from->getGroupId() !== $target->getGroupId()) {
      throw new UnprocessableEntityHttpException('Target workflow status is invalid.');
    }
    if ($this->workflowManager->isApplicationTransitionAllowed($application, $from, $target)) {
      $this->workflowManager->validateStaffTransitionAttributes($application, $target, $attributes);
      foreach ($this->workflowResolver()->transitionAttributeRules($application, $from, $target) as $rule) {
        $value = $attributes[$rule['code']] ?? NULL;
        if ($rule['datatype'] === 'imagelist' && is_array($value)) {
          foreach ($value as $file_uuid) {
            if (!is_string($file_uuid) || !Uuid::isValid($file_uuid)) {
              throw new StaffApiException(Response::HTTP_UNPROCESSABLE_ENTITY, 'workflow.attributes_invalid', 'Workflow file references must be UUIDs.', ['attributes' => [$rule['code']]]);
            }
          }
        }
      }
    }

    return $this->prepareTransition($application, $target_id, $attributes, $note, $reason);
  }

  /**
   * Saves a transition with its public reason available only during the save.
   */
  public function saveTransition(ApplicationInterface $application, string $reason): void {
    PublicRejectionReason::duringSave($application, $reason, $this->saveUnlessLocked(...));
  }

  /**
   * Confirms the workflow still requires an administrative status repair.
   */
  public function assertInReview(ApplicationInterface $application): void {
    $resolver = $this->workflowResolver();
    $resolver->refresh($application);
    // If the workflow changes again during a save, review is required again.
    if ($resolver->reviewCode($application) === NULL) {
      throw new ConflictHttpException('Application status is part of the current workflow.');
    }
  }

  /**
   * Prepares a repair to a non-decision status after the review check.
   */
  public function prepareCorrection(ApplicationInterface $application, int $target_status_id, string $note): void {
    if ($target_status_id <= 0
      || $target_status_id === (int) ($application->get('field_workflow_status')->target_id ?? 0)
      || !in_array($target_status_id, $this->workflowResolver()->correctionTargetIds($application), TRUE)) {
      throw new UnprocessableEntityHttpException('Target workflow status cannot be set by a correction.');
    }

    $application->allowWorkflowStatusReset();
    $attributes = $this->withPreservedSubmissionLocale($application, []);
    $this->prepareStatus($application, $target_status_id, $this->encodeWorkflowAttributes($attributes), $note);
  }

  /**
   * Prepares an undo, or returns FALSE when the old status left the workflow.
   */
  public function prepareRollback(ApplicationInterface $application, string $note): bool {
    $rollback_context = $this->workflowRead->rollbackContext($application, $this->currentUser);
    if ($rollback_context === NULL) {
      throw new ConflictHttpException('No previous workflow status revision exists.');
    }

    $previous_revision = $rollback_context['targetRevision'];
    $target_status_id = (int) ($previous_revision->get('field_workflow_status')->target_id ?? 0);
    if ($target_status_id <= 0) {
      throw new UnprocessableEntityHttpException('Previous workflow status is missing.');
    }
    if (!$this->workflowRead->rollbackTargetInWorkflow($application, $target_status_id)) {
      return FALSE;
    }

    $previous_attributes = $this->withPreservedSubmissionLocale(
      $application,
      $this->decodeWorkflowAttributes($previous_revision->get('field_workflow_attributes')->value ?? NULL),
    );
    $previous_attributes_json = $previous_attributes === []
      ? NULL
      : $this->encodeWorkflowAttributes($previous_attributes);

    $application->allowWorkflowStatusReset();
    // A rollback preserves the explicitly set deadline, as before.
    $this->prepareStatus($application, $target_status_id, $previous_attributes_json, $note, apply_sla: FALSE);
    return TRUE;
  }

  /**
   * Checks the application's ability to store a deadline.
   */
  public function assertDeadlineAvailable(ApplicationInterface $application): void {
    if (!$application->hasField('field_due_date')) {
      throw new UnprocessableEntityHttpException('Application due date field is not installed.');
    }
  }

  /**
   * Validates the calendar date. The admin API also accepts trimmed blanks.
   */
  public function normalizeDueDate(mixed $due_date, bool $allow_blank = FALSE): ?string {
    if ($due_date !== NULL && !is_string($due_date)) {
      throw new BadRequestHttpException('Due date must be a date string or null.');
    }
    if (is_string($due_date)) {
      if ($allow_blank) {
        $due_date = trim($due_date);
        if ($due_date === '') {
          return NULL;
        }
      }
      if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $due_date)) {
        throw new BadRequestHttpException('Due date must use YYYY-MM-DD.');
      }
      [$year, $month, $day] = array_map('intval', explode('-', $due_date));
      if (!checkdate($month, $day, $year)) {
        throw new BadRequestHttpException('Due date is invalid.');
      }
    }

    return $due_date;
  }

  /**
   * Prepares a deadline change.
   */
  public function prepareDeadline(ApplicationInterface $application, ?string $due_date, string $note = ''): void {
    RevisionLog::setEvent($application, 'due_date_changed');
    $this->prepareRevision($application, $note);
    $application->set('field_due_date', $due_date);
    $this->validate($application);
  }

  /**
   * Saves a legacy mutation, preserving the shared case-lock failure response.
   */
  public function saveUnlessLocked(ApplicationInterface $application): void {
    try {
      $application->save();
    }
    catch (EntityStorageException $exception) {
      throw ApplicationLockedHttpException::fromFailure($exception);
    }
  }

  /**
   * Prepares the revision and applies the workflow status and attributes.
   */
  private function prepareStatus(ApplicationInterface $application, int $target_status_id, ?string $attributes_json, string $note, bool $apply_sla = TRUE): void {
    $this->prepareRevision($application, $note);
    $application->set('field_workflow_status', ['target_id' => $target_status_id]);
    $application->set('field_workflow_attributes', $attributes_json);
    if ($apply_sla) {
      $this->applyStatusSlaDueDate($application, $target_status_id);
    }
    $this->validate($application);
  }

  /**
   * Starts a revision attributed to the acting staff account.
   */
  private function prepareRevision(ApplicationInterface $application, string $note): void {
    $application->setNewRevision(TRUE);
    $application->setRevisionUserId((int) $this->currentUser->id());
    $application->setRevisionCreationTime($this->time->getRequestTime());
    RevisionLog::setMessage($application, $note);
  }

  /**
   * Runs entity validation before storage and its presave hooks.
   */
  private function validate(ApplicationInterface $application): void {
    $violations = $application->validate();
    if ($violations->count() > 0) {
      throw new UnprocessableEntityHttpException((string) $violations[0]->getMessage());
    }
  }

  /**
   * Returns the effective workflow resolver.
   */
  private function workflowResolver(): EffectiveWorkflowResolver {
    return $this->resolver ?? throw new \LogicException('The effective workflow resolver is not available.');
  }

  /**
   * Applies the target status SLA as a due date when configured.
   */
  private function applyStatusSlaDueDate(ApplicationInterface $application, int $target_status_id): void {
    if ($target_status_id <= 0 || !$application->hasField('field_due_date')) {
      return;
    }

    $status = $this->manager
      ->getStorage('workflow_status')
      ->load($target_status_id);
    if (!$status instanceof WorkflowStatusInterface || $status->isTerminal()) {
      return;
    }

    $sla_days = $status->getSlaDays();
    if ($sla_days <= 0) {
      return;
    }

    $due_date = (new \DateTimeImmutable('@' . $this->time->getRequestTime()))
      ->setTimezone(new \DateTimeZone('Europe/Berlin'))
      ->modify('+' . $sla_days . ' days')
      ->format('Y-m-d');
    $application->set('field_due_date', $due_date);
  }

  /**
   * Encodes workflow attributes as a JSON object string.
   *
   * @param array<string, mixed> $attributes
   *   Workflow attributes.
   *
   * @throws \JsonException
   *   Thrown when the attributes cannot be encoded.
   */
  private function encodeWorkflowAttributes(array $attributes): string {
    return $attributes === []
      ? '{}'
      : json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
  }

  /**
   * Decodes stored workflow attributes.
   *
   * @return array<string, mixed>
   *   Stored object attributes, or an empty object when absent or invalid.
   */
  private function decodeWorkflowAttributes(?string $attributes_json): array {
    if ($attributes_json === NULL || trim($attributes_json) === '') {
      return [];
    }

    try {
      $attributes = json_decode($attributes_json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return [];
    }

    if (!is_array($attributes) || ($attributes !== [] && array_is_list($attributes))) {
      return [];
    }

    return $attributes;
  }

  /**
   * Keeps submit-time metadata across workflow status attribute writes.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   Application with stored workflow attributes.
   * @param array<string, mixed> $attributes
   *   Workflow transition attributes.
   *
   * @return array<string, mixed>
   *   Attributes with durable submission metadata restored.
   */
  private function withPreservedSubmissionLocale(ApplicationInterface $application, array $attributes): array {
    $submission_locale = $this->submissionLocaleFromApplication($application);
    if ($submission_locale !== NULL) {
      $attributes[self::SUBMISSION_LOCALE_WORKFLOW_ATTRIBUTE] = $submission_locale;
    }

    return $attributes;
  }

  /**
   * Returns the stored submit-time locale for citizen notifications.
   */
  private function submissionLocaleFromApplication(ApplicationInterface $application): ?string {
    $attributes = $this->decodeWorkflowAttributes($application->get('field_workflow_attributes')->value ?? NULL);
    $submission_locale = $attributes[self::SUBMISSION_LOCALE_WORKFLOW_ATTRIBUTE] ?? NULL;

    return is_string($submission_locale) && isset(self::SUBMISSION_LOCALES[$submission_locale])
      ? $submission_locale
      : NULL;
  }

}
