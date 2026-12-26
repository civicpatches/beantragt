<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationLockedHttpException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\RevisionLog;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Applies staff corrections against the form revision pinned at submission.
 */
final class ApplicationDataCorrection {

  private const MAX_DATA_BYTES = 1048576;
  private const MAX_REASON_LENGTH = 500;

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly ApplicationDataEditAccess $dataEditAccess,
    private readonly ApplicationDataEditValidator $dataEditValidator,
    private readonly ?ApplicationDataProtectionService $dataProtection,
    private readonly ?ApplicationDependentMutationLock $applicationMutationLock,
    private readonly ApplicationWorkflowMutation $workflowMutation,
    private readonly ?StaffApplicationAccess $staffAccess = NULL,
  ) {}

  /**
   * Normalizes the required audit reason for both correction routes.
   */
  public function normalizeReason(mixed $reason, bool $strict = FALSE): string {
    if ($strict && $reason !== NULL && !is_string($reason)) {
      throw new BadRequestHttpException('The correction reason must be text.');
    }
    $normalized = is_string($reason) ? trim(preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($reason)) ?? '') : '';
    if ($normalized === '') {
      throw new StaffApiException(400, 'application.data_edit_reason_required', 'A reason is required to correct application data.');
    }
    if (mb_strlen($normalized) > self::MAX_REASON_LENGTH || ($strict && mb_strlen($reason) > self::MAX_REASON_LENGTH)) {
      throw new StaffApiException(400, 'application.data_edit_reason_too_long', 'The correction reason must be at most 500 characters.');
    }
    return $normalized;
  }

  /**
   * Validates keys and nested shape before using submitted form values.
   */
  public function assertDataShape(array $data): void {
    $this->dataEditValidator->assertSafeDataShape($data);
  }

  /**
   * Checks the normalized request size before version or lock errors.
   */
  public function assertRequestSize(ApplicationInterface $application, array $data): void {
    $schema = $this->dataEditAccess->schema($application);
    if ($schema === NULL) {
      return;
    }
    try {
      $data = $this->dataEditValidator->normalizeData($schema, $data);
    }
    catch (UnprocessableEntityHttpException) {
      // The pinned schema is validated under the lock with the other rules.
      return;
    }
    $this->encodeData($data);
  }

  /**
   * Checks the legacy entity update and protection rules.
   */
  public function assertAccess(ApplicationInterface $application): void {
    if ($this->dataEditAccess->accessFailure($application, $this->currentUser) !== NULL) {
      throw new AccessDeniedHttpException();
    }
  }

  /**
   * Refuses corrections to data already planned for transfer.
   */
  public function assertTransferAvailable(ApplicationInterface $application): void {
    if ($this->dataEditAccess->transferBlocksCorrection($application)) {
      throw new StaffApiException(409, 'application.data_edit_transfer_locked', 'Application data cannot be corrected after a transfer has been planned.');
    }
  }

  /**
   * Uses the same case lease as the v1 version guard for a legacy write.
   */
  public function updateLegacy(ApplicationInterface $application, int $expected_changed, array $data, string $reason): ApplicationInterface {
    if ($expected_changed !== $application->getChangedTime()) {
      throw new ConflictHttpException('Application changed since it was loaded.');
    }

    if ($this->applicationMutationLock === NULL || !$this->applicationMutationLock->acquireApplication($application)) {
      throw new ApplicationLockedHttpException();
    }
    try {
      $storage = $this->manager->getStorage('application');
      $current = $storage->loadUnchanged($application->id());
      if (!$current instanceof ApplicationInterface || $current->uuid() !== $application->uuid()) {
        throw new ConflictHttpException('Application no longer exists.');
      }
      if ($this->staffAccess !== NULL) {
        $this->staffAccess->refreshAccessCaches($current);
      }
      else {
        $this->manager->getAccessControlHandler('application')->resetCache();
      }
      $this->assertAccess($current);
      $this->assertTransferAvailable($current);
      if ($expected_changed !== $current->getChangedTime() || $current->getRevisionId() !== $application->getRevisionId()) {
        throw new ConflictHttpException('Application changed since it was loaded.');
      }
      $this->assertDataShape($data);
      $this->prepare($current, $data, $reason);
      $this->workflowMutation->saveUnlessLocked($current);
      return $current;
    }
    finally {
      $this->applicationMutationLock->release($application);
    }
  }

  /**
   * Validates and prepares the revision under the caller's case lock.
   */
  public function prepare(ApplicationInterface $application, array $data, string $reason): void {
    $schema = $this->dataEditAccess->schema($application);
    if ($schema === NULL) {
      throw new UnprocessableEntityHttpException('Application schema is missing.');
    }
    $original_data = $this->dataProtection?->revealDataJson($application->getData())
      ?? json_decode($application->getData() ?? '', TRUE);
    $original_data = is_array($original_data) && !array_is_list($original_data) ? $original_data : [];
    $data = $this->dataEditValidator->normalizeData($schema, $data, $original_data);
    // The read-only origin determines the shape of repeatable sections.
    $this->dataEditValidator->validate($schema, $data, $original_data, $application->getOrigin());

    $data_json = $this->encodeData($data);

    $application->setNewRevision(TRUE);
    $application->setRevisionUserId((int) $this->currentUser->id());
    $application->setRevisionCreationTime($this->time->getRequestTime());
    RevisionLog::setEvent($application, 'data_edited');
    RevisionLog::setMessage($application, $reason);
    $application->set('field_data', $data_json);
    $application->refreshCrmDataFromSchema($data_json, $schema);
    if ($this->dataProtection instanceof ApplicationDataProtectionService) {
      $this->dataProtection->protectApplicationIdentityLinkage($application);
    }

    $violations = $application->validate();
    if ($violations->count() > 0) {
      throw new UnprocessableEntityHttpException((string) $violations[0]->getMessage());
    }
  }

  /**
   * Encodes the canonical data with the shared one MiB limit.
   */
  private function encodeData(array $data): string {
    try {
      $data_json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    catch (\JsonException $exception) {
      throw new BadRequestHttpException('Application data is not valid JSON.', $exception);
    }

    if (strlen($data_json) > self::MAX_DATA_BYTES) {
      throw new BadRequestHttpException('Application data is too large.');
    }

    return $data_json;
  }

}
