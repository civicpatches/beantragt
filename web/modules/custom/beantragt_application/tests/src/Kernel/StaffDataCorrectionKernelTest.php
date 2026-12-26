<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Entity\Application;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises data correction, versioning and protected history over HTTP.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffDataCorrectionKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_workflow'];

  private const PERMISSIONS = [
    'view published application entities',
    'edit any application entities',
    'edit application data entities',
    'view protected application data',
    'view workflow assignments',
  ];

  /**
   * Original data protection key to restore after the encrypted fixture.
   */
  private string|false $originalDataKey;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->originalDataKey = getenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY');
    putenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY=' . str_repeat('k', 32));
    parent::setUp();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv($this->originalDataKey === FALSE
      ? 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY'
      : 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY=' . $this->originalDataKey);
    parent::tearDown();
  }

  /**
   * Rejects invalid requests in contract order and honors the case lease.
   */
  public function testWriteErrorOrder(): void {
    [$case] = $this->createWorkflowCase();
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $unprivileged = $this->createStaffAccount();
    $no_update = $this->createStaffAccount(permissions: array_diff(self::PERMISSIONS, ['edit any application entities']));
    $basic = 'Basic ' . base64_encode($staff->getAccountName() . ':' . $staff->passRaw);
    $not_found = '10000000-0000-4000-8000-000000000001';
    $valid = ['data' => ['message' => 'Fiktiv'], 'reason' => 'Fiktive Berichtigung'];
    $old = $valid + ['expectedVersion' => str_repeat('a', 43)];
    $uuid = $case->uuid();
    $json = 'application/json';
    foreach ([
      [400, 'auth.ambiguous', $unprivileged, FALSE, 'text/plain', [], $basic, FALSE, $not_found],
      [401, 'auth.required', NULL, FALSE, 'text/plain', [], $basic, FALSE, $not_found],
      [415, 'request.unsupported_media_type', $unprivileged, FALSE, 'text/plain', [], NULL, FALSE, $not_found],
      [403, 'csrf.invalid', $unprivileged, FALSE, $json, [], NULL, FALSE, $not_found],
      [403, 'permission.denied', $unprivileged, TRUE, $json, [], NULL, FALSE, $not_found],
      [403, 'workspace.forbidden', $staff, TRUE, $json, [], NULL, FALSE, $not_found],
      [404, 'application.not_found', $staff, TRUE, $json, [], NULL, TRUE, $not_found],
      [403, 'application.forbidden', $no_update, TRUE, $json, [], NULL, TRUE, $uuid],
      [400, 'request.invalid', $staff, TRUE, $json, $old + ['revision_id' => 12], NULL, TRUE, $uuid],
      [400, 'request.invalid', $staff, TRUE, $json, ['data' => ['x']] + $old, NULL, TRUE, $uuid],
      [400, 'request.invalid', $staff, TRUE, $json, ['expectedVersion' => NULL] + $old, NULL, TRUE, $uuid],
      [
        400, 'application.data_edit_reason_required', $staff, TRUE, $json,
        ['reason' => '<p> </p>'] + $old, NULL, TRUE, $uuid,
      ],
      [
        400, 'application.data_edit_reason_too_long', $staff, TRUE, $json,
        ['reason' => str_repeat('ü', 501)] + $old, NULL, TRUE, $uuid,
      ],
      [428, 'application.version_required', $staff, TRUE, $json, $valid, NULL, TRUE, $uuid],
      [409, 'application.version_conflict', $staff, TRUE, $json, $old, NULL, TRUE, $uuid],
    ] as [$status, $code, $account, $csrf, $media_type, $payload, $authorization, $office, $id]) {
      $request = Request::create($this->url($id, 'data', $office), 'PATCH', server: [
        'CONTENT_TYPE' => $media_type,
        'HTTP_ACCEPT' => $json,
        ...($authorization === NULL ? [] : ['HTTP_AUTHORIZATION' => $authorization]),
      ], content: json_encode((object) $payload, JSON_THROW_ON_ERROR));
      $this->assertError($status, $code, $this->request($request, $account, $csrf));
    }

    $database = $this->container->get('database');
    $backend = new DatabaseLockBackend($database);
    $this->useLockBackend($backend);
    $busy = new DatabaseLockBackend($database);
    $case_lock = Application::deletionLockName((int) $case->id());
    $this->assertTrue($busy->acquire($case_lock));
    try {
      $this->assertError(409, 'application.version_conflict', $this->write($case, $staff, $old));
      $this->assertError(423, 'application.locked', $this->write($case, $staff, $valid + ['expectedVersion' => $this->version($case)]));
      $this->assertError(400, 'request.invalid', $this->write($case, $staff, [
        'data' => ['message' => str_repeat('x', 1048576)],
        'expectedVersion' => $this->version($case),
      ] + $valid));
      $this->assertSame(423, $this->legacyWrite($case, $staff, 'Fiktiv')->getStatusCode());
    }
    finally {
      $busy->release($case_lock);
    }
    $this->assertSame($case->getRevisionId(), $this->reload($case)->getRevisionId());
    $numeric = Request::create($this->url((string) $case->id(), 'data'), 'PATCH', server: ['CONTENT_TYPE' => 'application/json']);
    $this->assertSame(404, $this->request($numeric, $staff, TRUE)->getStatusCode());
  }

  /**
   * Enforces the same serialized data size limit as the legacy endpoint.
   */
  public function testCorrectionSize(): void {
    [$case] = $this->createWorkflowCase();
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $value = str_repeat('x', 1048576);
    $response = $this->legacyWrite($case, $staff, $value);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('{"message":"Application data is too large.","error":{"message":"Application data is too large."}}', $response->getContent());
    foreach ([$this->version($case), str_repeat('a', 43)] as $version) {
      $this->assertError(400, 'request.invalid', $this->write($case, $staff, [
        'expectedVersion' => $version,
        'data' => ['message' => $value],
        'reason' => 'Fiktiv',
      ]));
    }
    $this->assertSame($case->getRevisionId(), $this->reload($case)->getRevisionId());
  }

  /**
   * A type refusal identifies a field without exposing the submitted value.
   */
  public function testTypeRefusalNamesField(): void {
    [$case] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->assertFieldRefusal($case, $staff, ['Fiktiver Privatwert'], NULL, 'type', 'Field "message" must be a string.');
  }

  /**
   * Both staff routes identify malformed strings as format errors.
   */
  #[DataProvider('invalidFormats')]
  public function testStaffFormat(array $field, string $message): void {
    [$case] = $this->createWorkflowCase(message_field: $field + ['privacy' => ['kind' => 'other_personal']]);
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->assertFieldRefusal($case, $staff, 'invalid', NULL, 'pattern', $message);
  }

  /**
   * Examples of strings that fail a declared format.
   */
  public static function invalidFormats(): iterable {
    yield 'telephone' => [['type' => 'tel'], 'Field "message" must be a valid phone number.'];
    yield 'postal' => [['format' => 'postal_code'], 'Field "message" must be a five-digit postal code.'];
    yield 'iban' => [['format' => 'iban'], 'Field "message" must be a valid IBAN.'];
  }

  /**
   * The same malformed integer is refused on both staff edit routes.
   */
  public function testInvalidInteger(): void {
    [$case] = $this->createWorkflowCase(message_field: ['type' => 'number', 'validation' => ['min' => 0, 'step' => 1]]);
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->assertFieldRefusal($case, $staff, '3sdsdsds', NULL, 'type', 'Field "message" must be numeric.');
    $this->assertFieldRefusal($case, $staff, '3.2', NULL, 'step', 'Field "message" does not match the required step.');
    $this->assertSame(200, $this->legacyWrite($case, $staff, ' 3,00 ')->getStatusCode());
    $this->assertSame('3.00', json_decode($this->reload($case)->getData(), TRUE)['message']);
  }

  /**
   * A required-field refusal identifies the zero-based repeatable entry.
   */
  public function testRequiredRefusalNamesRepeatableEntry(): void {
    [$case] = $this->createWorkflowCase(
      message_field: ['required' => TRUE, 'sensitive' => TRUE],
      message_entries: ['Fiktiver Wert eins', 'Fiktiver Wert zwei'],
    );
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->assertFieldRefusal($case, $staff, ['Fiktiver Wert eins', NULL], 1, 'required', 'Section "main", entry 1: Required field "message" is empty.');
  }

  /**
   * Asserts the v1 coordinates and the original legacy JSON for one refusal.
   */
  private function assertFieldRefusal(ApplicationInterface $case, UserInterface $staff, array|string $value, ?int $entry, string $reason, string $legacy_message): void {
    $response = $this->write($case, $staff, [
      'expectedVersion' => $this->version($case),
      'data' => ['message' => $value],
      'reason' => 'Fiktiver Grund',
    ]);
    $this->assertError(422, 'application.data_edit_invalid', $response);
    $payload = json_decode((string) $response->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertEquals((object) [
      'code' => 'application.data_edit_invalid',
      'message' => 'The corrected data does not match the submitted form.',
      'details' => [
        (object) [
          'field' => 'message',
          'section' => 'main',
          'entry' => $entry,
          'reason' => $reason,
        ],
      ],
    ], $payload->error);

    $legacy = $this->legacyWrite($case, $staff, $value);
    $this->assertSame(422, $legacy->getStatusCode());
    $expected = new JsonResponse(['message' => $legacy_message, 'error' => ['message' => $legacy_message]]);
    $this->assertSame($expected->getContent(), $legacy->getContent());
    $this->assertSame($case->getRevisionId(), $this->reload($case)->getRevisionId());
  }

  /**
   * Both routes validate against the pin and share the transfer rule.
   */
  public function testPinnedRevisionAndLegacyParity(): void {
    [$case] = $this->createWorkflowCase(message_field: ['validation' => ['maxLength' => 15]]);
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $form = $case->get('field_schema')->entity;
    $pinned = (int) $case->get('field_schema_revision_id')->value;
    $schema = json_decode($form->getSchema(), TRUE, 512, JSON_THROW_ON_ERROR);
    $schema['sections'][0]['fields'][0]['validation']['maxLength'] = 3;
    $form->set('field_workflow_status', 'draft')->set('status', FALSE)->save();
    $form->setSchema(json_encode($schema, JSON_THROW_ON_ERROR));
    $form->save();
    $this->assertNotSame($pinned, (int) $form->getRevisionId());

    $valid = ['expectedVersion' => $this->version($case), 'reason' => str_repeat('ü', 500)];
    $this->assertError(422, 'application.data_edit_invalid', $this->write($case, $staff, $valid + ['data' => ['message' => str_repeat('x', 16)]]));
    $this->assertError(422, 'application.data_edit_invalid', $this->write($case, $staff, $valid + ['data' => ['unknown' => 'Fiktiv']]));
    $saved = $this->write($case, $staff, $valid + ['data' => ['message' => 'Musterstadt']]);
    $current = $this->reload($case);
    $this->assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
    $this->assertSame([
      'data' => ['id' => $case->uuid()],
      'meta' => ['apiVersion' => '1.0', 'resource' => 'staffApplication', 'version' => $this->version($current)],
    ], json_decode((string) $saved->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $log = RevisionLog::decode((string) $current->getRevisionLogMessage());
    $this->assertContains('data_edited', $log['events']);
    $this->assertSame($valid['reason'], $log['message']);
    $this->assertSame((int) $staff->id(), (int) $current->getRevisionUserId());
    $this->assertSame($pinned, (int) $current->get('field_schema_revision_id')->value);
    $this->assertSame('{"message":"Musterstadt"}', $current->getData());

    $legacy = $this->legacyWrite($current, $staff, 'Beispielort');
    $current = $this->reload($current);
    $this->assertSame(200, $legacy->getStatusCode(), (string) $legacy->getContent());
    $this->assertSame('{"success":true,"revision_id":' . $current->getRevisionId() . '}', $legacy->getContent());
    $this->assertSame('{"message":"Beispielort"}', $current->getData());
    $this->assertSame('unknown', RevisionLog::decode((string) $current->getRevisionLogMessage())['authenticationMethod']);

    $database = $this->container->get('database');
    $database->schema()->createTable('beantragt_delivery_log', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'application_id' => ['type' => 'int'],
        'status' => ['type' => 'varchar', 'length' => 32],
        'attempts' => ['type' => 'int', 'default' => 0],
        'payload_sha256' => ['type' => 'varchar', 'length' => 64, 'default' => ''],
      ],
      'primary key' => ['id'],
    ]);
    $database->insert('beantragt_delivery_log')->fields(['application_id' => $case->id(), 'status' => 'queued'])->execute();
    $legacy = $this->legacyWrite($current, $staff, 'Musterstadt');
    $message = 'Application data cannot be corrected after a transfer has been planned.';
    $this->assertSame(409, $legacy->getStatusCode());
    $error = ['code' => 'application.data_edit_transfer_locked', 'message' => $message];
    $this->assertSame(json_encode(['message' => $message, 'error' => $error], JSON_THROW_ON_ERROR), $legacy->getContent());
    $this->assertError(409, 'application.data_edit_transfer_locked', $this->write($current, $staff, [
      'expectedVersion' => $this->version($current),
      'data' => ['message' => 'Musterstadt'],
      'reason' => 'Fiktiv',
    ]));
    $this->assertSame($current->getRevisionId(), $this->reload($current)->getRevisionId());
  }

  /**
   * Unflagged corrections require reveal access only on the v1 history route.
   */
  public function testUnflaggedHistoryRequiresRevealPermission(): void {
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    [$case] = $this->createWorkflowCase();
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $restricted = $this->createStaffAccount(permissions: array_diff(self::PERMISSIONS, ['view protected application data']));
    foreach (['Fiktiver Altwert', 'Fiktiver Neuwert'] as $value) {
      $this->assertSame(200, $this->legacyWrite($case, $staff, $value)->getStatusCode());
      $case = $this->reload($case);
    }

    $response = $this->history($case, $restricted);
    $this->assertError(403, 'application.forbidden', $response);
    $body = (string) $response->getContent();
    $this->assertStringNotContainsString('Fiktiver Grund', $body);
    $this->assertStringNotContainsString('Fiktiver Altwert', $body);

    $legacy = Request::create('/api/internal/staff/applications/' . $case->uuid()
      . '/events?jurisdiction=staff-api-city&organisation=staff-api-office&includeDataCorrections=1');
    $response = $this->request($legacy, $restricted);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $history = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['meta']['dataCorrections'];
    $this->assertCount(2, $history);
    $this->assertSame('Fiktiver Grund', $history[0]['reason']);
    $this->assertSame([['field' => 'message', 'oldValue' => 'Fiktiver Altwert', 'hadOldValue' => TRUE]], $history[0]['changes']);
    $audit = $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'l')
      ->condition('application_uuid', $case->uuid());
    $this->assertSame('0', (string) $audit->countQuery()->execute()->fetchField());
  }

  /**
   * History is scoped, paginated, audited and exposes only public identifiers.
   */
  public function testProtectedHistory(): void {
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    [$case] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS, group_roles: ['org-admin']);
    $restricted = $this->createStaffAccount(permissions: array_diff(self::PERMISSIONS, ['view protected application data']));
    $another_reader = $this->createStaffAccount(permissions: self::PERMISSIONS, group_roles: ['org-admin']);
    $basic = 'Basic ' . base64_encode($staff->getAccountName() . ':' . $staff->passRaw);
    $bad_cursor = '&before=12';

    $mixed = Request::create($this->url($case->uuid(), 'data-corrections') . $bad_cursor, server: ['HTTP_AUTHORIZATION' => $basic]);
    $this->assertError(400, 'auth.ambiguous', $this->request($mixed, $restricted));
    $this->assertError(403, 'workspace.forbidden', $this->request(Request::create($this->url($case->uuid(), 'data-corrections', FALSE) . $bad_cursor), $restricted));
    $this->assertError(404, 'application.not_found', $this->request(Request::create($this->url('10000000-0000-4000-8000-000000000001', 'data-corrections') . $bad_cursor), $restricted));
    $this->assertError(403, 'application.forbidden', $this->history($case, $restricted, $bad_cursor));
    $this->assertError(400, 'request.invalid', $this->history($case, $staff, $bad_cursor));
    $audit = $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'l')
      ->fields('l', ['channel'])->condition('application_uuid', $case->uuid())->orderBy('id');
    $this->assertSame([], $audit->execute()->fetchCol());

    for ($number = 1; $number <= 11; $number++) {
      $response = $this->write($case, $staff, [
        'expectedVersion' => $this->version($case),
        'data' => ['message' => "Fiktiver Wert $number"],
        'reason' => "Fiktiver Grund $number",
      ]);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $case = $this->reload($case);
    }
    $this->assertStringNotContainsString('Fiktiver Wert', (string) $case->getData());

    $detail_url = '/api/v1/staff/applications/' . $case->uuid() . '?jurisdiction=staff-api-city&organisation=staff-api-office';
    for ($read = 0; $read < 2; $read++) {
      $response = $this->request(Request::create($detail_url), $staff);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
    $this->assertSame(['staff_api', 'staff_api'], $audit->execute()->fetchCol());

    $response = $this->history($case, $staff);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $first = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('staffApplicationDataCorrections', $first['meta']['resource']);
    $this->assertCount(10, $first['data']);
    $entry = $first['data'][0];
    $this->assertSame(['id', 'timestamp', 'author', 'signInMethod', 'reason', 'changes'], array_keys($entry));
    $this->assertSame('unknown', $entry['signInMethod']);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $entry['id']);
    $this->assertFalse(ctype_digit($entry['id']));
    $this->assertSame(['id' => $staff->uuid(), 'name' => $staff->getDisplayName()], $entry['author']);
    $this->assertSame('Fiktiver Grund 11', $entry['reason']);
    $this->assertSame([['field' => 'message', 'before' => 'Fiktiver Wert 10', 'after' => 'Fiktiver Wert 11']], $entry['changes']);
    $this->assertSame(['staff_api', 'staff_api', 'admin_data_history'], $audit->execute()->fetchCol());
    $cursor = $first['meta']['nextBefore'];
    $next = '&before=' . rawurlencode($cursor);
    $this->assertError(400, 'request.invalid', $this->history($case, $another_reader, $next));
    $this->assertError(400, 'request.invalid', $this->history($case, $staff, '&before=invalid' . $cursor));
    $response = $this->history($case, $staff, $next);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $second = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertNull($second['meta']['nextBefore']);
    $this->assertCount(1, $second['data']);
    $this->assertSame([['field' => 'message', 'before' => NULL, 'after' => 'Fiktiver Wert 1']], $second['data'][0]['changes']);
    $this->assertSame(['staff_api', 'staff_api', 'admin_data_history', 'admin_data_history'], $audit->execute()->fetchCol());
  }

  /**
   * Checks both the locked case read and the contention fallback.
   */
  public static function caseLeaseOutcomes(): iterable {
    yield 'case lease acquired' => [FALSE];
    yield 'case lease busy' => [TRUE];
  }

  /**
   * A moved case loses E5 visibility before version or case lock disclosure.
   */
  #[DataProvider('caseLeaseOutcomes')]
  public function testDelegationWhileAcquiringTheCaseLease(bool $busy): void {
    [$case] = $this->createWorkflowCase();
    $jurisdiction = $this->organisation->get('field_jurisdiction')->entity;
    $staff = $this->createStaffAccount($jurisdiction, self::PERMISSIONS, ['jur-admin']);
    $destination = $this->createGroup([
      'type' => 'org',
      'label' => 'Fiktives Amt',
      'field_slug' => 'fiktives-amt',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $database = $this->container->get('database');
    $backend = new DatabaseLockBackend($database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lease = Application::deletionLockName((int) $case->id());
    $lock->method('release')->willReturnCallback($backend->release(...));
    $lock->method('acquire')->willReturnCallback(function (string $name, float $timeout) use ($backend, $database, $lease, $case, $destination, $busy): bool {
      if ($name === $lease) {
        $fields = [
          'field_organisation' => $destination->id(),
          'field_group' => $destination->id(),
          'changed' => $case->getChangedTime() + 1,
        ];
        $database->update('application')->fields($fields)->condition('id', $case->id())->execute();
        $database->update('application_revision')->fields($fields)->condition('revision_id', $case->getRevisionId())->execute();
        if ($busy) {
          return FALSE;
        }
      }
      return $backend->acquire($name, $timeout);
    });
    $this->useLockBackend($lock);

    $this->assertError(404, 'application.not_found', $this->write($case, $staff, [
      'expectedVersion' => $this->version($case),
      'data' => ['message' => 'Fiktiv'],
      'reason' => 'Fiktiv',
    ]));
    $this->assertSame('{}', $this->reload($case)->getData());
    $this->assertTrue($backend->lockMayBeAvailable('beantragt_application.versioned_write.' . $case->uuid()));
  }

  /**
   * Provides changes to the account while a write is waiting.
   */
  public static function accessRevocations(): iterable {
    yield 'write role removed' => [FALSE, 403, 'application.forbidden'];
    yield 'account deleted' => [TRUE, 401, 'auth.required'];
  }

  /**
   * A cached permission is checked again before the version can be disclosed.
   */
  #[DataProvider('accessRevocations')]
  public function testAccessRevokedWhileAcquiringTheCaseLease(bool $delete_account, int $status, string $code): void {
    [$case] = $this->createWorkflowCase();
    $staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $write_role = current(array_diff($staff->getRoles(), ['case_worker', 'authenticated']));
    $this->assertIsString($write_role);
    $database = $this->container->get('database');
    $backend = new DatabaseLockBackend($database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lease = Application::deletionLockName((int) $case->id());
    $lock->method('release')->willReturnCallback($backend->release(...));
    $lock->method('acquire')->willReturnCallback(function (string $name, float $timeout) use ($backend, $database, $lease, $staff, $write_role, $delete_account): bool {
      if ($name === $lease) {
        $query = $delete_account
          ? $database->delete('users')->condition('uid', $staff->id())
          : $database->delete('user__roles')->condition('entity_id', $staff->id())->condition('roles_target_id', $write_role);
        $this->assertSame(1, $query->execute());
      }
      return $backend->acquire($name, $timeout);
    });
    $this->useLockBackend($lock);

    $this->assertError($status, $code, $this->write($case, $staff, [
      'expectedVersion' => str_repeat('a', 43),
      'data' => ['message' => 'Fiktiv'],
      'reason' => 'Fiktiv',
    ]));
    $this->assertSame($case->getRevisionId(), $this->reload($case)->getRevisionId());
    $this->assertTrue($backend->lockMayBeAvailable($lease));
    $this->assertTrue($backend->lockMayBeAvailable('beantragt_application.versioned_write.' . $case->uuid()));
  }

  /**
   * Installs the same test lock backend for both write paths.
   */
  private function useLockBackend(LockBackendInterface $backend): void {
    $database = $this->container->get('database');
    $lock = new ApplicationDependentMutationLock($this->entityTypeManager(), $backend, $database);
    $this->container->set('beantragt_application.dependent_mutation_lock', $lock);
    $this->container->set('beantragt_application.staff_application_version', new StaffApplicationVersion($lock, $database));
  }

  /**
   * Sends a versioned correction.
   */
  private function write(ApplicationInterface $case, UserInterface $staff, array $payload): Response {
    return $this->request(Request::create($this->url($case->uuid(), 'data'), 'PATCH', server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => 'application/json',
    ], content: json_encode($payload, JSON_THROW_ON_ERROR)), $staff, TRUE);
  }

  /**
   * Sends a correction with the original admin contract.
   */
  private function legacyWrite(ApplicationInterface $case, UserInterface $staff, string|array $message): Response {
    return $this->request(Request::create('/api/admin/applications/' . $case->id() . '/data?_format=json', 'PATCH', server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => 'application/json',
    ], content: json_encode([
      'data' => ['message' => $message],
      'reason' => 'Fiktiver Grund',
      'expected_changed' => $case->getChangedTime(),
    ], JSON_THROW_ON_ERROR)), $staff, TRUE);
  }

  /**
   * Reads a page of corrections using the staff session.
   */
  private function history(ApplicationInterface $case, UserInterface $staff, string $query = ''): Response {
    return $this->request(Request::create($this->url($case->uuid(), 'data-corrections') . $query), $staff);
  }

  /**
   * Checks an ordered error in the standard private envelope.
   */
  private function assertError(int $status, string $code, Response $response): void {
    $body = (string) $response->getContent();
    $this->assertSame($status, $response->getStatusCode(), "$code: $body");
    $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($code, $payload['error']['code']);
    $this->assertSame(['apiVersion' => '1.0'], $payload['meta']);
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
  }

  /**
   * Builds a URL in the case's normal or jurisdiction-only workspace.
   */
  private function url(string $id, string $path, bool $office = TRUE): string {
    return "/api/v1/staff/applications/$id/$path?jurisdiction=staff-api-city" . ($office ? '&organisation=staff-api-office' : '');
  }

  /**
   * Reads the persisted default revision.
   */
  private function reload(ApplicationInterface $case): ApplicationInterface {
    $current = $this->entityTypeManager()->getStorage('application')->loadUnchanged($case->id());
    $this->assertInstanceOf(ApplicationInterface::class, $current);
    return $current;
  }

  /**
   * Gets the optimistic concurrency token for a fixture.
   */
  private function version(ApplicationInterface $case): string {
    return $this->container->get('beantragt_application.staff_application_version')->issue($case);
  }

}
