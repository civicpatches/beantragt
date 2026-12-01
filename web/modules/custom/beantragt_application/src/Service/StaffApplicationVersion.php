<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationLockedHttpException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_workflow\Exception\WorkflowTransitionRejectedException;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Connection;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issues opaque staff version tokens and guards application updates.
 */
final class StaffApplicationVersion {

  /**
   * Base-table fields used by application view and workflow access checks.
   */
  private const ACCESS_FIELDS = [
    'status',
    'uid',
    'field_email_confirmed',
    'field_group',
    'field_jurisdiction',
    'field_organisation',
    'field_public_status_token_hash',
    'field_schema',
    'field_schema_revision_id',
  ];

  public function __construct(
    private readonly ApplicationDependentMutationLock $mutationLock,
    private readonly Connection $database,
  ) {}

  /**
   * Signs the persisted version of an application with a site-local key.
   */
  public function issue(ApplicationInterface $application): string {
    return $this->sign((string) $application->uuid(), (int) $application->getRevisionId(), (int) $application->getChangedTime());
  }

  /**
   * Signs the same version fields for an entity and a locked database row.
   */
  private function sign(string $uuid, int $revisionId, int $changed): string {
    $key = hash_hkdf('sha256', Settings::getHashSalt(), 32, 'beantragt_staff_application_version_v1');
    $version = implode(':', [$uuid, $revisionId, $changed]);
    return Crypt::hmacBase64($version, $key);
  }

  /**
   * Checks a version and saves the callback's changes under the case lock.
   *
   * Pass a bound application. Authorization runs before exposing a conflict.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application already bound by the staff access check.
   * @param string|null $expectedVersion
   *   The token supplied by the caller after request validation.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void|null $mutate
   *   Applies changes or throws. Omit when the persist callback handles both.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void|null $persist
   *   Optional save wrapper for metadata that only exists during the save.
   * @param bool $serialize
   *   Queue versioned writers before taking the case lease so a competing
   *   request can finish and leave a newer version for the next request.
   * @param callable(?\Drupal\beantragt_application\Entity\ApplicationInterface, bool): void|null $authorize
   *   Rechecks access to the current case before disclosing its version state.
   *   The flag indicates whether the case row is locked.
   * @param list<string> $accessFields
   *   Additional base-table fields needed for an operation-specific check.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void|null $afterSave
   *   Optional notification after the transaction succeeds and before unlock.
   *
   * @return \Drupal\beantragt_application\Entity\ApplicationInterface
   *   The saved application.
   */
  public function save(ApplicationInterface $application, ?string $expectedVersion, ?callable $mutate, ?callable $persist = NULL, bool $serialize = FALSE, ?callable $authorize = NULL, array $accessFields = [], ?callable $afterSave = NULL): ApplicationInterface {
    if ($expectedVersion === NULL || $expectedVersion === '') {
      throw new StaffApiException(Response::HTTP_PRECONDITION_REQUIRED, 'application.version_required', 'An expectedVersion token is required.');
    }

    // Keep this owner separate from the entity owner used by presave.
    $lock_owner = new \stdClass();
    $write_owner = new \stdClass();
    try {
      if (($serialize && !$this->mutationLock->acquireVersionedWrite($application, $write_owner))
        || !$this->mutationLock->acquireCase($application, $lock_owner)) {
        // A committed snapshot can explain a conflict even when the case
        // is busy. It must pass the same access check before disclosure.
        if ($serialize) {
          $committed = $this->mutationLock->loadCurrentApplication((int) $application->id());
          if ($committed?->uuid() !== $application->uuid()) {
            $committed = NULL;
          }
          if ($authorize !== NULL) {
            $authorize($committed, FALSE);
          }
          if ($committed !== NULL) {
            $this->assertVersion($this->issue($committed), $expectedVersion);
          }
        }
        throw new ApplicationLockedHttpException();
      }

      $transaction = $this->database->startTransaction();
      try {
        $fields = $authorize === NULL ? [] : [...self::ACCESS_FIELDS, ...$accessFields];
        $row = $this->readCase($application, $fields);
        // The existing owner can reload the entity without renewing the lease.
        $current = $row === NULL ? NULL : $this->mutationLock->acquireCurrentApplication($application, $lock_owner);
        if ($row === NULL || $current === NULL) {
          if ($authorize !== NULL) {
            $authorize(NULL, FALSE);
          }
          throw new ApplicationLockedHttpException();
        }
        $version = $this->sign($row['uuid'], (int) $row['revision_id'], (int) $row['changed']);
        // Under REPEATABLE READ, an ordinary entity load can still be stale.
        $stale_snapshot = $this->issue($current) !== $version;
        if ($authorize !== NULL) {
          $access_case = $current;
          if ($stale_snapshot) {
            // Apply the locked access fields to a copy. The stale entity
            // cannot be saved even if the copy passes the access checks.
            $access_case = clone $current;
            foreach ($fields as $field) {
              $access_case->set($field, $row[$field]);
            }
          }
          $authorize($access_case, TRUE);
        }
        $this->assertVersion($version, $expectedVersion);
        if ($stale_snapshot) {
          if ($authorize === NULL) {
            throw new StaffApiException(Response::HTTP_CONFLICT, 'application.version_conflict', 'Application changed since it was loaded.');
          }
          throw new ApplicationLockedHttpException();
        }

        if ($mutate !== NULL) {
          $mutate($current);
        }
        $current->isDefaultRevision(TRUE);
        if ($persist === NULL) {
          $current->save();
        }
        else {
          $persist($current);
        }
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
      $transaction->commitOrRelease();
      if ($afterSave !== NULL) {
        $afterSave($current);
      }

      return $current;
    }
    catch (\Throwable $exception) {
      $failure = ApplicationLockedHttpException::fromFailure($exception);
      if ($failure instanceof ApplicationLockedHttpException) {
        throw new StaffApiException($failure->getStatusCode(), ApplicationLockedHttpException::ERROR_CODE, $failure->getMessage(), previous: $failure);
      }
      for ($cause = $failure; $cause !== NULL; $cause = $cause->getPrevious()) {
        if ($cause instanceof WorkflowTransitionRejectedException) {
          throw new StaffApiException(
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'workflow.transition_invalid',
            'Workflow transition is invalid for this application.',
            $cause->details,
            $failure,
          );
        }
      }
      throw $failure;
    }
    finally {
      try {
        $this->mutationLock->release($lock_owner);
      }
      finally {
        $this->mutationLock->release($write_owner);
      }
    }
  }

  /**
   * Reads case fields even when the transaction has an older snapshot.
   *
   * @return array<string, mixed>|null
   *   The locked case row, or NULL if the bound case no longer exists.
   */
  private function readCase(ApplicationInterface $application, array $access_fields): ?array {
    $query = $this->database->select('application', 'a');
    $query->fields('a', ['uuid', 'revision_id', 'changed']);
    if ($access_fields !== []) {
      $query->fields('a', $access_fields);
    }
    $query->condition('a.id', (int) $application->id());
    $query->forUpdate();
    $row = $query->execute()?->fetchAssoc();
    return $row && $row['uuid'] === $application->uuid() ? $row : NULL;
  }

  /**
   * Rejects a request whose version is already stale.
   */
  private function assertVersion(string $version, string $expected): void {
    if (!hash_equals($version, $expected)) {
      throw new StaffApiException(Response::HTTP_CONFLICT, 'application.version_conflict', 'Application changed since it was loaded.');
    }
  }

}
