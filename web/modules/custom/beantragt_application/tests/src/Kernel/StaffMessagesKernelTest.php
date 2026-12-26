<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\beantragt_application\Entity\Application;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\AttachmentScanResult;
use Drupal\beantragt_application\Service\AttachmentScanService;
use Drupal\beantragt_application\Service\AttachmentScanServiceInterface;
use Drupal\beantragt_application\Service\ConfirmedApplicationMailbox;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\beantragt_workflow\Event\WorkflowTransitionEvent;
use Drupal\Core\Database\Database;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises the staff message contract through Drupal's HTTP kernel.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffMessagesKernelTest extends StaffApiKernelTestBase {

  use StaffMessageFilesTrait {
    register as private registerMessageFiles;
  }

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_comment', 'beantragt_workflow', 'beantragt_notification', 'language'];

  private const WORKSPACE = '?jurisdiction=staff-api-city&organisation=staff-api-office';
  private const LEGACY_PATH = '/api/comments/';
  private const PERMISSIONS = [
    'view published application entities',
    'view application_comment entities',
    'create application_comment entities',
  ];

  /**
   * The confirmed application under test.
   */
  private ApplicationInterface $application;

  /**
   * The UUID of the governing request-information status.
   */
  private string $requestInfoStatus;

  /**
   * The acting staff user's cookie session.
   */
  private UserInterface $staff;

  /**
   * Base URI of the application being discussed.
   */
  private string $path;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $this->registerMessageFiles($container);
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    $this->prepareMessageFiles();
    $this->container->set('beantragt_notification.mailer', $this->createMock(NotificationMailer::class));
    [$this->application, $statuses] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE], request_info: TRUE);
    $this->requestInfoStatus = $statuses['nachforderung_offen']->uuid();
    $this->path = '/api/v1/staff/applications/' . $this->application->uuid();
    $this->staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
  }

  /**
   * Legacy Basic authentication is attributed on a status-changing comment.
   */
  public function testLegacyBasicMessageRecordsSignIn(): void {
    $event_sign_in = NULL;
    $this->container->get('event_dispatcher')->addListener(WorkflowTransitionEvent::TRANSITION, function (WorkflowTransitionEvent $event) use (&$event_sign_in): void {
      $event_sign_in = $event->getSignIn();
    });
    $request = Request::create(self::LEGACY_PATH . $this->application->uuid(), 'POST', server: [
      'HTTP_ACCEPT' => 'application/json',
      'CONTENT_TYPE' => 'application/json',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($this->staff->getAccountName() . ':' . $this->staff->passRaw),
      'HTTP_X_SIGN_IN_METHOD' => 'sso',
    ], content: json_encode(['body' => 'Fiktive Rückfrage', 'signInMethod' => 'sso'], JSON_THROW_ON_ERROR));
    $response = $this->request($request, NULL);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertTrue($data['statusChanged']);
    $this->assertSame('staff', $data['authorRole']);
    $this->assertArrayNotHasKey('signInMethod', $data);
    $case = $this->entityTypeManager()->getStorage('application')->loadUnchanged($this->application->id());
    $log = json_decode((string) $case->getRevisionLogMessage(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertContains('comment_request_info', $log['events']);
    $this->assertSame('basic', $log['authenticationMethod']);
    $this->assertSame((int) $this->staff->id(), (int) $case->getRevisionUserId());
    $this->assertSame(['signInMethod' => 'basic'], $event_sign_in);
  }

  /**
   * Replays the exact response without resending mail or changing status twice.
   */
  public function testPublicMessageAndIdempotency(): void {
    $mail = $this->createMock(NotificationMailer::class);
    $mail->expects($this->exactly(2))->method('sendCitizenNotification')->with(
      $this->isInstanceOf(ApplicationInterface::class),
      'application_comment_staff',
    );
    $this->container->set('beantragt_notification.mailer', $mail);
    $body = ['visibility' => 'public', 'text' => '  <b>Fiktive Rückfrage</b>  '];
    $request = $this->messageRequest($body, 'A');
    $created = $this->request($request, $this->staff, TRUE, [
      'beantragt_passwordless.last_login' => ['uid' => $this->staff->id(), 'method' => 'code'],
    ]);
    $result = $this->data($created, 201);
    $this->assertTrue($result['statusChanged']);
    $this->assertSame($this->requestInfoStatus, $result['statusId']);
    $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $result['id']);

    $application = $this->entityTypeManager()->getStorage('application')->loadUnchanged($this->application->id());
    $revision = json_decode((string) $application->getRevisionLogMessage(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertContains('comment_request_info', $revision['events']);
    $this->assertSame('code', $revision['authenticationMethod']);
    $this->assertSame((int) $this->staff->id(), (int) $application->getRevisionUserId());

    $replay = $this->request($this->messageRequest(array_reverse($body, TRUE), 'A'), $this->staff, TRUE);
    $this->assertSame(201, $replay->getStatusCode());
    $this->assertSame($created->getContent(), $replay->getContent());
    $this->assertError(409, 'request.idempotency_conflict', $this->request($this->messageRequest(['text' => 'Geändert.'] + $body, 'A'), $this->staff, TRUE));
    $this->assertError(403, 'permission.denied', $this->request($this->messageRequest($body, 'A'), $this->createStaffAccount(), TRUE));

    $list = $this->data($this->get('/messages'), 200);
    $this->assertCount(1, $list);
    $this->assertSame($result['id'], $list[0]['id']);
    $this->assertSame('Fiktive Rückfrage', $list[0]['body']);
    $this->assertSame('staff', $list[0]['authorRole']);
    $this->assertSame(['id' => $this->staff->uuid(), 'name' => $this->staff->getDisplayName()], $list[0]['author']);
    $store = $this->container->get('beantragt_application.public_idempotency_store')->getAll();
    $this->assertCount(1, $store);
    $this->assertSame(['payloadHash', 'id', 'httpStatus', 'statusId'], array_keys(reset($store)));
    $this->assertStringNotContainsString('Rückfrage', json_encode($store, JSON_THROW_ON_ERROR));

    $second = $this->data($this->request($this->messageRequest($body, 'B'), $this->staff, TRUE), 201);
    $this->assertFalse($second['statusChanged']);
    $this->assertNull($second['statusId']);
    $this->assertSame($application->getRevisionId(), $this->entityTypeManager()->getStorage('application')->loadUnchanged($application->id())->getRevisionId());
  }

  /**
   * Internal note reads and writes require staff view even for applicants.
   */
  public function testApplicantViewDoesNotGrantInternalNoteAccess(): void {
    $applicant_permissions = [
      'view own application entities',
      'view unpublished application entities',
      'view application_comment entities',
      'create application_comment entities',
    ];
    $uid_owner = $this->createStaffAccount(permissions: $applicant_permissions);
    $mailbox_owner = $this->createStaffAccount(permissions: $applicant_permissions);
    $mailbox = $this->createMock(ConfirmedApplicationMailbox::class);
    $mailbox->method('allowsRead')->willReturnCallback(
      static fn (ApplicationInterface $application, AccountInterface $account): bool => $account->id() === $mailbox_owner->id(),
    );
    $this->container->set('beantragt_application.confirmed_mailbox', $mailbox);
    $this->entityTypeManager()->clearCachedDefinitions();

    $body = ['visibility' => 'internal', 'text' => 'Fiktive Notiz'];
    $this->application->setOwnerId((int) $this->staff->id())->save();
    $this->data($this->request($this->messageRequest($body, 'A'), $this->staff, TRUE), 201);
    $this->assertSame('internal', $this->data($this->get('/messages'), 200)[0]['visibility']);
    $this->application->setOwnerId((int) $uid_owner->id())->save();

    $legacy_path = self::LEGACY_PATH . $this->application->uuid();
    foreach ([$uid_owner, $mailbox_owner] as $account) {
      $this->assertTrue($this->application->access('view', $account));
      $this->assertSame([], $this->data($this->get('/messages', $account), 200));
      $legacy_list = $this->request(Request::create($legacy_path), $account);
      $this->assertSame(200, $legacy_list->getStatusCode());
      $this->assertSame('{"data":[]}', $legacy_list->getContent());
      $this->assertError(403, 'application.forbidden', $this->request($this->messageRequest($body, 'A'), $account, TRUE));
      $legacy = Request::create($legacy_path, 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
      ], content: '{"visibility":"internal","body":"Fiktive Notiz"}');
      $this->assertSame(403, $this->request($legacy, $account, TRUE)->getStatusCode());
    }
    $this->assertSame(1, $this->commentCount());
  }

  /**
   * Claims all receipts together and binds downloads to both nested UUIDs.
   */
  public function testReceiptLifecycleAndDownload(): void {
    $upload = $this->upload('.nachweis.pdf');
    $first = $this->data($upload, 201);
    $second = $this->data($this->upload(), 201);
    $this->assertNotSame($first['id'], $second['id']);
    $this->assertSame('nachweis.pdf', $first['filename']);
    $issued = strtotime((string) $upload->headers->get('Date'));
    $this->assertEqualsWithDelta(21600, strtotime($first['expiresAt']) - $issued, 2);
    $storage = $this->entityTypeManager()->getStorage('application_attachment');
    $matches = $storage->loadByProperties(['uuid' => $first['id']]);
    $receipt = reset($matches);
    $file = $receipt->get('field_file')->entity;
    $this->assertSame($file->getFilename(), $first['filename']);
    $this->assertTrue($file->isTemporary());
    $this->assertStringStartsWith('private://staff_message_attachments/', $file->getFileUri());
    $stored = file_get_contents($file->getFileUri());
    $this->assertStringStartsWith("BTF\x01\x01", $stored);
    $this->assertStringNotContainsString(self::MESSAGE_PDF, $stored);
    $this->assertSame(strlen(self::MESSAGE_PDF) + 89, (int) $file->getSize());
    $this->assertSame(strlen(self::MESSAGE_PDF), (int) $receipt->get('field_size')->value);
    $this->assertSame(0, $this->commentCount());

    $body = ['visibility' => 'internal', 'text' => '', 'attachments' => [$first['id']]];
    $other = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($body, 'A'), $other, TRUE));
    $invalid = ['attachments' => [$first['id'], '12400000-0000-4000-8000-000000000001']] + $body;
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($invalid, 'A'), $this->staff, TRUE));
    $other_case = $this->application->createDuplicate();
    $other_case->set('field_reference_number', NULL)->save();
    $other_path = '/api/v1/staff/applications/' . $other_case->uuid();
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($body, 'A', $other_path), $this->staff, TRUE));
    $duplicate = ['attachments' => [$first['id'], $first['id']]] + $body;
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($duplicate, 'A'), $this->staff, TRUE));
    $this->assertSame('uploaded', $storage->loadUnchanged($receipt->id())->get('field_upload_status')->value);
    $this->assertSame(0, $this->commentCount());

    $created = $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE);
    $note = $this->data($created, 201);
    $this->assertFalse($note['statusChanged']);
    $this->assertSame('claimed', $storage->loadUnchanged($receipt->id())->get('field_upload_status')->value);
    $this->assertTrue($this->entityTypeManager()->getStorage('file')->loadUnchanged($file->id())->isPermanent());
    $this->assertSame($created->getContent(), $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE)->getContent());
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($body, 'B'), $this->staff, TRUE));

    $listed = $this->data($this->get('/messages'), 200);
    $this->assertSame('internal', $listed[0]['visibility']);
    $this->assertSame('staff', $listed[0]['authorRole']);
    $this->assertSame('', $listed[0]['body']);
    $attachment = $listed[0]['attachments'][0];
    $this->assertSame([
      'id' => $file->uuid(),
      'filename' => 'nachweis.pdf',
      'mimeType' => 'application/pdf',
      'size' => strlen(self::MESSAGE_PDF),
    ], $attachment);
    $download = '/messages/' . $note['id'] . '/attachments/' . $attachment['id'] . '/file';
    $response = $this->get($download);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    $this->assertSame('attachment; filename=nachweis.pdf', $response->headers->get('Content-Disposition'));
    $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertSame(self::MESSAGE_PDF, $response->getContent());
    $this->assertSame((string) strlen(self::MESSAGE_PDF), $response->headers->get('Content-Length'));
    $download_path = $this->path . $download . self::WORKSPACE;
    $range = $this->request(Request::create($download_path, server: ['HTTP_RANGE' => 'bytes=0-3']), $this->staff);
    $this->assertSame(200, $range->getStatusCode());
    $this->assertFalse($range->headers->has('Content-Range'));
    $this->assertSame(self::MESSAGE_PDF, $range->getContent());
    $head_request = Request::create($download_path, 'HEAD');
    // These kernel fixtures call http_kernel directly. DrupalKernel::handle
    // prepares the HTTP response after the same kernel returns it.
    $head = $this->request($head_request, $this->staff)->prepare($head_request);
    $this->assertSame(200, $head->getStatusCode());
    $this->assertSame((string) strlen(self::MESSAGE_PDF), $head->headers->get('Content-Length'));
    $this->assertSame('', $head->getContent());
    $this->assertError(404, 'attachment.not_found', $this->get(str_replace($note['id'], $second['id'], $download)));
    $this->assertError(404, 'attachment.not_found', $this->get(str_replace($attachment['id'], $second['id'], $download)));

    $matches = $storage->loadByProperties(['uuid' => $second['id']]);
    $unclaimed = reset($matches);
    $second_file = $unclaimed->get('field_file')->entity;
    $this->assertNotSame($file->getFileUri(), $second_file->getFileUri());
    $this->assertSame($second_file->getFilename(), $second['filename']);
    $unclaimed->set('field_claim_expires', 1)->save();
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest(['attachments' => [$second['id']]] + $body, 'C'), $this->staff, TRUE));

    $citizen = $this->createUser(['view application_comment entities']);
    $this->application->setOwnerId((int) $citizen->id())->save();
    $legacy_path = self::LEGACY_PATH . $this->application->uuid();
    $legacy_list = $this->request(Request::create($legacy_path), $citizen);
    $this->assertSame(200, $legacy_list->getStatusCode());
    $this->assertSame('{"data":[]}', $legacy_list->getContent());
    $legacy_download = Request::create($legacy_path . '/attachments/' . $attachment['id'] . '/download');
    $this->assertSame(404, $this->request($legacy_download, $citizen)->getStatusCode());
    $this->assertError(403, 'auth.unsupported_profile', $this->get($download, $citizen));
    $this->assertSame(403, $this->request(Request::create('/system/files/' . substr($file->getFileUri(), strlen('private://'))), $this->staff)->getStatusCode());

    $stored[-1] = chr(ord($stored[-1]) ^ 1);
    $this->assertSame(strlen($stored), file_put_contents($file->getFileUri(), $stored));
    $corrupt = $this->get($download);
    $this->assertError(404, 'attachment.not_found', $corrupt);
    $this->assertStringNotContainsString(self::MESSAGE_PDF, (string) $corrupt->getContent());
  }

  /**
   * Reverts receipt and file changes when comment creation fails.
   */
  public function testMessageSaveRollsBackTheClaim(): void {
    $receipt_id = $this->data($this->upload(), 201)['id'];
    $storage = $this->entityTypeManager()->getStorage('application_attachment');
    $matches = $storage->loadByProperties(['uuid' => $receipt_id]);
    $receipt = reset($matches);
    $file_id = $receipt->get('field_file')->target_id;
    $mail = $this->createMock(NotificationMailer::class);
    $mail->method('sendCitizenNotification')->willThrowException(new \RuntimeException('Test notification failure.'));
    $this->container->set('beantragt_notification.mailer', $mail);
    $body = ['visibility' => 'public', 'text' => '', 'attachments' => [$receipt_id]];
    $response = $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE);
    $this->assertError(500, 'comment.save_failed', $response);
    $this->assertSame('uploaded', $storage->loadUnchanged($receipt->id())->get('field_upload_status')->value);
    $this->assertTrue($this->entityTypeManager()->getStorage('file')->loadUnchanged($file_id)->isTemporary());
    $this->assertSame(0, $this->commentCount());
    $this->container->set('beantragt_notification.mailer', $this->createMock(NotificationMailer::class));
    $this->data($this->request($this->messageRequest($body, 'B'), $this->staff, TRUE), 201);
  }

  /**
   * Rolls back the batch if a receipt expires during the request.
   */
  public function testReceiptExpiresDuringRequest(): void {
    $request_time = $now = time();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn($request_time);
    $clock->method('getCurrentTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    $this->container->set('datetime.time', $clock);

    $valid = $this->data($this->upload(), 201);
    $expired = $this->data($this->upload(), 201);
    $storage = $this->entityTypeManager()->getStorage('application_attachment');
    $receipt = array_values($storage->loadByProperties(['uuid' => $expired['id']]))[0];
    $receipt->set('field_claim_expires', $request_time + 1)->save();
    $now = $request_time + 1;

    $body = ['visibility' => 'internal', 'text' => '', 'attachments' => [$valid['id'], $expired['id']]];
    $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE));
    $this->assertSame(0, $this->commentCount());
    $attachments = $storage->loadByProperties(['uuid' => [$valid['id'], $expired['id']]]);
    $this->assertCount(2, $attachments);
    foreach ($attachments as $attachment) {
      $this->assertSame('uploaded', $attachment->get('field_upload_status')->value);
      $this->assertTrue($attachment->get('field_file')->entity->isTemporary());
    }
  }

  /**
   * A competing request can consume a receipt only once across DB snapshots.
   */
  public function testConcurrentReceiptClaimsUseReceiptOnce(): void {
    $database = $this->container->get('database');
    if ($database->databaseType() !== 'mysql' || !function_exists('pcntl_fork')) {
      $this->markTestSkipped('Requires InnoDB locking reads and independent PHP processes.');
    }
    $receipt = $this->data($this->upload(), 201);
    $body = ['visibility' => 'internal', 'text' => '', 'attachments' => [$receipt['id']]];
    $isolation = $database->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('transaction_isolation', 'tx_isolation')")->fetchField(1);
    $database->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $outer = $database->startTransaction();
    $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $this->assertIsArray($sockets);
    [$parent, $child] = $sockets;
    stream_set_timeout($parent, 10);
    try {
      // Keep this transaction open across the competing request's commit.
      $state = $database->select('application_attachment', 'receipt')
        ->fields('receipt', ['field_upload_status'])
        ->condition('uuid', $receipt['id']);
      $this->assertSame('uploaded', $state->execute()->fetchField());
      $pid = pcntl_fork();
      $this->assertNotSame(-1, $pid);
      if ($pid === 0) {
        fclose($parent);
        $this->claimReceiptOnIndependentConnection($child, $body);
      }
      fclose($child);
      try {
        $result = fgets($parent);
        $this->assertSame("201\n", $result, (string) $result);
        $this->assertSame('uploaded', $state->execute()->fetchField());
        $this->assertError(422, 'attachment.claim_invalid', $this->request($this->messageRequest($body, 'B'), $this->staff, TRUE));
        $outer->commitOrRelease();
      }
      finally {
        pcntl_waitpid($pid, $status);
      }
    }
    finally {
      fclose($parent);
      unset($outer);
      $database->query('SET SESSION TRANSACTION ISOLATION LEVEL ' . str_replace('-', ' ', $isolation));
    }
    $this->assertSame('claimed', $state->execute()->fetchField());
    $this->assertSame(1, $this->commentCount());
  }

  /**
   * Sends the competing request through a kernel with its own connection.
   *
   * @param resource $socket
   *   The pipe for the response status.
   * @param array<string, mixed> $body
   *   The staff message payload.
   */
  private function claimReceiptOnIndependentConnection($socket, array $body): never {
    try {
      // Keep the inherited connection alive without using it in the child.
      $options = Database::getConnectionInfo()['default'];
      Database::renameConnection('default', 'staff_receipt_inherited');
      Database::addConnectionInfo('default', 'default', $options);
      $modules = $this->container->get('module_handler')->getModuleList();
      $kernel = new DrupalKernel('testing', $this->classLoader, FALSE);
      $kernel->setSitePath($this->siteDirectory);
      $kernel->updateModules($modules, $modules);
      $kernel->boot();
      $this->container = $kernel->getContainer();
      unset($this->entityTypeManager);
      $this->setSetting('file_private_path', $this->nativePrivateRoot);
      $this->container->set('beantragt_application.attachment_scanner', new AttachmentScanService());
      $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
      $response = $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE);
      fwrite($socket, $response->getStatusCode() === 201 ? "201\n" : $response->getStatusCode() . ' ' . $response->getContent() . "\n");
    }
    catch (\Throwable $exception) {
      fwrite($socket, $exception::class . ': ' . $exception->getMessage() . "\n");
    }
    fclose($socket);
    // The parent owns teardown, including the database and its connection.
    posix_kill(getmypid(), SIGKILL);
    exit(1);
  }

  /**
   * Protects and audits applicant author information on every reveal.
   */
  public function testProtectedApplicantAuthor(): void {
    $citizen = $this->createUser();
    $comment = $this->entityTypeManager()->getStorage('application_comment')->create([
      'field_application' => $this->application->id(),
      'field_body' => 'Fiktive Antwort',
      'field_author_role' => 'citizen',
      'field_visibility' => 'public',
      'uid' => $citizen->id(),
      'status' => 1,
    ]);
    $comment->save();

    $redacted = $this->data($this->get('/messages'), 200)[0];
    $this->assertSame('citizen', $redacted['authorRole']);
    $this->assertNull($redacted['author']);
    $authorized = $this->createStaffAccount(permissions: [...self::PERMISSIONS, 'view protected application data']);
    for ($i = 0; $i < 2; $i++) {
      $result = $this->data($this->get('/messages', $authorized), 200);
      $this->assertSame(['id' => $citizen->uuid(), 'name' => $citizen->getDisplayName()], $result[0]['author']);
    }
    $count = $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'l')
      ->condition('channel', 'staff_message_authors')->countQuery()->execute()->fetchField();
    $this->assertSame(2, (int) $count);
  }

  /**
   * Checks strict input and the precedence of route, case and body failures.
   */
  public function testWriteErrors(): void {
    $staff_without_permission = $this->createStaffAccount();
    $invalid = ['visibility' => 'internal', 'text' => 'Simulierte Notiz', 'authorRole' => 'staff'];
    $request = $this->messageRequest($invalid);
    $request->headers->set('Content-Type', 'text/plain');
    $this->assertError(415, 'request.unsupported_media_type', $this->request($request, $staff_without_permission));
    $this->assertError(403, 'csrf.invalid', $this->request($this->messageRequest($invalid), $staff_without_permission));
    $this->assertError(403, 'permission.denied', $this->request($this->messageRequest($invalid), $staff_without_permission, TRUE));
    $this->assertError(404, 'application.not_found', $this->request($this->messageRequest($invalid, path: '/api/v1/staff/applications/12400000-0000-4000-8000-000000000001'), $this->staff, TRUE));
    $this->assertError(400, 'request.invalid', $this->request($this->messageRequest($invalid), $this->staff, TRUE));
    foreach ([
      ['text' => ' <b> </b> '],
      ['text' => str_repeat('ü', 5001)],
      ['text' => 'Notiz', 'attachments' => [1]],
    ] as $fields) {
      $this->assertError(400, 'request.invalid', $this->request($this->messageRequest($fields + ['visibility' => 'internal'], 'A'), $this->staff, TRUE));
    }
    $valid = ['visibility' => 'internal', 'text' => 'Fiktive Notiz'];
    $this->assertError(400, 'request.idempotency_key_required', $this->request($this->messageRequest($valid), $this->staff, TRUE));
    $this->assertError(400, 'request.invalid', $this->upload(fields: ['unknown' => 'value']));
    $this->assertError(422, 'attachment.unsupported_file_type', $this->upload(name: 'nachweis.txt'));
    $this->assertError(422, 'attachment.mime_mismatch', $this->upload(name: 'nachweis.png'));

    $lock = new DatabaseLockBackend($this->container->get('database'));
    $lock_name = Application::deletionLockName((int) $this->application->id());
    $this->assertTrue($lock->acquire($lock_name));
    try {
      $this->assertError(423, 'application.locked', $this->request($this->messageRequest($valid, 'A'), $this->staff, TRUE));
      $this->assertError(423, 'application.locked', $this->upload());
    }
    finally {
      $lock->release($lock_name);
    }
    $this->data($this->request($this->messageRequest($valid, 'A'), $this->staff, TRUE), 201);
  }

  /**
   * Refuses a case moved out of the selected workspace before receipt checks.
   */
  public function testCaseMovesBeforeLockAcquisition(): void {
    $destination = $this->createGroup([
      'type' => 'org',
      'label' => 'Fiktives Amt',
      'field_slug' => 'fiktives-amt',
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
    ]);
    $database = $this->container->get('database');
    $backend = new DatabaseLockBackend($database);
    $lock = $this->createMock(LockBackendInterface::class);
    $lease = Application::deletionLockName((int) $this->application->id());
    $lock->method('release')->willReturnCallback($backend->release(...));
    $lock->method('acquire')->willReturnCallback(function (string $name, float $timeout) use ($backend, $database, $lease, $destination): bool {
      if ($name === $lease) {
        $fields = [
          'field_organisation' => $destination->id(),
          'field_group' => $destination->id(),
          'changed' => $this->application->getChangedTime() + 1,
        ];
        $database->update('application')->fields($fields)->condition('id', $this->application->id())->execute();
        $database->update('application_revision')->fields($fields)->condition('revision_id', $this->application->getRevisionId())->execute();
      }
      return $backend->acquire($name, $timeout);
    });
    $case_lock = new ApplicationDependentMutationLock($this->entityTypeManager(), $lock, $database);
    $this->container->set('beantragt_application.dependent_mutation_lock', $case_lock);
    $body = [
      'visibility' => 'internal',
      'text' => '',
      'attachments' => ['12400000-0000-4000-8000-000000000001'],
    ];
    $this->assertError(404, 'application.not_found', $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE));
    $this->assertSame(0, $this->commentCount());
    $this->assertTrue($backend->lockMayBeAvailable($lease));
  }

  /**
   * Rejects oversized and quarantined files before issuing a receipt.
   */
  public function testUploadValidation(): void {
    $scanner = $this->createMock(AttachmentScanServiceInterface::class);
    $scanner->expects($this->once())->method('scan')->willReturn(new AttachmentScanResult(AttachmentScanResult::STATUS_QUARANTINED));
    $this->container->set('beantragt_application.attachment_scanner', $scanner);
    $this->assertError(422, 'attachment.file_too_large', $this->upload(bytes: str_pad(self::MESSAGE_PDF, 10485761, ' ')));
    $this->assertError(422, 'attachment.quarantined', $this->upload());
    $this->assertSame(0, (int) $this->entityTypeManager()->getStorage('application_attachment')->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * Shares the legacy flood budget without charging completed replays.
   */
  public function testSharedFloodBudget(): void {
    $body = ['visibility' => 'internal', 'text' => 'Fiktive Notiz'];
    $created = $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE);
    $this->data($created, 201);
    for ($i = 0; $i < 19; $i++) {
      $legacy = Request::create(self::LEGACY_PATH . $this->application->uuid(), 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
      ], content: '{"visibility":"internal","body":"Fiktive Notiz"}');
      $response = $this->request($legacy, $this->staff, TRUE);
      $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
      $this->assertIsInt(json_decode($response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data']['id']);
    }
    $this->assertSame($created->getContent(), $this->request($this->messageRequest($body, 'A'), $this->staff, TRUE)->getContent());
    $limited = $this->request($this->messageRequest($body, 'B'), $this->staff, TRUE);
    $this->assertError(429, 'rate_limited', $limited);
    $this->assertSame('60', $limited->headers->get('Retry-After'));
    $another_staff = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->data($this->request($this->messageRequest($body, 'B'), $another_staff, TRUE), 201);
  }

  /**
   * Sends a scoped read using the given or default account.
   */
  private function get(string $suffix, ?UserInterface $account = NULL): Response {
    return $this->request(Request::create($this->path . $suffix . self::WORKSPACE, server: [
      'HTTP_ACCEPT' => 'application/json',
    ]), $account ?? $this->staff);
  }

  /**
   * Builds a strict staff message request with an optional replay key.
   */
  private function messageRequest(array $body, ?string $key = NULL, ?string $path = NULL): Request {
    $request = Request::create(($path ?? $this->path) . '/messages' . self::WORKSPACE, 'POST', server: [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode($body, JSON_THROW_ON_ERROR));
    if ($key !== NULL) {
      $request->headers->set('Idempotency-Key', str_repeat($key, 32));
    }
    return $request;
  }

  /**
   * Sends a multipart file upload using the current staff session.
   */
  private function upload(string $name = 'nachweis.pdf', array $fields = [], string $bytes = self::MESSAGE_PDF): Response {
    return $this->request(Request::create($this->path . '/message-attachments' . self::WORKSPACE, 'POST', $fields, files: [
      'file' => $this->fixtureUpload($name, $bytes),
    ], server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=fixture']), $this->staff, TRUE);
  }

  /**
   * Asserts a success and extracts the v1 data projection.
   */
  private function data(Response $response, int $status): array {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $payload = json_decode($response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('1.0', $payload['meta']['apiVersion']);
    return $payload['data'];
  }

  /**
   * Asserts a private staff v1 error and its code.
   */
  private function assertError(int $status, string $code, Response $response): void {
    $body = (string) $response->getContent();
    $this->assertSame($status, $response->getStatusCode(), $body);
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $payload = json_decode($body, TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame($code, $payload['error']['code']);
  }

  /**
   * Counts persisted comment entities.
   */
  private function commentCount(): int {
    return (int) $this->entityTypeManager()->getStorage('application_comment')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

}
