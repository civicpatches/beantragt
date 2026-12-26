<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Controller\StaffApplicationWorkflowController;
use Drupal\beantragt_application\Entity\Application;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\PublicRejectionReason;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\beantragt_workflow\Event\WorkflowTransitionEvent;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Database\Event\StatementExecutionFailureEvent;
use Drupal\Core\Database\Event\StatementExecutionStartEvent;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises status and deadline writes through the staff v1 HTTP routes.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffWorkflowMutationKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_workflow'];

  private const WRITER_PERMISSIONS = [
    'view published application entities',
    'edit any application entities',
    'manage workflow transitions',
  ];

  /**
   * Provides the write paths, verbs and bodies needed before version checks.
   */
  public static function routes(): iterable {
    yield 'transition' => ['transitions', 'POST', ['targetStatusId' => '10000000-0000-4000-8000-000000000001']];
    yield 'rollback' => ['status-rollback', 'POST', []];
    yield 'correction' => ['status-correction', 'POST', ['targetStatusId' => '10000000-0000-4000-8000-000000000001']];
    yield 'deadline' => ['deadline', 'PUT', ['dueDate' => NULL]];
  }

  /**
   * Earlier contract errors win when later checks also fail.
   */
  #[DataProvider('routes')]
  public function testErrorOrder(string $path, string $method, array $valid_fields): void {
    [$application] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $reader = $this->createStaffAccount(permissions: [
      'view published application entities',
      'manage workflow transitions',
    ]);
    $restricted = $this->createStaffAccount();
    $citizen = $this->createUser();
    $basic = 'Basic ' . base64_encode($writer->getAccountName() . ':' . $writer->passRaw);
    $wrong_version = str_repeat('a', 43);
    $bad = '{not JSON';
    $valid = json_encode((object) $valid_fields, JSON_THROW_ON_ERROR);
    $stale = json_encode($valid_fields + ['expectedVersion' => $wrong_version], JSON_THROW_ON_ERROR);
    $missing_case = '10000000-0000-4000-8000-000000000001';

    foreach ([
      [400, 'auth.ambiguous', $citizen, FALSE, 'text/plain', $bad, $basic, FALSE, NULL],
      [401, 'auth.required', NULL, FALSE, 'text/plain', $bad, $basic, FALSE, NULL],
      [403, 'auth.unsupported_profile', $citizen, FALSE, 'text/plain', $bad, NULL, FALSE, NULL],
      [415, 'request.unsupported_media_type', $restricted, FALSE, 'application/vnd.api+json', $bad, NULL, FALSE, NULL],
      [403, 'csrf.invalid', $restricted, FALSE, 'application/json', $bad, NULL, FALSE, NULL],
      [403, 'permission.denied', $restricted, TRUE, 'application/json', $bad, NULL, FALSE, NULL],
      [403, 'workspace.forbidden', $writer, TRUE, 'application/json', $bad, NULL, FALSE, $missing_case],
      [404, 'application.not_found', $writer, TRUE, 'application/json', $bad, NULL, TRUE, $missing_case],
      [403, 'application.forbidden', $reader, TRUE, 'application/json', $bad, NULL, TRUE, NULL],
      [400, 'request.invalid', $writer, TRUE, 'application/json', $bad, NULL, TRUE, NULL],
      [400, 'request.invalid', $writer, TRUE, 'application/json', '{"unknown":true}', NULL, TRUE, NULL],
      [428, 'application.version_required', $writer, TRUE, 'application/json', $valid, NULL, TRUE, NULL],
      [409, 'application.version_conflict', $writer, TRUE, 'application/json', $stale, NULL, TRUE, NULL],
    ] as [$status, $code, $account, $csrf, $media_type, $body, $authorization, $select_office, $uuid]) {
      $request = Request::create($this->url($uuid ?? $application->uuid(), $path, $select_office), $method, server: [
        'CONTENT_TYPE' => $media_type,
        'HTTP_ACCEPT' => 'application/json',
        ...($authorization === NULL ? [] : ['HTTP_AUTHORIZATION' => $authorization]),
      ], content: $body);
      $this->assertError($status, $code, $this->request($request, $account, $csrf));
    }

    $this->assertSame($application->getRevisionId(), $this->reload($application)->getRevisionId());
    $this->useDatabaseCaseLock();
    $other_owner = new DatabaseLockBackend($this->container->get('database'));
    $case_lock = Application::deletionLockName((int) $application->id());
    $this->assertTrue($other_owner->acquire($case_lock));
    try {
      $this->assertError(428, 'application.version_required', $this->write($application, $writer, $path, $valid_fields));
      $stale_and_locked = $this->write($application, $writer, $path, $valid_fields + ['expectedVersion' => $wrong_version]);
      $this->assertError(409, 'application.version_conflict', $stale_and_locked);
      $locked = $this->write($application, $writer, $path, $valid_fields + ['expectedVersion' => $this->version($application)]);
      $this->assertError(423, 'application.locked', $locked);
    }
    finally {
      $other_owner->release($case_lock);
    }

    $numeric = Request::create($this->url((string) $application->id(), $path), $method, server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => 'application/json',
    ], content: $valid);
    $this->assertSame(404, $this->request($numeric, $writer, TRUE)->getStatusCode());
  }

  /**
   * Transition rules, revision metadata, SLA and public reason are enforced.
   */
  public function testTransitionAttributesAndRevision(): void {
    [$application, $statuses] = $this->createWorkflowCase([
      ['code' => 'review_note', 'datatype' => 'string', 'required' => TRUE],
      ['code' => 'evidence', 'datatype' => 'imagelist', 'required' => FALSE],
    ]);
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $version = $this->version($application);
    $payload = ['expectedVersion' => $version, 'targetStatusId' => $statuses['in_bearbeitung']->uuid()];

    foreach ([
      [400, 'request.invalid', ['targetStatusId' => 123]],
      [400, 'request.invalid', ['attributes' => []]],
      [400, 'request.invalid', ['note' => str_repeat('ü', 2001)]],
      [400, 'request.invalid', ['publicRejectionReason' => str_repeat('ü', 1001)]],
      [422, 'workflow.attributes_invalid', []],
      [422, 'workflow.attributes_invalid', ['attributes' => ['review_note' => 'Wert', 'unknown' => TRUE]]],
      [422, 'workflow.attributes_invalid', ['attributes' => ['review_note' => 'Wert', 'evidence' => [123]]]],
      [422, 'workflow.transition_invalid', ['targetStatusId' => $statuses['abgeschlossen']->uuid()]],
    ] as [$status, $code, $change]) {
      $this->assertError($status, $code, $this->write($application, $writer, 'transitions', $change + $payload));
    }
    $oversized = [
      'attributes' => ['review_note' => str_repeat('x', 16384)],
      'targetStatusId' => $payload['targetStatusId'],
    ];
    foreach ([$oversized, $oversized + ['expectedVersion' => str_repeat('a', 43)]] as $invalid) {
      $this->assertError(400, 'request.invalid', $this->write($application, $writer, 'transitions', $invalid));
    }
    $this->assertSame($version, $this->version($this->reload($application)));

    $internal = str_repeat('ü', 2000);
    $response = $this->write($application, $writer, 'transitions', $payload + [
      'attributes' => ['review_note' => 'Fiktive Prüfung'],
      'note' => $internal,
    ]);
    $current = $this->assertSaved($application, $writer, $response, 'status_changed', $internal);
    $this->assertSame('in_bearbeitung', $current->getWorkflowStatus());
    $this->assertSame(['review_note' => 'Fiktive Prüfung', 'submissionLocale' => 'de'], json_decode($current->get('field_workflow_attributes')->value, TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertNotEmpty($current->get('field_due_date')->value);

    $public_reason = NULL;
    $this->container->get('event_dispatcher')->addListener(WorkflowTransitionEvent::TRANSITION, static function (WorkflowTransitionEvent $transition) use (&$public_reason): void {
      $public_reason = PublicRejectionReason::get($transition->getApplication());
    });
    $response = $this->write($current, $writer, 'transitions', [
      'expectedVersion' => $this->version($current),
      'targetStatusId' => $statuses['abgelehnt']->uuid(),
      'note' => 'Interne Notiz',
      'publicRejectionReason' => "<b>Fiktive Begründung</b>\n für die Entscheidung.",
    ]);
    $rejected = $this->assertSaved($current, $writer, $response, 'status_changed', 'Interne Notiz');
    $this->assertSame('abgelehnt', $rejected->getWorkflowStatus());
    $this->assertSame('Fiktive Begründung für die Entscheidung.', $public_reason);
    $this->assertStringNotContainsString($public_reason, (string) $rejected->getRevisionLogMessage());

    $legacy = $this->request(Request::create('/api/admin/applications/' . $rejected->id() . '/status-rollback-target'), $writer);
    $workflow = $this->request(Request::create($this->url((string) $rejected->uuid(), 'workflow')), $writer);
    foreach ([$legacy, $workflow] as $preview_response) {
      $this->assertSame(200, $preview_response->getStatusCode(), (string) $preview_response->getContent());
      $this->assertStringNotContainsString($public_reason, (string) $preview_response->getContent());
      $this->assertStringNotContainsString('Interne Notiz', (string) $preview_response->getContent());
    }
    $legacy_data = json_decode((string) $legacy->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    $workflow_data = json_decode((string) $workflow->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertTrue($legacy_data['available']);
    $this->assertSame($statuses['in_bearbeitung']->uuid(), $legacy_data['targetStatus']['id']);
    $this->assertSame($legacy_data['targetStatus']['id'], $workflow_data['rollbackTarget']['id']);
    $this->assertSame([
      'unavailableReason' => NULL,
      'excludedStatus' => NULL,
      'currentStatusRevision' => [
        'created' => $legacy_data['currentStatusRevision']['created'],
        'authorName' => $legacy_data['currentStatusRevision']['authorName'],
        'authorSystem' => FALSE,
      ],
    ], $workflow_data['rollbackPreview']);
  }

  /**
   * Rollback restores past attributes but preserves the current deadline.
   */
  public function testRollbackEligibilityAndRevision(): void {
    [$application, $statuses] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $response = $this->write($application, $writer, 'status-rollback', ['expectedVersion' => $this->version($application)]);
    $this->assertError(409, 'workflow.rollback_unavailable', $response);

    $this->setWorkflowCaseStatus($application, $statuses['nachforderung_offen']);
    $this->setWorkflowCaseStatus($application, $statuses['in_bearbeitung']);
    $response = $this->write($application, $writer, 'status-rollback', ['expectedVersion' => $this->version($application)]);
    $this->assertError(422, 'workflow.rollback_target_not_in_workflow', $response);

    $application->set('field_workflow_attributes', '{"submissionLocale":"de","prior":"Fiktiv"}');
    $this->setWorkflowCaseStatus($application, $statuses['eingegangen']);
    $response = $this->write($application, $writer, 'transitions', [
      'expectedVersion' => $this->version($application),
      'targetStatusId' => $statuses['in_bearbeitung']->uuid(),
    ]);
    $current = $this->assertSaved($application, $writer, $response, 'status_changed', '');
    $rollback = $this->write($current, $writer, 'status-rollback', [
      'expectedVersion' => $this->version($current),
      'note' => 'Fiktive Rücknahme',
    ]);
    $restored = $this->assertSaved($current, $writer, $rollback, 'status_reset', 'Fiktive Rücknahme');
    $this->assertSame('eingegangen', $restored->getWorkflowStatus());
    $this->assertSame(['submissionLocale' => 'de', 'prior' => 'Fiktiv'], json_decode($restored->get('field_workflow_attributes')->value, TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertSame($current->get('field_due_date')->value, $restored->get('field_due_date')->value);
  }

  /**
   * Corrections require review and reject targets that decide the case.
   */
  public function testCorrectionEligibilityAndRevision(): void {
    [$application, $statuses] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $payload = [
      'expectedVersion' => $this->version($application),
      'targetStatusId' => $statuses['in_bearbeitung']->uuid(),
    ];
    $this->assertError(409, 'workflow.not_in_review', $this->write($application, $writer, 'status-correction', $payload));

    $this->setWorkflowCaseStatus($application, $statuses['nachforderung_offen']);
    $payload['expectedVersion'] = $this->version($application);
    $decision = ['targetStatusId' => $statuses['abgelehnt']->uuid()] + $payload;
    $this->assertError(422, 'workflow.transition_invalid', $this->write($application, $writer, 'status-correction', $decision));
    $response = $this->write($application, $writer, 'status-correction', $payload + ['note' => 'Fiktive Reparatur']);
    $current = $this->assertSaved($application, $writer, $response, 'status_reset', 'Fiktive Reparatur');
    $this->assertSame('in_bearbeitung', $current->getWorkflowStatus());
    $this->assertSame('{"submissionLocale":"de"}', $current->get('field_workflow_attributes')->value);
  }

  /**
   * Deadline writes take only real calendar dates and null.
   */
  public function testDeadlineValidationAndRevisions(): void {
    [$application] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $payload = ['expectedVersion' => $this->version($application)];
    foreach ([
      [],
      ['dueDate' => ''],
      ['dueDate' => '2027-02-29'],
      ['dueDate' => '2028-02-29T00:00:00Z'],
      ['dueDate' => ' 2028-02-29'],
      ['dueDate' => 20280229],
      ['dueDate' => NULL, 'note' => 'Nur im Altvertrag'],
    ] as $bad) {
      $this->assertError(400, 'request.invalid', $this->write($application, $writer, 'deadline', $payload + $bad));
    }
    foreach (['2028-02-29', NULL] as $date) {
      $response = $this->write($application, $writer, 'deadline', [
        'expectedVersion' => $this->version($application),
        'dueDate' => $date,
      ]);
      $application = $this->assertSaved($application, $writer, $response, 'due_date_changed', '');
      $this->assertSame($date, $application->get('field_due_date')->value);
    }
  }

  /**
   * Revoking a cached jurisdiction admin role blocks a waiting write.
   */
  public function testRoleRevokedWhileWaitingForCase(): void {
    [$application] = $this->createWorkflowCase();
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $writer = $this->createStaffAccount($jurisdiction, self::WRITER_PERMISSIONS, ['jur-admin']);
    $membership = $jurisdiction->getMember($writer)->getGroupRelationship();
    $this->whileWaitingForWriteLease($application, function () use ($membership): void {
      // A different request cannot clear this request's warmed entity caches.
      $database = $this->container->get('database');
      $this->assertSame(1, $database->delete('group_relationship__group_roles')
        ->condition('entity_id', $membership->id())->execute());
    });

    $response = $this->write($application, $writer, 'deadline', [
      'dueDate' => '2030-04-03',
      'expectedVersion' => $this->version($application),
    ]);
    $this->assertError(403, 'workspace.forbidden', $response);
    $this->assertSame($application->getRevisionId(), $this->reload($application)->getRevisionId());
  }

  /**
   * Direct office membership cannot authorize a write via the old workspace.
   */
  public function testOfficeMovedWhileWaitingForCase(): void {
    [$application] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $new_jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Other Test District',
      'field_slug' => 'other-test-district',
    ]);
    $this->whileWaitingForWriteLease($application, function () use ($new_jurisdiction): void {
      $database = $this->container->get('database');
      $this->assertSame(1, $database->update('group__field_jurisdiction')
        ->fields(['field_jurisdiction_target_id' => $new_jurisdiction->id()])
        ->condition('entity_id', $this->organisation->id())->execute());
    });

    $response = $this->write($application, $writer, 'deadline', [
      'dueDate' => '2030-04-03',
      'expectedVersion' => $this->version($application),
    ]);
    $this->assertError(404, 'workspace.not_found', $response);
    $this->assertSame($application->getRevisionId(), $this->reload($application)->getRevisionId());
  }

  /**
   * Delegation outside the selected office hides the case before conflict.
   */
  public function testDelegatedCaseIsHiddenBeforeVersionConflict(): void {
    [$application] = $this->createWorkflowCase();
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $writer = $this->createStaffAccount($jurisdiction, self::WRITER_PERMISSIONS, ['jur-admin']);
    $other_office = $this->createGroup([
      'type' => 'org',
      'label' => 'Other Test Office',
      'field_slug' => 'other-test-office',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $delegated_revision = NULL;
    $this->whileWaitingForWriteLease($application, function () use ($application, $other_office, &$delegated_revision): void {
      $delegated = $this->reload($application);
      $delegated->set('field_organisation', $other_office->id());
      $delegated->set('field_group', $other_office->id());
      $delegated->save();
      $delegated_revision = $delegated->getRevisionId();
    });

    $response = $this->write($application, $writer, 'deadline', [
      'dueDate' => '2030-04-03',
      'expectedVersion' => $this->version($application),
    ]);
    $this->assertError(404, 'application.not_found', $response);
    $this->assertNotSame($application->getRevisionId(), $delegated_revision);
    $this->assertSame($delegated_revision, $this->reload($application)->getRevisionId());
  }

  /**
   * A locking read sees delegation even if the transaction snapshot does not.
   */
  public function testDelegatedCaseIsHiddenWithStaleTransactionSnapshot(): void {
    $database = $this->container->get('database');
    if ($database->databaseType() !== 'mysql') {
      $this->markTestSkipped('Requires InnoDB locking reads under REPEATABLE READ.');
    }
    [$application] = $this->createWorkflowCase();
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $writer = $this->createStaffAccount($jurisdiction, self::WRITER_PERMISSIONS, ['jur-admin']);
    $other_office = $this->createGroup([
      'type' => 'org',
      'label' => 'Other Test Office',
      'field_slug' => 'other-test-office',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $isolation = $database->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")->fetchField(1);
    $database->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    Database::addConnectionInfo('staff_delegate', 'default', Database::getConnectionInfo()['default']);
    $outer = $database->startTransaction();
    try {
      // Establish the reader's snapshot before the other session commits.
      $version = $this->version($this->reload($application));
      $other = Database::getConnection('default', 'staff_delegate');
      $delegation = $other->startTransaction();
      $fields = [
        'field_organisation' => $other_office->id(),
        'field_group' => $other_office->id(),
        'changed' => $application->getChangedTime() + 1,
      ];
      $other->update('application')->fields($fields)->condition('id', $application->id())->execute();
      $other->update('application_revision')->fields($fields)
        ->condition('revision_id', $application->getRevisionId())->execute();
      $delegation->commitOrRelease();

      $this->assertSame($version, $this->version($this->reload($application)));
      $response = $this->write($application, $writer, 'deadline', [
        'dueDate' => '2030-04-03',
        'expectedVersion' => $version,
      ]);
      $this->assertError(404, 'application.not_found', $response);
    }
    finally {
      $outer->rollBack();
      unset($outer);
      Database::removeConnection('staff_delegate');
      $database->query('SET SESSION TRANSACTION ISOLATION LEVEL ' . str_replace('-', ' ', $isolation));
    }
    $current = $this->reload($application);
    $this->assertSame((int) $other_office->id(), (int) $current->get('field_organisation')->target_id);
    $this->assertSame($application->getRevisionId(), $current->getRevisionId());
    $this->assertTrue($current->get('field_due_date')->isEmpty());
  }

  /**
   * A v1 deadline committed before legacy takes its lease defeats that write.
   */
  public function testLegacyDeadlineCannotOverwriteVersionedDeadline(): void {
    [$application] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $version = $this->version($application);
    $revision_query = $this->entityTypeManager()->getStorage('application')->getQuery()->accessCheck(FALSE)
      ->allRevisions()->condition('id', $application->id());
    $revision_count = count($revision_query->execute());
    $case_lease = Application::deletionLockName((int) $application->id());
    $backend = new DatabaseLockBackend($this->container->get('database'));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('release')->willReturnCallback($backend->release(...));
    $winner = NULL;
    $attempted = FALSE;
    $lock->method('acquire')->willReturnCallback(function (string $name, float $timeout) use ($backend, $case_lease, $application, $version, &$attempted, &$winner): bool {
      if ($name === $case_lease && !$attempted) {
        $attempted = TRUE;
        $request = Request::create($this->url((string) $application->uuid(), 'deadline'), 'PUT', content: json_encode([
          'dueDate' => '2030-04-03',
          'expectedVersion' => $version,
        ], JSON_THROW_ON_ERROR));
        $winner = StaffApplicationWorkflowController::create($this->container)->mutate((string) $application->uuid(), $request, 'deadline');
      }
      return $backend->acquire($name, $timeout);
    });
    $this->useCaseLockBackend($lock);

    $request = Request::create('/api/admin/applications/' . $application->id() . '/deadline?_format=json', 'PATCH', server: [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT' => 'application/json',
      'REQUEST_TIME' => $application->getChangedTime(),
    ], content: json_encode([
      'due_date' => '2030-04-04',
      'expected_changed' => $application->getChangedTime(),
    ], JSON_THROW_ON_ERROR));
    $loser = $this->request($request, $writer, TRUE);
    $this->assertInstanceOf(Response::class, $winner);
    $saved = $this->assertSaved($application, $writer, $winner, 'due_date_changed', '');
    $this->assertSame(409, $loser->getStatusCode(), (string) $loser->getContent());
    $this->assertSame('{"message":"Application changed since it was loaded."}', $loser->getContent());
    $this->assertSame($application->getChangedTime(), $saved->getChangedTime());
    $this->assertSame('2030-04-03', $saved->get('field_due_date')->value);
    $this->assertCount($revision_count + 1, $revision_query->execute());
    $this->assertTrue($backend->lockMayBeAvailable($case_lease));
  }

  /**
   * The versioned write lease is released even if case lease cleanup fails.
   */
  public function testWriteLeaseReleasedWhenCaseReleaseThrows(): void {
    [$application] = $this->createWorkflowCase();
    $backend = new DatabaseLockBackend($this->container->get('database'));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback($backend->acquire(...));
    $case_lease = Application::deletionLockName((int) $application->id());
    $write_lease = 'beantragt_application.versioned_write.' . $application->uuid();
    $failure = new \RuntimeException('Case lease release failed.');
    $lock->expects($this->exactly(2))->method('release')->willReturnCallback(static function (string $name) use ($backend, $case_lease, $failure): void {
      if ($name === $case_lease) {
        throw $failure;
      }
      $backend->release($name);
    });
    $this->useCaseLockBackend($lock);

    try {
      $this->container->get('beantragt_application.staff_application_version')->save(
        $application,
        str_repeat('a', 43),
        static fn () => self::fail('A stale version cannot mutate the case.'),
        serialize: TRUE,
      );
      $this->fail('Expected the case lease release to throw.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame($failure, $exception);
      $this->assertFalse($backend->lockMayBeAvailable($case_lease));
      $this->assertTrue($backend->lockMayBeAvailable($write_lease));
    }
    finally {
      $backend->release($case_lease);
      $backend->release($write_lease);
    }
  }

  /**
   * A failed deferred release cannot interrupt the remaining callbacks.
   */
  public function testWriteLeaseReleasedWhenDeferredCaseReleaseThrows(): void {
    [$application] = $this->createWorkflowCase();
    $database = $this->container->get('database');
    $backend = new DatabaseLockBackend($database);
    $case_lease = Application::deletionLockName((int) $application->id());
    $write_lease = 'beantragt_application.versioned_write.' . $application->uuid();
    // Create the semaphore table before the outer transaction starts.
    $this->assertTrue($backend->acquire($case_lease));
    $backend->release($case_lease);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback($backend->acquire(...));
    $lock->expects($this->exactly(2))->method('release')->willReturnCallback(static function (string $name) use ($backend, $case_lease): void {
      if ($name === $case_lease) {
        throw new \RuntimeException('Case lease release failed.');
      }
      $backend->release($name);
    });
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->with(
      'Deferred application lock release failed ({type}).',
      ['type' => \RuntimeException::class],
    );
    $mutation_lock = new ApplicationDependentMutationLock($this->entityTypeManager(), $lock, $database, $logger);
    $this->container->set('beantragt_application.dependent_mutation_lock', $mutation_lock);
    $this->container->set('beantragt_application.staff_application_version', new StaffApplicationVersion($mutation_lock, $database));
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);

    $outer = $database->startTransaction();
    try {
      $response = $this->write($application, $writer, 'deadline', [
        'dueDate' => '2030-04-03',
        'expectedVersion' => $this->version($application),
      ]);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $this->assertFalse($backend->lockMayBeAvailable($case_lease));
      $this->assertFalse($backend->lockMayBeAvailable($write_lease));

      $outer->commitOrRelease();
      unset($outer);
      $this->assertFalse($backend->lockMayBeAvailable($case_lease));
      $this->assertTrue($backend->lockMayBeAvailable($write_lease));
    }
    finally {
      unset($outer);
      $backend->release($case_lease);
      $backend->release($write_lease);
    }
  }

  /**
   * Interleaves another request's committed change at the write-lease wait.
   */
  private function whileWaitingForWriteLease(ApplicationInterface $application, callable $change): void {
    $backend = new DatabaseLockBackend($this->container->get('database'));
    $lease = 'beantragt_application.versioned_write.' . $application->uuid();
    $other_owner = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other_owner->acquire($lease));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback($backend->acquire(...));
    $lock->method('release')->willReturnCallback($backend->release(...));
    $lock->expects($this->once())->method('wait')->with($lease)->willReturnCallback(static function () use ($change, $other_owner, $lease): bool {
      try {
        $change();
      }
      finally {
        $other_owner->release($lease);
      }
      return TRUE;
    });
    $this->useCaseLockBackend($lock);
  }

  /**
   * Two simultaneous HTTP writes on independent DB sessions use a token once.
   */
  public function testConcurrentTransitionsUseOneVersionOnce(): void {
    $database = $this->container->get('database');
    if ($database->databaseType() !== 'mysql' || !function_exists('pcntl_fork')) {
      $this->markTestSkipped('Requires InnoDB row locks and independent PHP processes.');
    }
    [$application, $statuses] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: self::WRITER_PERMISSIONS);
    $payload = [
      'expectedVersion' => $this->version($application),
      'targetStatusId' => $statuses['in_bearbeitung']->uuid(),
    ];
    $revision_query = $this->entityTypeManager()->getStorage('application')->getQuery()->accessCheck(FALSE)
      ->allRevisions()->condition('id', $application->id());
    $revision_count = count($revision_query->execute());
    $backend = $this->useDatabaseCaseLock();
    // Create the semaphore table before either worker starts a transaction.
    $this->assertTrue($backend->acquire('staff.workflow.test'));
    $backend->release('staff.workflow.test');

    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $this->assertIsArray($sockets);
    [$parent, $child] = $sockets;
    stream_set_timeout($parent, 10);
    stream_set_timeout($child, 10);
    $pid = pcntl_fork();
    $this->assertNotSame(-1, $pid);
    if ($pid === 0) {
      fclose($parent);
      $this->runWinningTransition($child, $application, $writer, $payload);
    }

    fclose($child);
    try {
      // The winner owns both leases and the row when the loser tries to
      // acquire the write lease on the parent's connection.
      $ready = fgets($parent);
      $this->assertSame("locked\n", $ready, 'First request failed before reaching the barrier: ' . $ready);
      $write_lease = 'beantragt_application.versioned_write.' . $application->uuid();
      $signalled = FALSE;
      $database->enableEvents([StatementExecutionStartEvent::class, StatementExecutionFailureEvent::class]);
      $this->container->get('event_dispatcher')->addListener(StatementExecutionFailureEvent::class, static function (StatementExecutionFailureEvent $event) use ($parent, $write_lease, &$signalled): void {
        if (!$signalled && in_array($write_lease, $event->args, TRUE)) {
          $signalled = TRUE;
          fwrite($parent, "waiting\n");
        }
      });
      $loser = $this->write($application, $writer, 'transitions', $payload);
      $result = json_decode((string) fgets($parent), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertArrayNotHasKey('exception', $result, $result['exception'] ?? '');
      $winner = new Response($result['body'], $result['status'], ['Cache-Control' => $result['cacheControl']]);
      $this->assertSame([200, 409], [$winner->getStatusCode(), $loser->getStatusCode()], $result['body'] . "\n" . $loser->getContent());
      $this->assertError(409, 'application.version_conflict', $loser);
      $this->assertSaved($application, $writer, $winner, 'status_changed', '');
      $this->assertCount($revision_count + 1, $revision_query->execute());
      $this->assertTrue($backend->lockMayBeAvailable($write_lease));
    }
    finally {
      fclose($parent);
      pcntl_waitpid($pid, $status);
    }
  }

  /**
   * Runs the winner through a new kernel with its own database connection.
   *
   * @param resource $socket
   *   Synchronizes the requests while the winner is holding the write lease.
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The case for both requests.
   * @param \Drupal\user\UserInterface $writer
   *   The staff account for the requests.
   * @param array<string, string> $payload
   *   The status UUID and shared version.
   */
  private function runWinningTransition($socket, ApplicationInterface $application, UserInterface $writer, array $payload): never {
    try {
      // Keep the inherited connection alive but unused, so the child does
      // not close the parent's connection when booting a new kernel.
      $inherited_database = $this->container->get('database');
      $options = Database::getConnectionInfo()['default'];
      Database::renameConnection('default', 'staff_workflow_inherited');
      Database::addConnectionInfo('default', 'default', $options);
      $modules = $this->container->get('module_handler')->getModuleList();
      $kernel = new DrupalKernel('testing', $this->classLoader, FALSE);
      $kernel->setSitePath($this->siteDirectory);
      $kernel->updateModules($modules, $modules);
      $kernel->boot();
      $this->container = $kernel->getContainer();
      $database = $this->container->get('database');
      $this->assertNotSame($inherited_database, $database);
      // GroupTestTrait caches the manager whose storage uses the parent PDO.
      unset($this->entityTypeManager);
      $this->assertSame($this->container->get('entity_type.manager'), $this->entityTypeManager(), 'The child must reload cases through its own kernel.');
      $this->useDatabaseCaseLock();

      $database->enableEvents([StatementExecutionStartEvent::class, StatementExecutionEndEvent::class]);
      $signalled = FALSE;
      $this->container->get('event_dispatcher')->addListener(StatementExecutionEndEvent::class, static function (StatementExecutionEndEvent $event) use ($socket, &$signalled): void {
        if (!$signalled && str_ends_with($event->queryString, 'FOR UPDATE')) {
          $signalled = TRUE;
          fwrite($socket, "locked\n");
          if (fgets($socket) !== "waiting\n") {
            throw new \RuntimeException('The second request did not contend for the write lease.');
          }
        }
      });
      $response = $this->write($application, $writer, 'transitions', $payload);
      $result = [
        'body' => $response->getContent(),
        'status' => $response->getStatusCode(),
        'cacheControl' => $response->headers->get('Cache-Control'),
      ];
    }
    catch (\Throwable $exception) {
      $result = ['exception' => $exception::class . ': ' . $exception->getMessage()];
    }
    fwrite($socket, json_encode($result, JSON_THROW_ON_ERROR) . "\n");
    fclose($socket);
    // The parent owns PHPUnit and kernel teardown, including the test DB.
    posix_kill(getmypid(), SIGKILL);
    exit(1);
  }

  /**
   * Uses a database case lease instead of the kernel test's null lock backend.
   */
  private function useDatabaseCaseLock(): DatabaseLockBackend {
    $backend = new DatabaseLockBackend($this->container->get('database'));
    $this->useCaseLockBackend($backend);
    return $backend;
  }

  /**
   * Installs the same case lease backend for both legacy and v1 mutations.
   */
  private function useCaseLockBackend(LockBackendInterface $backend): void {
    $database = $this->container->get('database');
    $mutation_lock = new ApplicationDependentMutationLock($this->entityTypeManager(), $backend, $database);
    $this->container->set('beantragt_application.dependent_mutation_lock', $mutation_lock);
    $this->container->set('beantragt_application.staff_application_version', new StaffApplicationVersion($mutation_lock, $database));
  }

  /**
   * Makes a JSON write as the supplied staff user.
   */
  private function write(ApplicationInterface $application, UserInterface $writer, string $path, array $payload): Response {
    $request = Request::create($this->url((string) $application->uuid(), $path), $path === 'deadline' ? 'PUT' : 'POST', server: [
      'CONTENT_TYPE' => 'application/json; charset=UTF-8',
      'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode((object) $payload, JSON_THROW_ON_ERROR));
    return $this->request($request, $writer, TRUE);
  }

  /**
   * Checks the exact response and the new persisted revision.
   */
  private function assertSaved(ApplicationInterface $before, UserInterface $writer, Response $response, string $event, string $note): ApplicationInterface {
    $body = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode(), $body);
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $current = $this->reload($before);
    $this->assertNotSame($before->getRevisionId(), $current->getRevisionId());
    $this->assertSame((int) $writer->id(), (int) $current->getRevisionUserId());
    $log = RevisionLog::decode((string) $current->getRevisionLogMessage());
    $this->assertContains($event, $log['events']);
    $this->assertSame($note, $log['message']);
    $this->assertSame([
      'data' => ['id' => $before->uuid()],
      'meta' => ['apiVersion' => '1.0', 'resource' => 'staffApplication', 'version' => $this->version($current)],
    ], json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR));
    return $current;
  }

  /**
   * Checks a staff error and the private response headers.
   */
  private function assertError(int $status, string $code, Response $response): void {
    $body = (string) $response->getContent();
    $this->assertSame($status, $response->getStatusCode(), "$code: $body");
    $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($code, $payload['error']['code']);
    $this->assertSame(['apiVersion' => '1.0'], $payload['meta']);
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertFalse($response->headers->has('WWW-Authenticate'));
  }

  /**
   * Builds a casework URL in the test workspace.
   */
  private function url(string $uuid, string $path, bool $select_office = TRUE): string {
    return "/api/v1/staff/applications/$uuid/$path?jurisdiction=staff-api-city"
      . ($select_office ? '&organisation=staff-api-office' : '');
  }

  /**
   * Reads the persisted application with its new revision.
   */
  private function reload(ApplicationInterface $application): ApplicationInterface {
    // Kernel cache bins are process-local and the winning process cannot
    // invalidate the parent's persistent entity cache.
    $storage = $this->entityTypeManager()->getStorage('application');
    $storage->resetCache([$application->id()]);
    $current = $storage->load($application->id());
    $this->assertInstanceOf(ApplicationInterface::class, $current);
    return $current;
  }

  /**
   * Issues the case version used for mutation tests.
   */
  private function version(ApplicationInterface $application): string {
    return $this->container->get('beantragt_application.staff_application_version')->issue($application);
  }

}
