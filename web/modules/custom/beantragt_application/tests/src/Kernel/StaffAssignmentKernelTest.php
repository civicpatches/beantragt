<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Entity\Application;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises staff assignment and delegation through both API contracts.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffAssignmentKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_comment', 'beantragt_workflow', 'beantragt_notification', 'language'];

  /**
   * Lists eligible targets, persists distinct assignments and clears them.
   */
  public function testAssignmentCandidatesAndWrites(): void {
    [$application, $staff, $destination] = $this->fixture(mock_mailer: FALSE);
    $this->config('beantragt_notification.settings')->set('enabled_templates.assignment_alert', FALSE)->save();
    $recipient = $this->createStaffAccount();
    $outsider = $this->createStaffAccount($destination);
    $team = $this->createGroup([
      'type' => 'org',
      'label' => 'Team Musterstadt',
      'field_slug' => 'team-musterstadt',
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
      'field_parent_org' => $this->organisation->id(),
    ]);
    $candidates = $this->send($this->uri($application, 'assignees'), 'GET', $staff, 200);
    $this->assertSame(['apiVersion' => '1.0', 'resource' => 'staffApplicationAssignees'], $candidates['meta']);
    $this->assertContains(['id' => $recipient->uuid(), 'name' => $recipient->getDisplayName()], $candidates['data']['assignees']);
    $this->assertNotContains($outsider->uuid(), array_column($candidates['data']['assignees'], 'id'));
    $this->assertContains([
      'id' => $team->uuid(),
      'label' => 'Team Musterstadt',
      'slug' => 'team-musterstadt',
      'parentOrgId' => $this->organisation->uuid(),
    ], $candidates['data']['teams']);
    $this->assertNotContains($destination->uuid(), array_column($candidates['data']['teams'], 'id'));

    $path = $this->uri($application, 'assignment');
    $payload = [
      'expectedVersion' => $this->version($application),
      'assigneeId' => $recipient->uuid(),
      'teamId' => $team->uuid(),
    ];
    $this->assertSame('request.invalid', $this->send($path, 'PUT', $staff, 400, $payload)['error']['code']);
    $both_targets = array_diff_key($payload, ['expectedVersion' => TRUE]);
    $this->assertSame('request.invalid', $this->send($path, 'PUT', $staff, 400, $both_targets)['error']['code']);
    $invalid_error = [
      'code' => 'assignment.invalid',
      'message' => 'The requested change is invalid for this application.',
    ];
    $missing = '10000000-0000-4000-8000-000000000001';
    foreach ([
      ['assigneeId' => $outsider->uuid(), 'teamId' => NULL],
      ['assigneeId' => $missing, 'teamId' => NULL],
      ['assigneeId' => NULL, 'teamId' => $destination->uuid()],
      ['assigneeId' => NULL, 'teamId' => $missing],
    ] as $targets) {
      $this->assertSame($invalid_error, $this->send($path, 'PUT', $staff, 422, $targets + $payload)['error']);
    }

    $payload['teamId'] = NULL;
    $assigned = $this->send($path, 'PUT', $staff, 200, $payload + [
      'note' => "<b>\u{00A0}Bitte prüfen.\u{2003}</b>",
    ], login: 'passwordless');
    $stored = $this->reload($application);
    $this->assertSame((int) $recipient->id(), (int) $stored->get('field_assigned_to')->target_id);
    $revision = RevisionLog::decode($stored->getRevisionLogMessage());
    $this->assertContains('assignment_changed', $revision['events']);
    $this->assertSame('code', $revision['authenticationMethod']);
    $this->assertSame([
      'id' => $application->uuid(),
      'notifications' => [
        ['key' => 'assignment_alert', 'recipient_kind' => 'person', 'status' => 'skipped_disabled'],
      ],
    ], $assigned['data']);
    $this->assertSame($this->version($stored), $assigned['meta']['version']);
    $this->assertSame('application.version_conflict', $this->send($path, 'PUT', $staff, 409, $payload)['error']['code']);

    $team_assignment = $this->send($path, 'PUT', $staff, 200, [
      'expectedVersion' => $assigned['meta']['version'],
      'assigneeId' => NULL,
      'teamId' => $team->uuid(),
    ]);
    $stored = $this->reload($application);
    $this->assertSame((int) $team->id(), (int) $stored->get('field_assigned_team')->target_id);
    $this->assertTrue($stored->get('field_assigned_to')->isEmpty());

    $this->send($path, 'PUT', $staff, 200, [
      'expectedVersion' => $team_assignment['meta']['version'],
      'assigneeId' => NULL,
      'teamId' => NULL,
      'note' => 'Beim Lösen nicht speichern.',
    ]);
    $this->assertTrue($this->reload($application)->get('field_assigned_team')->isEmpty());
    $comments = $this->entityTypeManager()->getStorage('application_comment')->loadByProperties(['field_application' => $application->id()]);
    $this->assertCount(1, $comments);
    $this->assertSame('internal', reset($comments)->getVisibility());
    $this->assertStringContainsString('Note: Bitte prüfen.', reset($comments)->getBody());
    $this->assertStringNotContainsString("\u{2003}", reset($comments)->getBody());

    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $jurisdiction->set('field_jur_config', '{"delegation":{"personalAssignment":false}}')->save();
    $candidates = $this->send($this->uri($application, 'assignees'), 'GET', $staff, 200);
    $this->assertSame([], $candidates['data']['assignees']);
    $this->assertFalse($candidates['data']['personalAssignmentEnabled']);
    $payload['expectedVersion'] = $this->version($this->reload($application));
    $this->assertSame('assignment.invalid', $this->send($path, 'PUT', $staff, 422, $payload)['error']['code']);
  }

  /**
   * Projects the legacy picker, including action flags and target hierarchy.
   */
  public function testPickerMatchesLegacyAccessAndEligibility(): void {
    [$application, , $destination] = $this->fixture();
    $viewer = $this->createStaffAccount(permissions: [
      'view published application entities',
      'view workflow assignments',
    ]);
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $jurisdiction->set('field_jur_config', '{"delegation":{"noteRequired":true}}')->save();
    $jur_admin = $this->createStaffAccount($jurisdiction, group_roles: ['jur-admin']);
    $target = $this->createGroup([
      'type' => 'org',
      'label' => 'Team Musterstadt',
      'field_slug' => 'team-musterstadt',
      'field_jurisdiction' => $jurisdiction->id(),
      'field_parent_org' => $destination->id(),
    ]);
    $application->set('field_assigned_to', $jur_admin->id())->save();
    $legacy_uri = '/api/admin/applications/' . $application->id() . '/assignees?_format=json';
    $uri = $this->uri($application, 'assignees');
    $legacy = $this->send($legacy_uri, 'GET', $viewer, 200);
    $picker = $this->send($uri, 'GET', $viewer, 200)['data'];
    $this->assertSame(
      array_map(static fn(array $option): array => ['id' => $option['id'], 'name' => $option['label']], $legacy['candidates']),
      $picker['assignees'],
    );
    $this->assertContains($jur_admin->uuid(), array_column($picker['assignees'], 'id'));
    foreach (['teams' => 'teams', 'delegationTargets' => 'delegation_targets'] as $v1 => $legacy_key) {
      $this->assertSame(array_map(static fn(array $option): array => [
        'id' => $option['id'] ?? $option['uuid'],
        'label' => $option['label'],
        'slug' => $option['slug'],
        'parentOrgId' => $option['parent_org_uuid'],
      ], $legacy[$legacy_key]), $picker[$v1]);
    }
    $this->assertContains([
      'id' => $target->uuid(),
      'label' => 'Team Musterstadt',
      'slug' => 'team-musterstadt',
      'parentOrgId' => $destination->uuid(),
    ], $picker['delegationTargets']);
    $this->assertNotContains($this->organisation->uuid(), array_column($picker['delegationTargets'], 'id'));
    $this->assertSame($legacy['current'], $picker['current']);
    $this->assertSame(['label' => $legacy['responsibility']['label']], $picker['responsibility']);
    $this->assertSame($legacy['note_required'], $picker['noteRequired']);
    $this->assertTrue($picker['noteRequired']);
    $this->assertSame($legacy['personal_assignment_enabled'], $picker['personalAssignmentEnabled']);
    $this->assertSame($legacy['can_assign'], $picker['canAssign']);
    $this->assertSame($legacy['can_delegate'], $picker['canDelegate']);
    $this->assertFalse($picker['canAssign']);
    $this->assertFalse($picker['canDelegate']);

    $outsider = $this->createStaffAccount($destination);
    $application->set('field_assigned_to', $outsider->id())->save();
    $this->assertSame(
      ['type' => 'user', 'id' => NULL, 'label' => '', 'outOfScope' => TRUE],
      $this->send($uri, 'GET', $viewer, 200)['data']['current'],
    );
    $this->assertSame('__out_of_scope__', $this->send($legacy_uri, 'GET', $viewer, 200)['current']['id']);
  }

  /**
   * Returns the shared notification outcome for a successful delegation.
   */
  public function testDelegationReturnsNotificationReceipt(): void {
    [$application, $staff, $destination] = $this->fixture(mock_mailer: FALSE);
    $this->config('beantragt_notification.settings')->set('enabled_templates.delegation_alert', FALSE)->save();
    $response = $this->send($this->uri($application, 'delegation'), 'POST', $staff, 200, [
      'expectedVersion' => $this->version($application),
      'targetOrganisationId' => $destination->uuid(),
    ]);
    $this->assertSame([
      'id' => $application->uuid(),
      'notifications' => [
        ['key' => 'delegation_alert', 'recipient_kind' => NULL, 'status' => 'skipped_disabled'],
      ],
    ], $response['data']);
  }

  /**
   * Enforces destination and note policy while returning a safe write receipt.
   */
  public function testDelegationLeavesWorkspace(): void {
    [$application, $staff, $destination] = $this->fixture();
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $jurisdiction->set('field_jur_config', '{"delegation":{"noteRequired":true}}')->save();
    $foreign_jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Fiktivhausen',
      'field_slug' => 'fiktivhausen',
    ]);
    $foreign_destination = $this->createGroup([
      'type' => 'org',
      'label' => 'Bauamt Fiktivhausen',
      'field_slug' => 'bauamt-fiktivhausen',
      'field_jurisdiction' => $foreign_jurisdiction->id(),
    ]);
    $application->set('field_assigned_team', $this->organisation->id())->save();
    $payload = ['expectedVersion' => $this->version($application), 'targetOrganisationId' => $destination->uuid()];
    $uri = $this->uri($application, 'delegation');
    $blank_note = "<b>\u{00A0}\u{2003}\u{202F}</b>";
    $this->assertSame('request.invalid', $this->send($uri, 'POST', $staff, 400, $payload + ['note' => $blank_note])['error']['code']);
    $invalid_error = [
      'code' => 'delegation.invalid',
      'message' => 'The requested change is invalid for this application.',
    ];
    $invalid_targets = [
      $foreign_destination->uuid(),
      $this->organisation->uuid(),
      $jurisdiction->uuid(),
      '10000000-0000-4000-8000-000000000001',
    ];
    foreach ($invalid_targets as $invalid) {
      $invalid_payload = ['targetOrganisationId' => $invalid] + $payload;
      $this->assertSame($invalid_error, $this->send($uri, 'POST', $staff, 422, $invalid_payload + ['note' => $blank_note])['error']);
      $this->assertSame($invalid_error, $this->send($uri, 'POST', $staff, 422, $invalid_payload + ['note' => 'Bitte übernehmen.'])['error']);
    }

    $mailer = $this->container->get('beantragt_notification.mailer');
    $mailer->expects($this->once())->method('sendStaffNotification')
      ->willThrowException(new \RuntimeException('Fictitious delivery failure.'));
    $payload['note'] = '<b>' . str_repeat("\u{00A0}", 2000) . "Bitte übernehmen.\u{202F}</b>";
    $response = $this->send($uri, 'POST', $staff, 200, $payload, login: 'sso');
    $stored = $this->reload($application);
    $this->assertSame([
      'data' => ['id' => $application->uuid(), 'notifications' => []],
      'meta' => ['apiVersion' => '1.0', 'resource' => 'staffApplication', 'version' => $this->version($stored)],
    ], $response);
    $this->assertSame((int) $destination->id(), (int) $stored->get('field_organisation')->target_id);
    $this->assertTrue($stored->get('field_assigned_team')->isEmpty());
    $revision = RevisionLog::decode($stored->getRevisionLogMessage());
    $this->assertContains('delegated', $revision['events']);
    $this->assertSame('sso', $revision['authenticationMethod']);
    $this->assertSame('Bitte übernehmen.', $revision['message']);
    $this->assertSame('application.not_found', $this->send($uri, 'POST', $staff, 404, $payload)['error']['code']);
  }

  /**
   * Confirms case access, request validation, preconditions and busy ordering.
   */
  public function testWriteErrorOrderAndSharedLock(): void {
    [$application, $staff, $destination] = $this->fixture();
    $this->organisation->get('field_jurisdiction')->entity
      ->set('field_jur_config', '{"delegation":{"noteRequired":true}}')->save();
    $database = $this->container->get('database');
    $locker = new DatabaseLockBackend($database);
    $this->useCaseLockBackend(new DatabaseLockBackend($database));
    $name = Application::deletionLockName((int) $application->id());
    foreach ([
      ['assignment', 'PUT', ['assigneeId' => NULL, 'teamId' => NULL], 'assignee', 'PATCH', []],
      [
        'delegation', 'POST', ['targetOrganisationId' => $destination->uuid()],
        'delegate', 'POST', ['target_org_uuid' => $destination->uuid(), 'note' => "\u{2003}Bitte übernehmen.\u{00A0}"],
      ],
    ] as [$route, $method, $payload, $legacy_route, $legacy_method, $legacy_payload]) {
      $uri = $this->uri($application, $route);
      $version = $this->version($application);
      $base = ['expectedVersion' => $version] + $payload;
      $this->assertSame('request.unsupported_media_type', $this->send($uri, $method, $staff, 415, $base, csrf: FALSE, type: 'text/plain')['error']['code']);
      $this->assertSame('csrf.invalid', $this->send($uri, $method, $staff, 403, $base, csrf: FALSE)['error']['code']);
      $outside = $this->uri($application, $route, 'bauamt-musterstadt');
      $this->assertSame('workspace.forbidden', $this->send($outside, $method, $staff, 403, $base + ['unknown' => TRUE])['error']['code']);
      $this->assertSame('request.invalid', $this->send($uri, $method, $staff, 400, $payload + ['unknown' => TRUE])['error']['code']);
      $this->assertSame('request.invalid', $this->send($uri, $method, $staff, 400, $base + ['note' => str_repeat('ä', 2001)])['error']['code']);
      $this->assertSame('application.version_required', $this->send($uri, $method, $staff, 428, $payload)['error']['code']);

      $this->assertTrue($locker->acquire($name));
      try {
        $stale = ['expectedVersion' => str_repeat('a', 43)] + $payload;
        $this->assertSame('application.version_conflict', $this->send($uri, $method, $staff, 409, $stale)['error']['code']);
        $this->assertSame('application.locked', $this->send($uri, $method, $staff, 423, $base)['error']['code']);
        $legacy_uri = '/api/admin/applications/' . $application->id() . '/' . $legacy_route . '?_format=json';
        $legacy_body = $legacy_payload + [
          'expected_changed' => $application->getChangedTime(),
          'expected_revision_id' => $application->getRevisionId(),
        ];
        $invalid_bodies = $legacy_route === 'delegate'
          ? [
            [['target_org_uuid' => 1, 'note' => TRUE], 'Target organisation is required.'],
            [['note' => TRUE], 'Delegation note must be a string.'],
            [['note' => "<b>\u{00A0}\u{2003}</b>"], 'Delegation note is required.'],
          ]
          : [
            [['assignee_uuid' => 1, 'note' => TRUE], 'Assignee must be a user UUID or null.'],
            [['team_uuid' => 1], 'Team must be a group UUID or null.'],
            [['note' => TRUE], 'Assignment note must be a string.'],
          ];
        foreach ($invalid_bodies as [$invalid, $message]) {
          $error = $this->send($legacy_uri, $legacy_method, $staff, 400, $invalid + $legacy_body);
          $this->assertSame($message, $error['message']);
        }
        $legacy_locked = $this->send($legacy_uri, $legacy_method, $staff, 423, $legacy_body);
        $this->assertSame([
          'message' => 'Application is currently being delivered or changed. Retry saving shortly.',
          'error' => ['code' => 'application.locked'],
        ], $legacy_locked);
      }
      finally {
        $locker->release($name);
      }
      $legacy = $this->send($legacy_uri, $legacy_method, $staff, 200, $legacy_body);
      $result_field = $legacy_route === 'delegate' ? 'target_org' : 'assignee';
      $this->assertSame(['success', 'revision_id', $result_field, 'notifications'], array_keys($legacy));
      $application = $this->reload($application);
      $this->assertSame((int) $application->getRevisionId(), $legacy['revision_id']);
      if ($legacy_route === 'delegate') {
        $this->assertSame('Bitte übernehmen.', RevisionLog::decode($application->getRevisionLogMessage())['message']);
      }
    }
  }

  /**
   * Refuses a case moved out of scope after route binding, before its version.
   */
  public function testLockedVisibilityPrecedesVersionConflict(): void {
    [$application, $staff, $destination] = $this->fixture();
    $database = $this->container->get('database');
    $lock = $this->createMock(LockBackendInterface::class);
    $case_id = (int) $application->id();
    $case_lock = Application::deletionLockName($case_id);
    $lock->expects($this->exactly(2))->method('acquire')
      ->willReturnCallback(static function (string $name) use ($database, $case_id, $case_lock, $destination): bool {
        if ($name === $case_lock) {
          $database->update('application')->fields(['field_organisation' => $destination->id()])
            ->condition('id', $case_id)->execute();
        }
        return TRUE;
      });
    $lock->expects($this->exactly(2))->method('release');
    $this->useCaseLockBackend($lock);

    $result = $this->send($this->uri($application, 'assignment'), 'PUT', $staff, 404, [
      'expectedVersion' => str_repeat('a', 43),
      'assigneeId' => NULL,
      'teamId' => NULL,
    ]);
    $this->assertSame('application.not_found', $result['error']['code']);
  }

  /**
   * Rechecks delegation's case update access before exposing a conflict.
   */
  public function testLockedDelegationAccessPrecedesVersionConflict(): void {
    [$application, , $destination] = $this->fixture();
    $staff = $this->createStaffAccount(permissions: [
      'view published application entities',
      'delegate applications',
      'edit own application entities',
    ]);
    $application->setOwner($staff)->save();
    $database = $this->container->get('database');
    $lock = $this->createMock(LockBackendInterface::class);
    $case_id = (int) $application->id();
    $case_lock = Application::deletionLockName($case_id);
    $lock->expects($this->exactly(2))->method('acquire')
      ->willReturnCallback(static function (string $name) use ($database, $case_id, $case_lock): bool {
        if ($name === $case_lock) {
          $database->update('application')->fields(['uid' => 0])
            ->condition('id', $case_id)->execute();
        }
        return TRUE;
      });
    $lock->expects($this->exactly(2))->method('release');
    $this->useCaseLockBackend($lock);

    $result = $this->send($this->uri($application, 'delegation'), 'POST', $staff, 403, [
      'expectedVersion' => str_repeat('a', 43),
      'targetOrganisationId' => $destination->uuid(),
    ]);
    $this->assertSame('application.forbidden', $result['error']['code']);
    $stored = $this->reload($application);
    $this->assertSame(0, (int) $stored->getOwnerId());
    $this->assertSame($application->getRevisionId(), $stored->getRevisionId());
  }

  /**
   * Gives the routed writes and presave hooks the same test lease backend.
   */
  private function useCaseLockBackend(LockBackendInterface $backend): void {
    $database = $this->container->get('database');
    $mutation_lock = new ApplicationDependentMutationLock($this->entityTypeManager(), $backend, $database);
    $this->container->set('beantragt_application.dependent_mutation_lock', $mutation_lock);
    $this->container->set('beantragt_application.staff_application_version', new StaffApplicationVersion($mutation_lock, $database));
  }

  /**
   * Creates a source case and an independent destination in its jurisdiction.
   *
   * @return array{\Drupal\beantragt_application\Entity\ApplicationInterface, \Drupal\user\UserInterface, \Drupal\group\Entity\GroupInterface}
   *   The case, source staff account and destination.
   */
  private function fixture(bool $mock_mailer = TRUE): array {
    [$application] = $this->createWorkflowCase();
    $this->installEntitySchema('application_comment');
    $destination = $this->createGroup([
      'type' => 'org',
      'label' => 'Bauamt Musterstadt',
      'field_slug' => 'bauamt-musterstadt',
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
    ]);
    $this->container->get('beantragt_workflow_status.status_seeder')->seedForGroup($destination);
    if ($mock_mailer) {
      $this->container->set('beantragt_notification.mailer', $this->createMock(NotificationMailer::class));
    }
    $staff = $this->createStaffAccount(permissions: [
      'view published application entities',
      'view workflow assignments',
      'assign applications',
      'delegate applications',
      'edit any application entities',
    ]);
    return [$application, $staff, $destination];
  }

  /**
   * Builds the scoped API route URL.
   */
  private function uri(ApplicationInterface $application, string $route, string $office = 'staff-api-office'): string {
    return '/api/v1/staff/applications/' . $application->uuid() . '/' . $route . '?jurisdiction=staff-api-city&organisation=' . $office;
  }

  /**
   * Issues an opaque version for a fixture revision.
   */
  private function version(ApplicationInterface $application): string {
    return $this->container->get('beantragt_application.staff_application_version')->issue($application);
  }

  /**
   * Reloads the persisted revision after an HTTP request.
   */
  private function reload(ApplicationInterface $application): ApplicationInterface {
    $stored = $this->entityTypeManager()->getStorage('application')->loadUnchanged($application->id());
    assert($stored instanceof ApplicationInterface);
    return $stored;
  }

  /**
   * Sends a session request and returns its decoded response.
   */
  private function send(string $uri, string $method, UserInterface $staff, int $status, ?array $body = NULL, bool $csrf = TRUE, string $type = 'application/json', ?string $login = NULL): array {
    $session_values = $login === NULL ? [] : [
      "beantragt_$login.last_login" => ['uid' => $staff->id(), 'method' => $login === 'passwordless' ? 'code' : 'sso'],
    ];
    $response = $this->request(Request::create($uri, $method, server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => $type,
    ], content: $body === NULL ? NULL : json_encode($body, JSON_THROW_ON_ERROR)), $staff, $method !== 'GET' && $csrf, $session_values);
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
