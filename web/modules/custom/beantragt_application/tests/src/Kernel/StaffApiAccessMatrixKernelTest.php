<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ApplicationEventReadState;
use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_application\Service\ApplicationMessageReadState;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\beantragt_workflow\Service\SemanticStatusChanger;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks staff v1 route access against the same case for each account profile.
 */
#[Group('beantragt_application')]
final class StaffApiAccessMatrixKernelTest extends StaffApiKernelTestBase {

  use StaffMessageFilesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_comment', 'beantragt_workflow', 'beantragt_notification', 'language'];

  /**
   * Base path for staff application routes.
   */
  private const APPLICATIONS = '/api/v1/staff/applications';

  /**
   * Provides route, method, account kind, status, code and request factory.
   */
  public static function accessMatrix(): iterable {
    $detail = '/{application_uuid}';
    $submitted_form = $detail . '/submitted-form';
    $workflow = $detail . '/workflow';
    $transition_permissions = ['manage workflow transitions', 'edit any application entities'];
    $seen = $detail . '/events/message/seen';
    $seen_request = 'createSeenRequest';
    $rows = [
      ['', 'GET', 'anonymous', 401, 'auth.required'],
      ['', 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      ['', 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      ['', 'GET', 'staff_without_permission', 403, 'permission.denied'],
      ['', 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      ['', 'GET', 'staff_with_access', 200, NULL],
      ['', 'GET', 'staff_with_basic', 200, NULL],
      ['', 'GET', 'staff_with_mixed_auth', 400, 'auth.ambiguous'],

      ['/counts', 'GET', 'anonymous', 401, 'auth.required'],
      ['/counts', 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      ['/counts', 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      ['/counts', 'GET', 'staff_without_permission', 403, 'permission.denied'],
      ['/counts', 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      ['/counts', 'GET', 'staff_with_access', 200, NULL],

      ['/report', 'GET', 'anonymous', 401, 'auth.required'],
      ['/report', 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      ['/report', 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      ['/report', 'GET', 'staff_without_permission', 403, 'permission.denied'],
      ['/report', 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      ['/report', 'GET', 'staff_with_access', 200, NULL],

      [$detail, 'GET', 'anonymous', 401, 'auth.required'],
      [$detail, 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      [$detail, 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      [$detail, 'GET', 'staff_without_permission', 403, 'permission.denied'],
      [$detail, 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      [$detail, 'GET', 'staff_case_outside_workspace', 404, 'application.not_found'],
      [$detail, 'GET', 'staff_without_case_scope', 200, NULL],
      [$detail, 'GET', 'staff_with_access', 200, NULL],

      [$submitted_form, 'GET', 'anonymous', 401, 'auth.required'],
      [$submitted_form, 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      [$submitted_form, 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      [$submitted_form, 'GET', 'staff_without_permission', 403, 'permission.denied'],
      [$submitted_form, 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      [$submitted_form, 'GET', 'staff_case_outside_workspace', 404, 'application.not_found'],
      [$submitted_form, 'GET', 'staff_without_case_scope', 403, 'application.forbidden'],
      [$submitted_form, 'GET', 'staff_with_access', 200, NULL],
      [$submitted_form, 'GET', 'staff_with_basic', 401, 'auth.required'],
      [$submitted_form, 'GET', 'staff_with_mixed_auth', 400, 'auth.ambiguous'],

      [$workflow, 'GET', 'anonymous', 401, 'auth.required'],
      [$workflow, 'GET', 'citizen', 403, 'auth.unsupported_profile'],
      [$workflow, 'GET', 'service_account', 403, 'auth.unsupported_profile'],
      [$workflow, 'GET', 'staff_without_permission', 403, 'permission.denied'],
      [$workflow, 'GET', 'staff_in_another_workspace', 403, 'workspace.forbidden'],
      [$workflow, 'GET', 'staff_case_outside_workspace', 404, 'application.not_found'],
      [$workflow, 'GET', 'staff_without_case_scope', 403, 'application.forbidden'],
      [$workflow, 'GET', 'staff_with_access', 200, NULL, NULL, $transition_permissions],
      [$workflow, 'GET', 'staff_without_update_permission', 200, NULL, NULL, $transition_permissions],
      [$workflow, 'GET', 'staff_without_transition_permission', 200, NULL, NULL, ['edit any application entities']],
      [$workflow, 'GET', 'staff_with_basic', 401, 'auth.required'],
      [$workflow, 'GET', 'staff_with_mixed_auth', 400, 'auth.ambiguous'],

      [$seen, 'POST', 'anonymous', 401, 'auth.required', $seen_request],
      [$seen, 'POST', 'citizen', 403, 'auth.unsupported_profile', $seen_request],
      [$seen, 'POST', 'service_account', 403, 'auth.unsupported_profile', $seen_request],
      [$seen, 'POST', 'staff_with_basic', 401, 'auth.required', $seen_request],
      [$seen, 'POST', 'staff_with_mixed_auth', 400, 'auth.ambiguous', $seen_request],
      [$seen, 'POST', 'staff_without_permission', 403, 'permission.denied', $seen_request],
      [$seen, 'POST', 'staff_in_another_workspace', 403, 'workspace.forbidden', $seen_request],
      [$seen, 'POST', 'staff_with_access', 200, NULL, $seen_request],
    ];
    foreach (['transitions' => 'POST', 'status-rollback' => 'POST', 'status-correction' => 'POST', 'deadline' => 'PUT'] as $path => $method) {
      foreach ([
        ['anonymous', 401, 'auth.required'],
        ['citizen', 403, 'auth.unsupported_profile'],
        ['service_account', 403, 'auth.unsupported_profile'],
        ['staff_with_basic', 401, 'auth.required'],
        ['staff_with_mixed_auth', 400, 'auth.ambiguous'],
        ['staff_without_permission', 403, 'permission.denied'],
        ['staff_in_another_workspace', 403, 'workspace.forbidden'],
        ['staff_case_outside_workspace', 404, 'application.not_found'],
        ['staff_without_update_permission', 403, 'application.forbidden'],
        ['staff_without_case_scope', 403, 'application.forbidden'],
        ['staff_with_access', 200, NULL],
      ] as [$profile, $status, $code]) {
        $rows[] = [
          "$detail/$path",
          $method,
          $profile,
          $status,
          $code,
          'createWorkflowWriteRequest',
          ['manage workflow transitions', 'edit any application entities'],
        ];
      }
    }
    foreach (['data' => 'PATCH', 'data-corrections' => 'GET'] as $path => $method) {
      $write = $method === 'PATCH';
      foreach ([
        ['anonymous', 401, 'auth.required'],
        ['citizen', 403, 'auth.unsupported_profile'],
        ['service_account', 403, 'auth.unsupported_profile'],
        ['staff_with_basic', 401, 'auth.required'],
        ['staff_with_mixed_auth', 400, 'auth.ambiguous'],
        ['staff_without_permission', 403, $write ? 'permission.denied' : 'application.forbidden'],
        ['staff_in_another_workspace', 403, 'workspace.forbidden'],
        ['staff_case_outside_workspace', 404, 'application.not_found'],
        ['staff_without_case_scope', 403, 'application.forbidden'],
        ['staff_without_protected_data', 403, 'application.forbidden'],
        ['staff_with_access', 200, NULL],
      ] as [$profile, $status, $code]) {
        $rows[] = [
          "$detail/$path",
          $method,
          $profile,
          $status,
          $code,
          $write ? 'createDataWriteRequest' : NULL,
          $write
            ? ['edit application data entities', 'edit any application entities', 'view protected application data']
            : ['view workflow assignments', 'view protected application data'],
        ];
      }
    }
    foreach ([
      'assignees' => ['GET', 'view workflow assignments', NULL],
      'assignment' => ['PUT', 'assign applications', 'createAssignmentWriteRequest'],
      'delegation' => ['POST', 'delegate applications', 'createAssignmentWriteRequest'],
    ] as $path => [$method, $permission, $factory]) {
      $delegation = $path === 'delegation';
      foreach ([
        ['anonymous', 401, 'auth.required'],
        ['citizen', 403, 'auth.unsupported_profile'],
        ['service_account', 403, 'auth.unsupported_profile'],
        ['staff_with_basic', 401, 'auth.required'],
        ['staff_with_mixed_auth', 400, 'auth.ambiguous'],
        ['staff_without_permission', 403, 'permission.denied'],
        ['staff_in_another_workspace', 403, 'workspace.forbidden'],
        ['staff_case_outside_workspace', 404, 'application.not_found'],
        ['staff_without_update_permission', $delegation ? 403 : 200, $delegation ? 'application.forbidden' : NULL],
        ['staff_without_case_scope', $delegation ? 403 : 200, $delegation ? 'application.forbidden' : NULL],
        ['staff_with_access', 200, NULL],
      ] as [$profile, $status, $code]) {
        $rows[] = [
          "$detail/$path",
          $method,
          $profile,
          $status,
          $code,
          $factory,
          $delegation ? [$permission, 'edit any application entities'] : [$permission],
        ];
      }
    }
    $rows[] = ["$detail/assignees", 'GET', 'staff_with_assignment_write_permissions', 403, 'permission.denied'];
    foreach ([
      ['messages', 'GET', 'view application_comment entities', NULL, 200],
      ['messages', 'POST', 'create application_comment entities', 'createMessageRequest', 201],
      ['message-attachments', 'POST', 'create application_comment entities', 'createMessageUploadRequest', 201],
      ['messages/{message_uuid}/attachments/{file_uuid}/file', 'GET', 'view application_comment entities', NULL, 200],
    ] as [$path, $method, $permission, $factory, $success]) {
      foreach ([
        ['anonymous', 401, 'auth.required'],
        ['citizen', 403, 'auth.unsupported_profile'],
        ['service_account', 403, 'auth.unsupported_profile'],
        ['staff_with_basic', 401, 'auth.required'],
        ['staff_with_mixed_auth', 400, 'auth.ambiguous'],
        ['staff_without_permission', 403, 'permission.denied'],
        ['staff_in_another_workspace', 403, 'workspace.forbidden'],
        ['staff_case_outside_workspace', 404, 'application.not_found'],
        ['staff_without_case_scope', $success, NULL],
        ['staff_with_access', $success, NULL],
      ] as [$profile, $status, $code]) {
        $rows[] = ["$detail/$path", $method, $profile, $status, $code, $factory, [$permission]];
      }
    }
    foreach ([
      ['staff_with_access', 200, NULL],
      ['staff_with_basic', 200, NULL],
      ['staff_with_mixed_auth', 400, 'auth.ambiguous'],
      ['anonymous', 401, 'auth.required'],
      ['citizen', 403, 'auth.unsupported_profile'],
      ['service_account', 403, 'auth.unsupported_profile'],
      ['staff_without_permission', 403, 'permission.denied'],
      ['staff_in_another_workspace', 403, 'workspace.forbidden'],
      ['staff_with_access', 400, 'request.invalid'],
    ] as [$account_kind, $status, $code]) {
      // Invalid dates must be validated only after access and workspace.
      $date = $status === 200 ? '2028-02-29' : '2027-02-29';
      yield 'GET ' . self::APPLICATIONS . " deadline list ($account_kind, $status)" => [
        '', 'GET', $account_kind, $status, $code, NULL, [],
        ['sort' => 'dueDate', 'dueBefore' => $date],
      ];
    }
    foreach ([
      ['staff_with_access', 422, 'application.data_edit_invalid'],
      ['staff_without_protected_data', 403, 'application.forbidden'],
    ] as [$account_kind, $status, $code]) {
      yield 'PATCH ' . self::APPLICATIONS . "$detail/data invalid value ($account_kind)" => [
        "$detail/data", 'PATCH', $account_kind, $status, $code, 'createInvalidDataWriteRequest',
        ['edit application data entities', 'edit any application entities', 'view protected application data'],
      ];
    }
    foreach ($rows as $row) {
      [$suffix, $method, $account_kind] = $row;
      yield "$method " . self::APPLICATIONS . "$suffix ($account_kind)" => $row;
    }
  }

  /**
   * Projects the pinned definition without exposing protected case values.
   */
  public function testSubmittedFormUsesPinnedRevision(): void {
    [$application] = $this->createWorkflowCase(
      attribute_rules: [
        [
          'code' => 'reason',
          'description' => 'Grund bei Antragstellung',
          'datatype' => 'string',
          'id' => 42,
        ],
      ],
      message_field: [
        'sensitive' => TRUE,
        'description' => 'Hinweis bei Antragstellung',
        'defaultValue' => 'Fiktiver vertraulicher Vorgabewert',
        'prefill' => 'Fiktiver vertraulicher Vorbelegungswert',
      ],
    );
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    $form = $application->get('field_schema')->entity;
    $this->assertInstanceOf(FormSchemaInterface::class, $form);
    $pin = (int) $application->get('field_schema_revision_id')->value;
    $version = $form->getVersion();
    $title = $form->label();
    $changed = $form->getChangedTime();
    $schema = json_decode((string) $form->getSchema(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertArrayHasKey('defaultValue', $schema['sections'][0]['fields'][0]);
    $this->assertArrayHasKey('prefill', $schema['sections'][0]['fields'][0]);
    unset($schema['sections'][0]['fields'][0]['defaultValue'], $schema['sections'][0]['fields'][0]['prefill']);
    $answers = '{"message":"Fiktive geschützte Antwort"}';
    $application->setData($answers)->refreshCrmDataFromSchema($answers, $form)->save();

    $form->set('field_workflow_status', 'draft')->set('status', FALSE)->save();
    $form->set('label', 'Fiktives neues Ablaufformular');
    $form->setChangedTime($changed + 60);
    $form->setWorkflowDefinition(str_replace('Grund bei Antragstellung', 'Neuer Grund', (string) $form->getWorkflowDefinition()));
    $form->setSchema(str_replace('Hinweis bei Antragstellung', 'Neuer Hinweis', (string) $form->getSchema()));
    $form->save();
    $this->assertGreaterThan($pin, (int) $form->getRevisionId());
    $this->assertGreaterThan($version, $form->getVersion());
    $this->assertGreaterThan($changed, $form->getChangedTime());

    $staff = $this->createStaffAccount();
    $path = self::APPLICATIONS . '/' . $application->uuid() . '/submitted-form?jurisdiction=staff-api-city&organisation=staff-api-office';
    $response = $this->request(Request::create($path), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'id' => $form->uuid(),
      'title' => $title,
      'schemaVersion' => $version,
      'pinned' => TRUE,
      'fallbackReason' => NULL,
      'changedAt' => gmdate('Y-m-d\TH:i:s\Z', $changed),
      'schema' => ['id' => $form->uuid()] + $schema,
      'workflowDefinition' => [
        'statuses' => [],
        'transitions' => [['attributes' => [['code' => 'reason', 'description' => 'Grund bei Antragstellung']]]],
      ],
    ], $payload['data']);
    $this->assertSame(['apiVersion' => '1.0', 'resource' => 'staffApplicationSubmittedForm'], $payload['meta']);
    $this->assertStringNotContainsString('Fiktive geschützte Antwort', (string) $response->getContent());

    $legacy = $this->request(Request::create('/api/admin/applications/' . $application->id() . '/data'), $staff);
    $this->assertSame(200, $legacy->getStatusCode(), (string) $legacy->getContent());
    $legacy_meta = json_decode((string) $legacy->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['meta'];
    $this->assertTrue($legacy_meta['protected_data_redacted']);
    $this->assertSame($title, $legacy_meta['schema']['attributes']['label']);
    $this->assertSame('0', (string) $this->container->get('database')->select(ProtectedAccessLog::TABLE)->countQuery()->execute()->fetchField());

    $form_storage = $this->entityTypeManager()->getStorage('form_schema');
    $form_storage->deleteRevision($pin);
    $unscoped_staff = $this->createStaffAccount(group_roles: []);
    $response = $this->request(Request::create($path), $unscoped_staff);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('application.forbidden', json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error']['code']);

    $response = $this->request(Request::create($path), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertSame($form->uuid(), $data['id']);
    $this->assertFalse($data['pinned']);
    $this->assertSame('revision_missing', $data['fallbackReason']);
    $this->assertSame($form->getVersion(), $data['schemaVersion']);
    $field = $data['schema']['sections'][0]['fields'][0];
    $this->assertSame('Neuer Hinweis', $field['description']);
    $this->assertArrayNotHasKey('defaultValue', $field);
    $this->assertArrayNotHasKey('prefill', $field);
    $this->assertSame('Neuer Grund', $data['workflowDefinition']['transitions'][0]['attributes'][0]['description']);
    $this->assertStringNotContainsString('Fiktive geschützte Antwort', (string) $response->getContent());
    $this->assertSame('0', (string) $this->container->get('database')->select(ProtectedAccessLog::TABLE)->countQuery()->execute()->fetchField());

    // Simulate an orphaned case without bypassing the form deletion guard.
    $database = $this->container->get('database');
    foreach (['application', 'application_revision'] as $table) {
      $database->update($table)->fields(['field_schema' => NULL])
        ->condition('id', $application->id())->execute();
    }
    $this->entityTypeManager()->getStorage('application')->resetCache([$application->id()]);
    $response = $this->request(Request::create($path), $staff);
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('form.revision_not_found', json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error']['code']);
  }

  /**
   * Legacy cases resolve the current or newest matching version without a pin.
   */
  public function testSubmittedFormUsesFallbackForPinlessCase(): void {
    [$application] = $this->createWorkflowCase(message_field: ['defaultValue' => 'Öffentliche Vorgabe']);
    $form = $application->get('field_schema')->entity;
    $this->assertInstanceOf(FormSchemaInterface::class, $form);
    $version = $form->getVersion();
    $database = $this->container->get('database');
    // Simulate records created before submission revision pins were stored.
    foreach (['application', 'application_revision'] as $table) {
      $database->update($table)->fields(['field_schema_revision_id' => NULL])
        ->condition('id', $application->id())->execute();
    }
    $this->entityTypeManager()->getStorage('application')->resetCache([$application->id()]);

    $staff = $this->createStaffAccount();
    $path = self::APPLICATIONS . '/' . $application->uuid() . '/submitted-form?jurisdiction=staff-api-city&organisation=staff-api-office';
    foreach ([FALSE, TRUE] as $advance_revision) {
      if ($advance_revision) {
        $form->set('field_workflow_status', 'draft')->set('status', FALSE)->save();
        $form->setSchema(str_replace('Öffentliche Vorgabe', 'Neue öffentliche Vorgabe', (string) $form->getSchema()))->save();
        $this->assertGreaterThan($version, $form->getVersion());
      }
      $response = $this->request(Request::create($path), $staff);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $data = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
      $this->assertFalse($data['pinned']);
      $this->assertSame('no_pin', $data['fallbackReason']);
      $this->assertSame($version, $data['schemaVersion']);
      $this->assertSame('Öffentliche Vorgabe', $data['schema']['sections'][0]['fields'][0]['defaultValue']);
    }
  }

  /**
   * Detail labels come from the case status even outside the workflow.
   */
  public function testDetailLabelsStatusOutsideWorkflow(): void {
    [$application, $statuses] = $this->createWorkflowCase();
    $status = $statuses['nachforderung_offen'];
    $status->set('label', 'Nachforderung offen');
    $status->set('field_citizen_label_de', 'Unterlagen fehlen');
    $status->set('field_citizen_label_en', 'Documents missing');
    $status->save();
    $this->setWorkflowCaseStatus($application, $status);
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
    ]);

    $staff = $this->createStaffAccount();
    $path = self::APPLICATIONS . '/' . $application->uuid();
    $scope = '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $response = $this->request(Request::create($path . '/workflow' . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $workflow = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertNotContains($status->uuid(), array_column($workflow['statuses'], 'id'));

    $response = $this->request(Request::create($path . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $detail = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data']['status'];
    $this->assertSame($status->uuid(), $detail['id']);
    $this->assertSame('Nachforderung offen', $detail['label']);
    $this->assertSame(['de' => 'Unterlagen fehlen', 'en' => 'Documents missing'], $detail['citizenLabel']);
    $this->assertSame([], $detail['allowedNextIds']);
  }

  /**
   * Legacy and v1 reveal the same submitted values and audit authorized reads.
   */
  public function testDetailRevealMatchesLegacy(): void {
    [$application] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
    $answers = ['message' => 'Fiktive geschützte Antwort'];
    $json = json_encode($answers, JSON_THROW_ON_ERROR);
    $application->setData($json)
      ->refreshCrmDataFromSchema($json, $application->get('field_schema')->entity)
      ->save();
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
      ProtectedAccessLog::TABLE,
    ]);
    $legacy_path = '/api/admin/applications/' . $application->id() . '/data';
    $v1_path = self::APPLICATIONS . '/' . $application->uuid() . '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $audit = $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'log')
      ->fields('log', ['channel'])
      ->condition('application_uuid', $application->uuid())
      ->orderBy('id');

    foreach ([[], ['administer application entities'], ['bypass beantragt group scope']] as $permissions) {
      $staff = $this->createStaffAccount(permissions: ['view published application entities', ...$permissions]);
      $this->assertFalse($staff->hasPermission('view protected application data'));
      $redacted = $permissions === [];
      $expected = $redacted ? ['message' => [ApplicationDataProtectionService::REDACTED_MARKER => TRUE]] : $answers;

      $legacy = $this->request(Request::create($legacy_path), $staff);
      $this->assertSame(200, $legacy->getStatusCode(), (string) $legacy->getContent());
      $data = json_decode((string) $legacy->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame($expected, $data['data']);
      $this->assertSame($redacted, $data['meta']['protected_data_redacted']);

      for ($read = 0; $read < 2; $read++) {
        $v1 = $this->request(Request::create($v1_path), $staff);
        $this->assertSame(200, $v1->getStatusCode(), (string) $v1->getContent());
        $data = json_decode((string) $v1->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($expected, $data['data']['submittedData']);
        $this->assertSame($redacted, $data['meta']['protectedDataRedacted']);
      }

      $account_audit = (clone $audit)->condition('uid', $staff->id());
      $this->assertSame($redacted ? [] : ['admin_data', 'staff_api', 'staff_api'], $account_audit->execute()->fetchCol());
    }
  }

  /**
   * The captured intake title survives a label-only edit to the pinned form.
   */
  public function testSubmittedFormPrefersStoredIntakeTitle(): void {
    $application = $this->createApplication(publication_scope: 'internet');
    $form = $application->get('field_schema')->entity;
    $this->assertInstanceOf(FormSchemaInterface::class, $form);
    $pin = (int) $form->getRevisionId();
    $title = $form->label();
    $this->assertSame($title, $application->get('field_receipt_form_title')->value);
    $form->set('label', 'Fiktiver neuer Formulartitel');
    $form->setChangedTime($form->getChangedTime() + 60);
    $form->save();
    $this->assertSame($pin, (int) $form->getRevisionId());

    $path = self::APPLICATIONS . '/' . $application->uuid() . '/submitted-form?jurisdiction=staff-api-city&organisation=staff-api-office';
    $response = $this->request(Request::create($path), $this->createStaffAccount());
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertTrue($data['pinned']);
    $this->assertSame($title, $data['title']);
    $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $form->getChangedTime()), $data['changedAt']);
  }

  /**
   * A personal field's default is private even without a sensitivity flag.
   */
  public function testSubmittedFormOmitsPersonalFieldDefault(): void {
    [$application] = $this->createWorkflowCase(message_field: [
      'privacy' => ['kind' => 'other_personal'],
      'defaultValue' => 'Fiktive persönliche Vorgabe',
      'prefillValue' => 'Fiktive persönliche Vorbelegung',
    ]);

    $path = self::APPLICATIONS . '/' . $application->uuid() . '/submitted-form?jurisdiction=staff-api-city&organisation=staff-api-office';
    $response = $this->request(Request::create($path), $this->createStaffAccount());
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $field = $data['schema']['sections'][0]['fields'][0];
    $this->assertSame(['kind' => 'other_personal'], $field['privacy']);
    $this->assertArrayNotHasKey('defaultValue', $field);
    $this->assertArrayNotHasKey('prefillValue', $field);
  }

  /**
   * Detail reports the intake values and numbers revisions within the case.
   */
  public function testDetailCountsOnlyRevisionsOfTheCase(): void {
    $application = $this->createApplication();
    $other = $this->entityTypeManager()->getStorage('application')->create([
      'field_schema' => $application->get('field_schema')->target_id,
      'field_jurisdiction' => $application->get('field_jurisdiction')->target_id,
      'field_organisation' => $this->organisation->id(),
      'field_group' => $this->organisation->id(),
      'field_data' => '{}',
      'field_origin' => 'bulk',
      'field_email_confirmed' => TRUE,
      'status' => TRUE,
    ]);
    $other->save();
    $this->assertGreaterThan((int) $application->getRevisionId(), (int) $other->getRevisionId());

    $staff = $this->createStaffAccount();
    $scope = '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $application->setNewRevision(TRUE);
    $application->save();
    $this->assertGreaterThan((int) $other->getRevisionId(), (int) $application->getRevisionId());
    // Both cases have an intake revision and a generated-label revision.
    foreach ([[$other, 2, 'bulk'], [$application, 3, 'citizen']] as [$case, $sequence, $origin]) {
      $response = $this->request(Request::create(self::APPLICATIONS . '/' . $case->uuid() . $scope), $staff);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $data = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
      $this->assertSame($origin, $data['origin']);
      $this->assertSame($case->getSchemaVersion(), $data['schemaVersion']);
      $this->assertSame($sequence, $data['revisionSequence']);
      $this->assertArrayNotHasKey('revisionId', $data);
    }
  }

  /**
   * Exercises actual routing, account authentication and workspace access.
   *
   * A row may name a request factory method. It receives the URI, HTTP method
   * and case fixture to supply versions, custom headers or files.
   * Both staff profiles with access rights get any extra route permissions.
   */
  #[DataProvider('accessMatrix')]
  public function testAccess(
    string $suffix,
    string $method,
    string $account_kind,
    int $status,
    ?string $code,
    ?string $request_factory = NULL,
    array $route_permissions = [],
    array $query = [],
  ): void {
    $workflow_write = $request_factory === 'createWorkflowWriteRequest';
    $data_route = in_array(basename($suffix), ['data', 'data-corrections'], TRUE);
    $workflow_read = basename($suffix) === 'workflow';
    if ($data_route) {
      [$application] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
      $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    }
    elseif ($workflow_write || ($workflow_read && $status === 200)) {
      [$application, $statuses] = $this->createWorkflowCase();
      $path = basename($suffix);
      if ($path === 'status-rollback' || ($workflow_read && $account_kind !== 'staff_with_access')) {
        $this->setWorkflowCaseStatus($application, $statuses['in_bearbeitung']);
      }
      elseif ($path === 'status-correction') {
        $this->setWorkflowCaseStatus($application, $statuses['nachforderung_offen']);
      }
    }
    else {
      $application = $this->createApplication();
    }
    $this->createRole([], 'service_account');
    $other_workspace = $this->createGroup([
      'type' => 'org',
      'label' => 'Other Staff API Office',
      'field_slug' => 'other-staff-api-office',
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
    ]);
    if (basename($suffix) === 'delegation') {
      $this->container->set('beantragt_notification.mailer', $this->createMock(NotificationMailer::class));
      $this->container->get('beantragt_workflow_status.status_seeder')->seedForGroup($other_workspace);
    }
    $staff_permissions = [
      'view published application entities',
      'view application_comment entities',
      ...$route_permissions,
    ];
    $account = match ($account_kind) {
      'anonymous' => NULL,
      'citizen' => $this->createUser(),
      'service_account' => $this->createUser([], values: ['roles' => ['service_account']]),
      'staff_without_permission' => $this->createStaffAccount(permissions: []),
      'staff_with_assignment_write_permissions' => $this->createStaffAccount(permissions: [
        'view published application entities',
        'assign applications',
        'delegate applications',
        'edit any application entities',
      ]),
      'staff_in_another_workspace', 'staff_case_outside_workspace' => $this->createStaffAccount($other_workspace, $staff_permissions),
      'staff_without_update_permission' => $this->createStaffAccount(permissions: array_diff($staff_permissions, ['edit any application entities'])),
      'staff_without_protected_data' => $this->createStaffAccount(permissions: array_diff($staff_permissions, ['view protected application data'])),
      'staff_without_case_scope' => $this->createStaffAccount(permissions: $staff_permissions, group_roles: []),
      'staff_with_access', 'staff_with_basic', 'staff_with_mixed_auth',
      'staff_without_transition_permission' => $this->createStaffAccount(permissions: $staff_permissions),
    };

    $download = str_contains($suffix, '{message_uuid}');
    $placeholders = ['{application_uuid}' => $application->uuid()];
    if ($download || $request_factory === 'createMessageUploadRequest') {
      $this->prepareMessageFiles();
      if ($download) {
        $placeholders += $this->createMessageDownloadFixture($application);
      }
    }
    $path = self::APPLICATIONS . strtr($suffix, $placeholders);
    $office = $account_kind === 'staff_case_outside_workspace' ? 'other-staff-api-office' : 'staff-api-office';
    $uri = $path . '?' . http_build_query(['jurisdiction' => 'staff-api-city', 'organisation' => $office] + $query);
    $server = ['HTTP_ACCEPT' => 'application/json'];
    if (in_array($account_kind, ['staff_with_basic', 'staff_with_mixed_auth'], TRUE)) {
      $server['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($account->getAccountName() . ':' . $account->passRaw);
      if ($account_kind === 'staff_with_basic') {
        $account = NULL;
      }
    }
    $request = $request_factory === NULL ? Request::create($uri, $method, server: $server) : $this->{$request_factory}($uri, $method, $application, $other_workspace->uuid());
    $request->headers->set('Accept', 'application/json');
    if (isset($server['HTTP_AUTHORIZATION'])) {
      $request->headers->set('Authorization', $server['HTTP_AUTHORIZATION']);
    }
    $response = $this->request($request, $account, !$request->isMethodSafe());
    if ($download && $code === NULL) {
      $this->assertInstanceOf(BinaryFileResponse::class, $response);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
      $this->assertTrue($response->headers->hasCacheControlDirective('private'));
      $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
      return;
    }
    $body = (string) $response->getContent();
    $this->assertSame($status, $response->getStatusCode(), $body);
    $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('1.0', $payload['meta']['apiVersion']);
    $this->assertSame($code, $payload['error']['code'] ?? NULL);
    if ($request_factory === 'createInvalidDataWriteRequest') {
      if ($status === 422) {
        $this->assertSame([['field' => 'message', 'section' => 'main', 'entry' => NULL, 'reason' => 'type']], $payload['error']['details']);
      }
      else {
        $this->assertArrayNotHasKey('details', $payload['error']);
      }
    }
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertFalse($response->headers->has('WWW-Authenticate'));
    if ($code === NULL) {
      $this->assertArrayHasKey('data', $payload);
      if ($suffix === '' && $query === []) {
        $this->assertSame([$application->uuid()], array_column($payload['data'], 'id'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $payload['data'][0]['version']);
      }
      if ($workflow_read) {
        $this->assertNotEmpty($payload['data']['statuses']);
        $this->assertNull($payload['data']['rollbackPreview']);
        if ($account_kind === 'staff_with_access') {
          $this->assertSame([$statuses['in_bearbeitung']->uuid()], array_column(array_column($payload['data']['allowedTargets'], 'status'), 'id'));
        }
        else {
          $this->assertSame([], $payload['data']['allowedTargets']);
        }
      }
      if ($workflow_write || in_array($request_factory, ['createDataWriteRequest', 'createAssignmentWriteRequest'], TRUE)) {
        $revision = $this->entityTypeManager()->getStorage('application')->loadUnchanged($application->id());
        $this->assertGreaterThan((int) $application->getRevisionId(), (int) $revision->getRevisionId());
        $log = RevisionLog::decode((string) $revision->getRevisionLogMessage());
        $this->assertSame('unknown', $log['authenticationMethod']);
      }
      if (str_ends_with($suffix, '/assignees')) {
        $this->assertArrayHasKey('delegationTargets', $payload['data']);
        $this->assertFalse($payload['data']['canAssign']);
        $this->assertFalse($payload['data']['canDelegate']);
      }
      if ($request_factory === 'createAssignmentWriteRequest') {
        $this->assertIsArray($payload['data']['notifications']);
      }
    }
  }

  /**
   * Renders the same status in list, detail, workflow and revision history.
   */
  public function testStatusPresentationAcrossReads(): void {
    [$application, $statuses] = $this->createWorkflowCase();
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
    ]);
    $status = $statuses['in_bearbeitung'];
    $status->set('field_citizen_label_de', 'Wird geprüft');
    $status->set('field_citizen_label_en', 'Under review')->save();
    $expected = [
      'id' => $status->uuid(),
      'machineName' => 'in_bearbeitung',
      'label' => 'In Bearbeitung',
      'citizenLabel' => ['de' => 'Wird geprüft', 'en' => 'Under review'],
      'color' => '#7c3aed',
      'icon' => 'i-lucide-pencil',
      'weight' => 30,
      'isTerminal' => FALSE,
      'semanticFlags' => ['documents_received'],
    ];
    $staff = $this->createStaffAccount(permissions: [
      'view published application entities',
      'manage workflow transitions',
      'edit any application entities',
    ]);
    $scope = '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $case_path = self::APPLICATIONS . '/' . $application->uuid();
    $response = $this->request(Request::create($case_path . '/workflow' . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $workflow = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $catalogue = array_column($workflow['statuses'], NULL, 'id');
    $this->assertSame($expected, $catalogue[$status->uuid()]);
    $this->assertSame([$expected], array_column($workflow['allowedTargets'], 'status'));
    $this->assertTrue($catalogue[$statuses['abgelehnt']->uuid()]['isTerminal']);

    $this->setCurrentUser($staff);
    $this->setWorkflowCaseStatus($application, $status);
    $response = $this->request(Request::create($case_path . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $detail = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertSame($expected, array_diff_key($detail['status'], ['code' => TRUE, 'allowedNextIds' => TRUE]));
    $this->assertSame('in_bearbeitung', $detail['status']['code']);
    $this->assertSame([$statuses['eingegangen']->uuid(), $status->uuid()], array_column($detail['timeline'], 'id'));
    $this->assertSame($expected, array_diff_key($detail['timeline'][1], ['status' => TRUE, 'timestamp' => TRUE]));
    $this->assertSame('in_bearbeitung', $detail['timeline'][1]['status']);

    $response = $this->request(Request::create(self::APPLICATIONS . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $list = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    $row = $list['data'][0];
    $this->assertSame($application->uuid(), $row['id']);
    $this->assertSame($expected, array_diff_key($row['status'], ['code' => TRUE, 'allowedNextIds' => TRUE]));
    $this->assertSame($expected, array_column($list['meta']['workflowStatuses'], NULL, 'id')[$status->uuid()]);

    $response = $this->request(Request::create($case_path . '/workflow' . $scope), $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $workflow = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertSame($catalogue[$statuses['eingegangen']->uuid()], $workflow['rollbackTarget']);
  }

  /**
   * Provides authors for the latest status change.
   */
  public static function rollbackPreviewAuthors(): iterable {
    yield 'manual change' => [FALSE];
    yield 'system change' => [TRUE];
  }

  /**
   * The workflow read uses the legacy preview's status change and author.
   */
  #[DataProvider('rollbackPreviewAuthors')]
  public function testWorkflowRollbackPreview(bool $system): void {
    [$application, $statuses] = $this->createWorkflowCase();
    $writer = $this->createStaffAccount(permissions: [
      'view published application entities',
      'manage workflow transitions',
      'edit any application entities',
    ]);
    $this->setCurrentUser($writer);
    if ($system) {
      // Kernel setup installs the user schema, without running user_install().
      User::create(['uid' => 0, 'status' => 0, 'name' => ''])->save();
      $application->markSystemStatusChange(SemanticStatusChanger::CASE_SYSTEM_ACCEPTED);
    }
    $this->setWorkflowCaseStatus($application, $statuses['in_bearbeitung']);
    $created = (int) $application->getRevisionCreationTime();
    $status_revision_id = (int) $application->getRevisionId();

    // A later edit must not supply the status change's time or author.
    $application->setNewRevision(TRUE);
    $application->setRevisionCreationTime($created + 60);
    $application->setRevisionUserId($system ? (int) $writer->id() : 0);
    $application->set('field_due_date', '2026-12-10')->save();

    $legacy = $this->request(Request::create('/api/admin/applications/' . $application->id() . '/status-rollback-target'), $writer);
    $this->assertSame(200, $legacy->getStatusCode(), (string) $legacy->getContent());
    $legacy_data = json_decode((string) $legacy->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertTrue($legacy_data['available']);
    $this->assertSame($statuses['eingegangen']->uuid(), $legacy_data['targetStatus']['id']);
    $this->assertSame([
      'id' => $status_revision_id,
      'created' => $created,
    ] + ($system ? ['authorSystem' => TRUE] : ['authorName' => $writer->getDisplayName()]), $legacy_data['currentStatusRevision']);

    $path = self::APPLICATIONS . '/' . $application->uuid() . '/workflow?jurisdiction=staff-api-city&organisation=staff-api-office';
    $response = $this->request(Request::create($path), $writer);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $data = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertSame($legacy_data['targetStatus']['id'], $data['rollbackTarget']['id']);
    $this->assertSame($legacy_data['targetStatus']['label'], $data['rollbackTarget']['label']);
    $this->assertSame([
      'unavailableReason' => NULL,
      'excludedStatus' => NULL,
      'currentStatusRevision' => [
        'created' => $legacy_data['currentStatusRevision']['created'],
        'authorName' => $legacy_data['currentStatusRevision']['authorName'] ?? NULL,
        'authorSystem' => $legacy_data['currentStatusRevision']['authorSystem'] ?? FALSE,
      ],
    ], $data['rollbackPreview']);
  }

  /**
   * Distinguishes the UUID fallback from an identical stored reference.
   */
  public function testReferenceNumberFallbackIsExplicit(): void {
    $uuid = '12345678-0000-4000-8000-000000000001';
    $this->organisation->set('field_reference_pattern', '{UUID_SHORT}')->save();
    $application = $this->createApplication($uuid);
    $this->assertSame('12345678', $application->getReferenceNumber());

    $staff = $this->createStaffAccount();
    $scope = '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $list = self::APPLICATIONS . $scope;
    $detail = self::APPLICATIONS . '/' . $uuid . $scope;
    $unconfirmed = $list . '&confirmation=unconfirmed';

    foreach ([FALSE, TRUE] as $is_fallback) {
      $application->set('field_reference_number', $is_fallback ? NULL : '12345678');
      $application->set('field_email_confirmed', TRUE)->save();

      foreach ([$list, $detail, $unconfirmed] as $uri) {
        if ($uri === $unconfirmed) {
          $application->set('field_email_confirmed', FALSE)->save();
        }
        $response = $this->request(Request::create($uri), $staff);
        $body = (string) $response->getContent();
        $this->assertSame(200, $response->getStatusCode(), $body);
        $data = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR)['data'];
        if ($uri !== $detail) {
          $this->assertSame([$uuid], array_column($data, 'id'));
          $data = $data[0];
        }
        $this->assertSame($uuid, $data['id']);
        $this->assertSame('12345678', $data['referenceNumber']);
        $this->assertSame($is_fallback, $data['referenceNumberIsFallback']);
      }
    }
  }

  /**
   * List tokens work for writes without auditing a protected data reveal.
   */
  public function testListVersionMatchesDetailAndBecomesStaleAfterWrite(): void {
    [$application] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
    $answers = '{"message":"Fiktive geschützte Antwort"}';
    $application->setData($answers)
      ->refreshCrmDataFromSchema($answers, $application->get('field_schema')->entity)
      ->save();
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
      ProtectedAccessLog::TABLE,
    ]);
    $staff = $this->createStaffAccount(permissions: [
      'view published application entities',
      'edit any application entities',
      'manage workflow transitions',
      'view protected application data',
    ], group_roles: ['org-admin']);
    $scope = '?jurisdiction=staff-api-city&organisation=staff-api-office';
    $case_path = self::APPLICATIONS . '/' . $application->uuid();
    $audit = $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'log')
      ->fields('log', ['channel'])
      ->condition('application_uuid', $application->uuid());

    $list = $this->request(Request::create(self::APPLICATIONS . $scope), $staff);
    $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
    $rows = json_decode((string) $list->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'];
    $this->assertSame([$application->uuid()], array_column($rows, 'id'));
    $row = $rows[0];
    $this->assertArrayNotHasKey('submittedData', $row);
    $this->assertSame([], $audit->execute()->fetchCol());

    $detail = $this->request(Request::create($case_path . $scope), $staff);
    $this->assertSame(200, $detail->getStatusCode(), (string) $detail->getContent());
    $payload = json_decode((string) $detail->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Fiktive geschützte Antwort', $payload['data']['submittedData']['message']);
    $this->assertSame(['staff_api'], $audit->execute()->fetchCol());
    $this->assertSame($payload['meta']['version'], $row['version']);

    foreach (['2028-02-29' => 200, '2028-03-01' => 409] as $date => $status) {
      $request = Request::create($case_path . '/deadline' . $scope, 'PUT', server: [
        'CONTENT_TYPE' => 'application/json',
      ], content: json_encode(['expectedVersion' => $row['version'], 'dueDate' => $date], JSON_THROW_ON_ERROR));
      $response = $this->request($request, $staff, TRUE);
      $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    }
    $payload = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('application.version_conflict', $payload['error']['code']);

    $list = $this->request(Request::create(self::APPLICATIONS . $scope), $staff);
    $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
    $row_after_write = json_decode((string) $list->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['data'][0];
    $this->assertSame('2028-02-29', $row_after_write['dueDate']);
    $this->assertNotSame($row['version'], $row_after_write['version']);
    $this->assertSame(['staff_api'], $audit->execute()->fetchCol());
  }

  /**
   * Creates a valid versioned request for any workflow write URL.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createWorkflowWriteRequest(string $uri, string $method, ApplicationInterface $application): Request {
    $payload = ['expectedVersion' => $this->container->get('beantragt_application.staff_application_version')->issue($application)];
    $path = basename((string) parse_url($uri, PHP_URL_PATH));
    if (in_array($path, ['transitions', 'status-correction'], TRUE)) {
      $storage = $this->entityTypeManager()->getStorage('workflow_status');
      $statuses = $storage->loadByProperties([
        'field_group' => $this->organisation->id(),
        'field_machine_name' => 'in_bearbeitung',
      ]);
      $payload['targetStatusId'] = reset($statuses)->uuid();
    }
    if ($path === 'deadline') {
      $payload['dueDate'] = '2028-02-29';
    }
    return Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Creates a versioned correction request for the access matrix.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createDataWriteRequest(string $uri, string $method, ApplicationInterface $application): Request {
    // Leave the sensitive field empty so this matrix does not require a key.
    return $this->dataWriteRequest($uri, $method, $application, '');
  }

  /**
   * Creates the same correction with a field value of the wrong type.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createInvalidDataWriteRequest(string $uri, string $method, ApplicationInterface $application): Request {
    return $this->dataWriteRequest($uri, $method, $application, 42);
  }

  /**
   * Builds a correction request using the current case version.
   */
  private function dataWriteRequest(string $uri, string $method, ApplicationInterface $application, string|int $message): Request {
    $payload = [
      'expectedVersion' => $this->container->get('beantragt_application.staff_application_version')->issue($application),
      'data' => ['message' => $message],
      'reason' => 'Fiktive Berichtigung',
    ];
    return Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Creates a valid assignment or delegation request.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createAssignmentWriteRequest(string $uri, string $method, ApplicationInterface $application, string $target): Request {
    $version = $this->container->get('beantragt_application.staff_application_version')->issue($application);
    $payload = ['expectedVersion' => $version] + ($method === 'PUT'
      ? ['assigneeId' => NULL, 'teamId' => NULL]
      : ['targetOrganisationId' => $target]);
    return Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Builds a valid JSON message request for this access row.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createMessageRequest(string $uri, string $method): Request {
    return Request::create($uri, $method, server: [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_IDEMPOTENCY_KEY' => str_repeat('a', 32),
    ], content: '{"visibility":"internal","text":"Fiktive Notiz"}');
  }

  /**
   * Builds a valid multipart message attachment request.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createMessageUploadRequest(string $uri, string $method): Request {
    return Request::create($uri, $method, files: [
      'file' => $this->fixtureUpload(),
    ], server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=matrix']);
  }

  /**
   * Creates an internal note with a downloadable attachment.
   */
  private function createMessageDownloadFixture(ApplicationInterface $application): array {
    $directory = 'private://application_comments/' . $application->id();
    $this->assertTrue($this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY));
    $uri = $directory . '/message.pdf';
    file_put_contents($uri, self::MESSAGE_PDF);
    $file = File::create(['uri' => $uri, 'filemime' => 'application/pdf']);
    $file->save();
    $comment = $this->entityTypeManager()->getStorage('application_comment')->create([
      'field_application' => $application->id(),
      'field_body' => 'Fiktive interne Notiz',
      'field_attachments' => [$file->id()],
      'field_author_role' => 'staff',
      'field_visibility' => 'internal',
      'status' => 1,
    ]);
    $comment->save();
    return ['{message_uuid}' => $comment->uuid(), '{file_uuid}' => $file->uuid()];
  }

  /**
   * Creates the request for acknowledging an empty event snapshot.
   *
   * The matrix stores the method name for PHPUnit process isolation.
   */
  // phpcs:ignore DrupalPractice.Objects.UnusedPrivateMethod.UnusedMethod
  private function createSeenRequest(string $uri, string $method): Request {
    return Request::create(
      $uri,
      $method,
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"tokens":[]}',
    );
  }

  /**
   * Creates a confirmed application in the requested organisation.
   */
  private function createApplication(?string $uuid = NULL, string $publication_scope = 'intranet'): ApplicationInterface {
    $this->installEntitySchema('form_schema');
    $this->installEntitySchema('application_comment');
    $this->setCurrentUser($this->createUser(['bypass beantragt group scope', 'view published form_schema entities']));
    $this->installSchema('beantragt_application', [
      'beantragt_ref_sequence',
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
    ]);
    $workspace = [
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
      'field_organisation' => $this->organisation->id(),
      'field_group' => $this->organisation->id(),
    ];
    $form = $this->entityTypeManager()->getStorage('form_schema')->create($workspace + [
      'label' => 'Staff API Form',
      'field_schema' => json_encode([
        'title' => 'Staff API Form',
        'sections' => [
          [
            'id' => 'main',
            'title' => 'Main',
            'fields' => [
              ['id' => 'message', 'type' => 'text', 'label' => 'Message', 'required' => FALSE],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR),
      'field_workflow_status' => 'published',
      'field_publication_scope' => $publication_scope,
      'status' => TRUE,
    ]);
    $form->save();
    $application_values = $uuid === NULL ? [] : ['uuid' => $uuid];
    $application = $this->entityTypeManager()->getStorage('application')->create($application_values + $workspace + [
      'field_schema' => $form->id(),
      'field_data' => '{}',
      'field_email_confirmed' => TRUE,
      'status' => TRUE,
    ]);
    $application->save();
    return $application;
  }

}
