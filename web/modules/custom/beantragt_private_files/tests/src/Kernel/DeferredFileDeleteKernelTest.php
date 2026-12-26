<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_private_files\Kernel;

use Drupal\beantragt_application\Controller\ApplicationAttachmentApiController;
use Drupal\beantragt_application\Entity\ApplicationAttachment;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_delivery\Service\ExternalResponseRepository;
use Drupal\beantragt_docgen\Service\DocgenSettingsRepository;
use Drupal\beantragt_docgen\Service\DocumentRepository;
use Drupal\beantragt_nachreichung\Repository\EingangRepository;
use Drupal\beantragt_nachreichung\Repository\NachforderungRepository;
use Drupal\beantragt_nachreichung\Repository\NachreichungEventLog;
use Drupal\beantragt_nachreichung\Service\NachreichungEntries;
use Drupal\beantragt_nachreichung\Service\NachreichungSources;
use Drupal\beantragt_private_files\DeferredFileDelete;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\Volume;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies rollback-safe, reference-checked file deletion across #276 callers.
 */
#[Group('beantragt_private_files')]
#[RunTestsInSeparateProcesses]
final class DeferredFileDeleteKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'language',
    'datetime',
    'basic_auth',
    'serialization',
    'jsonapi',
    'options',
    'text',
    'flexible_permissions',
    'group',
    'json_form_widget',
    'beantragt_compute_api',
    'beantragt_roles_api',
    'beantragt_schema',
    'beantragt_private_files',
    'beantragt_workflow_status',
    'beantragt_application',
    'beantragt_group',
    'beantragt_workflow',
    'beantragt_notification',
    'beantragt_delivery',
    'beantragt_docgen',
    'beantragt_nachreichung',
  ];

  private const MASTER = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';

  /**
   * Isolated private root directory.
   */
  private string $privateRoot;

  /**
   * Previous master key environment value.
   */
  private string|false $previousKey;

  /**
   * Private file store under test.
   */
  private PrivateFileStore $store;

  /**
   * Deferred deletion service under test.
   */
  private DeferredFileDelete $deferredDelete;

  /**
   * Database connection.
   */
  private Connection $database;

  /**
   * Saved application fixture.
   */
  private ApplicationInterface $application;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('lock', DatabaseLockBackend::class)
      ->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->previousKey = getenv(self::MASTER);
    putenv(self::MASTER . '=' . bin2hex(random_bytes(32)));

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('application');
    $this->installEntitySchema('application_attachment');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema(
      'beantragt_docgen',
      array_keys(DocumentRepository::schema() + DocgenSettingsRepository::schema()),
    );
    $this->installSchema(
      'beantragt_delivery',
      array_keys(ExternalResponseRepository::schema()),
    );
    $this->installSchema(
      'beantragt_nachreichung',
      [
        NachforderungRepository::TABLE,
        EingangRepository::TABLE,
        NachreichungEventLog::TABLE,
      ],
    );
    $this->container->get('keyvalue.database')->get('private_file_test')->set('fixture', TRUE);
    $state = $this->container->get('state');
    $state->set(PrivateFileStore::LEGACY_STATE, FALSE);
    $state->set(PrivateFileStore::KEY_CHECK_STATE, PrivateFileStore::keyVerifier());
    Volume::qualify($this->privateRoot);
    Volume::bind($this->privateRoot, $state);

    $this->database = $this->container->get('database');
    $this->container->get('lock')->acquire('beantragt_private_files.test_init', 1.0);
    $this->container->get('lock')->release('beantragt_private_files.test_init');
    $this->store = $this->container->get('beantragt_private_files.store');
    $this->deferredDelete = $this->container->get('beantragt_private_files.deferred_file_delete');
    $this->database->insert('application_revision')->fields([
      'id' => 101,
      'revision_id' => 101,
      'uid' => 0,
      'status' => 1,
      'revision_default' => 1,
    ])->execute();
    $this->database->insert('application')->fields([
      'id' => 101,
      'revision_id' => 101,
      'uuid' => '10000000-0000-4000-8000-000000000101',
      'uid' => 0,
      'status' => 1,
    ])->execute();
    $this->application = $this->container->get('entity_type.manager')
      ->getStorage('application')
      ->load(101);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateRoot = sys_get_temp_dir() . '/dfd-kernel-' . bin2hex(random_bytes(10));
    mkdir($this->privateRoot, 0700);
    $this->setSetting('file_private_path', $this->privateRoot);
    $this->setSetting('file_temp_path', '/dev/shm');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->privateRoot) && is_dir($this->privateRoot)) {
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($this->privateRoot, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
      );
      foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
          @unlink($entry->getPathname());
        }
        else {
          @rmdir($entry->getPathname());
        }
      }
      @rmdir($this->privateRoot);
    }
    if ($this->previousKey === FALSE) {
      putenv(self::MASTER);
    }
    else {
      putenv(self::MASTER . '=' . $this->previousKey);
    }
    parent::tearDown();
  }

  /**
   * Docgen savepoint rollback and DocumentService::discard() preserve files.
   */
  public function testDocgenSavepointRollbackAndDiscardPreserveFilesOnRollback(): void {
    $app_uuid = (string) $this->application->uuid();
    $doc_uuid = '11111111-1111-4111-8111-111111111111';
    $doc_dir = 'private://docgen/cases/' . $app_uuid . '/' . $doc_uuid;
    $old = $this->writeManagedPdf($doc_dir . '/old.pdf', 'old-version');
    $new = $this->writeManagedPdf($doc_dir . '/new.pdf', 'new-version');

    $outer = $this->database->startTransaction('outer_case_work');
    $doc_repo = $this->container->get('beantragt_docgen.document_repository');
    $doc_repo->insert([
      'uuid' => $doc_uuid,
      'application_id' => (int) $this->application->id(),
      'application_uuid' => $app_uuid,
      'template_id' => 1,
      'template_family' => '99999999-9999-4999-8999-999999999999',
      'template_version' => 1,
      'purpose' => 'decision',
      'title' => 'Bescheid',
      'state' => DocumentRepository::STATE_DRAFT,
      'docx_source' => 'rendered',
      'docx_file_id' => NULL,
      'pdf_file_id' => (int) $old->id(),
      'docx_sha256' => NULL,
      'pdf_sha256' => hash('sha256', 'old-version'),
      'pdf_docx_sha256' => NULL,
      'validation' => '{}',
      'created' => 1000,
      'changed' => 1000,
    ]);

    // Inner revision savepoint updates pdf_file_id and schedules old file,
    // then rolls back while the outer transaction commits.
    $savepoint = $this->database->startTransaction('docgen_revision_savepoint');
    $doc_repo->update($doc_uuid, ['pdf_file_id' => (int) $new->id()]);
    $this->deferredDelete->schedule([(int) $old->id()]);
    $savepoint->rollBack();
    unset($savepoint);

    // Unreferenced new file scheduled in the committed outer scope is deleted.
    $this->deferredDelete->schedule([(int) $new->id()]);
    $outer->commitOrRelease();
    unset($outer);

    self::assertSame(
      (int) $old->id(),
      (int) $doc_repo->find((int) $this->application->id(), $doc_uuid)['pdf_file_id'],
    );
    self::assertTrue($this->store->exists($old));
    self::assertStringContainsString('old-version', $this->store->read($old, 4096));
    self::assertFalse($this->store->exists($new));
    self::assertNull($this->container->get('entity_type.manager')->getStorage('file')->loadUnchanged($new->id()));

    // DocumentService::discard() inside a rolled-back outer transaction keeps
    // both the PDF and any leftover .btf-stage crash file intact; a committed
    // discard removes the PDF, the .btf-stage residue and the directory.
    $stage_file = $this->privateRoot . '/docgen/cases/' . $app_uuid . '/' . $doc_uuid
      . '/.btf-stage-' . str_repeat('a', 32);
    file_put_contents($stage_file, 'crash-stage');
    $doc_service = $this->container->get('beantragt_docgen.document_service');

    $abort_discard = $this->database->startTransaction('abort_docgen_discard');
    $doc_service->discard($this->application, $doc_uuid);
    self::assertTrue($this->store->exists($old));
    self::assertFileExists($stage_file);
    $abort_discard->rollBack();
    unset($abort_discard);

    self::assertNotNull($doc_repo->find((int) $this->application->id(), $doc_uuid));
    self::assertTrue($this->store->exists($old));
    self::assertFileExists($stage_file);

    $doc_service->discard($this->application, $doc_uuid);
    self::assertNull($doc_repo->find((int) $this->application->id(), $doc_uuid));
    self::assertFalse($this->store->exists($old));
    // A fresh .btf-stage file is protected during immediate post-commit prune
    // and removed once its ctime passes the 15-minute age floor on recovery.
    self::assertFileExists($stage_file);
    $stage_ctime = filectime($stage_file);
    self::assertIsInt($stage_ctime);
    self::assertSame(0, $this->deferredDelete->recover($stage_ctime + 60));
    self::assertFileExists($stage_file);
    self::assertSame(1, $this->deferredDelete->recover($stage_ctime + 901));
    self::assertFileDoesNotExist($stage_file);
    self::assertDirectoryDoesNotExist($this->privateRoot . '/docgen/cases/' . $app_uuid . '/' . $doc_uuid);
  }

  /**
   * Nachreichung revert and derivative hook preserve files on rollback.
   */
  public function testNachreichungRevertAndDerivativeHookPreserveFilesOnRollback(): void {
    $entry_uuid = '22222222-2222-4222-8222-222222222222';
    $case_uuid = '33333333-3333-4333-8333-333333333333';
    $dir = 'private://application_attachments/nachreichung-' . $entry_uuid;
    $first_file = $this->writeManagedPdf($dir . '/page-1.pdf', 'nachreichung-one');
    $deriv_file = $this->writeManagedPdf($dir . '/deriv-1.pdf', 'derivative-one');
    $second_file = $this->writeManagedPdf($dir . '/page-2.pdf', 'nachreichung-two');

    $original = $this->store->read($first_file, 1024);
    $derivative = $this->store->read($deriv_file, 1024);
    $app_id = (int) $this->application->id();
    $first_att = ApplicationAttachment::create([
      'uuid' => '44444444-4444-4444-8444-444444444444',
      'field_application' => $app_id,
      'field_field_id' => 'nachweis',
      'field_nachreichung' => $entry_uuid,
      'field_provenance' => 'nachreichung',
      'field_original_filename' => 'page-1.pdf',
      'field_file' => ['target_id' => (int) $first_file->id()],
      'field_guard_derivative' => ['target_id' => (int) $deriv_file->id()],
      'field_scan_status' => 'clean',
    ]);
    $first_att->save();
    $second_att = ApplicationAttachment::create([
      'uuid' => '55555555-5555-4555-8555-555555555555',
      'field_application' => $app_id,
      'field_field_id' => 'nachweis',
      'field_nachreichung' => $entry_uuid,
      'field_provenance' => 'nachreichung',
      'field_original_filename' => 'page-2.pdf',
      'field_file' => ['target_id' => (int) $second_file->id()],
      'field_scan_status' => 'clean',
    ]);
    $second_att->save();

    $this->database->insert('beantragt_nachreichung_eingang')->fields([
      'uuid' => $entry_uuid,
      'application_id' => $app_id,
      'nachforderung_id' => NULL,
      'bulk_case_uuid' => $case_uuid,
      'decision' => 'file_only',
      'request_state_before' => NULL,
      'request_state_after' => NULL,
      'decided_at' => 1000,
      'decided_by' => 5,
    ])->execute();

    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);

    // 1. Failure after the first attachment (plus derivative hook) is deleted.
    $real_manager = $this->container->get('entity_type.manager');
    $real_att_storage = $real_manager->getStorage('application_attachment');
    $failing_att_storage = $this->createMock(EntityStorageInterface::class);
    $failing_att_storage->method('getQuery')->willReturnCallback(
      static fn() => $real_att_storage->getQuery(),
    );
    $deleted_count = 0;
    $failing_att_storage->method('loadMultiple')->willReturnCallback(
      function (array $ids) use ($real_att_storage, &$deleted_count): array {
        $loaded = $real_att_storage->loadMultiple($ids);
        $wrapped = [];
        foreach ($loaded as $entity) {
          $wrapped[] = $deleted_count++ === 0
            ? $entity
            : new class($entity) extends ApplicationAttachment {

              public function __construct(private readonly ApplicationAttachment $inner) {}

              /**
               * {@inheritdoc}
               */
              public function hasField($field_name): bool {
                return $this->inner->hasField($field_name);
              }

              /**
               * {@inheritdoc}
               */
              public function get($field_name) {
                return $this->inner->get($field_name);
              }

              /**
               * {@inheritdoc}
               */
              public function delete(): void {
                throw new \RuntimeException('Second attachment deletion failed.');
              }

            };
        }
        return $wrapped;
      },
    );
    $failing_manager = $this->createMock(EntityTypeManagerInterface::class);
    $failing_manager->method('getStorage')->willReturnCallback(
      static fn(string $type) => $type === 'application_attachment'
        ? $failing_att_storage
        : $real_manager->getStorage($type),
    );

    $failing_entries = new NachreichungEntries(
      $this->database,
      $failing_manager,
      $this->container->get('datetime.time'),
      $this->container->get('beantragt_nachreichung.requests'),
      $this->container->get('beantragt_nachreichung.receipts'),
      $this->container->get('beantragt_nachreichung.events'),
      new NachreichungSources(),
      $this->deferredDelete,
    );

    try {
      $failing_entries->revert($this->application, $entry_uuid, 'remove', $account);
      self::fail('Midway failure in revert() should throw.');
    }
    catch (\RuntimeException $error) {
      self::assertSame('Second attachment deletion failed.', $error->getMessage());
    }

    self::assertSame($original, $this->store->read($first_file, 1024));
    self::assertSame($derivative, $this->store->read($deriv_file, 1024));
    $real_att_storage->resetCache();
    self::assertCount(2, $real_att_storage->loadByProperties(['field_nachreichung' => $entry_uuid]));
    self::assertTrue($this->store->exists($first_file));
    self::assertTrue($this->store->exists($deriv_file));
    self::assertTrue($this->store->exists($second_file));
    self::assertDirectoryExists($this->privateRoot . '/application_attachments/nachreichung-' . $entry_uuid);

    // 2. Enclosing outer transaction rollback after revert() also keeps files.
    $entries = new NachreichungEntries(
      $this->database,
      $real_manager,
      $this->container->get('datetime.time'),
      $this->container->get('beantragt_nachreichung.requests'),
      $this->container->get('beantragt_nachreichung.receipts'),
      $this->container->get('beantragt_nachreichung.events'),
      new NachreichungSources(),
      $this->deferredDelete,
    );
    $outer = $this->database->startTransaction('outer_revert_abort');
    $entries->revert($this->application, $entry_uuid, 'remove', $account);
    self::assertTrue($this->store->exists($first_file));
    self::assertTrue($this->store->exists($deriv_file));
    self::assertTrue($this->store->exists($second_file));
    $outer->rollBack();
    unset($outer);

    $real_att_storage->resetCache();
    self::assertCount(2, $real_att_storage->loadByProperties(['field_nachreichung' => $entry_uuid]));
    self::assertTrue($this->store->exists($first_file));
    self::assertTrue($this->store->exists($deriv_file));
    self::assertTrue($this->store->exists($second_file));

    // 3. Committed revert() deletes original, derivative, second file and dir.
    $entries->revert($this->application, $entry_uuid, 'remove', $account);
    $real_att_storage->resetCache();
    self::assertCount(0, $real_att_storage->loadByProperties(['field_nachreichung' => $entry_uuid]));
    self::assertFalse($this->store->exists($first_file));
    self::assertFalse($this->store->exists($deriv_file));
    self::assertFalse($this->store->exists($second_file));
    self::assertDirectoryDoesNotExist($this->privateRoot . '/application_attachments/nachreichung-' . $entry_uuid);
  }

  /**
   * A lost post-commit attempt can be recovered by the actual cron hook.
   */
  public function testRetentionRollbackAndCronRecovery(): void {
    $file = $this->writeManagedPdf('private://application_attachments/2026-12/retention.pdf', 'original');
    $bytes = $this->store->read($file, 1024);
    $attachment = ApplicationAttachment::create([
      'field_application' => $this->application->id(),
      'field_field_id' => 'proof',
      'field_original_filename' => 'retention.pdf',
      'field_file' => $file->id(),
      'field_scan_status' => 'clean',
    ]);
    $attachment->save();
    $retention = $this->container->get('beantragt_application.retention_cleanup');
    $kv = $this->container->get('keyvalue.database')->get(DeferredFileDelete::COLLECTION);
    $outer = $this->database->startTransaction();
    $retention->deleteApplicationAttachments([$this->application->id()]);
    self::assertCount(1, $kv->getAll());
    $outer->rollBack();
    unset($outer);
    self::assertSame([], $kv->getAll());
    self::assertSame($bytes, $this->store->read($file, 1024));
    $storage = $this->container->get('entity_type.manager')->getStorage('application_attachment');
    self::assertNotNull($storage->loadUnchanged($attachment->id()));

    $worker = new DatabaseLockBackend($this->database);
    $lock = 'beantragt_private_files.delete:' . $file->id();
    self::assertTrue($worker->acquire($lock, 30));
    $outer = $this->database->startTransaction();
    $report = $retention->deleteApplicationAttachments([$this->application->id()]);
    self::assertSame(['matched' => 1, 'scheduled' => 1], $report['applicationAttachmentFiles']);
    unset($outer);
    $worker->release($lock);
    self::assertSame($bytes, $this->store->read($file, 1024));
    self::assertCount(1, $kv->getAll());
    foreach ($kv->getAll() as $key => $record) {
      $record['next_attempt'] = 0;
      $kv->set($key, $record);
    }
    beantragt_private_files_cron();
    self::assertFalse($this->store->exists($file));
    self::assertSame([], $kv->getAll());
  }

  /**
   * Quarantine delete, non-tx lock contention, backoff and reference guards.
   */
  public function testQuarantineDeleteNonTxContentionBackoffAndReferenceGuards(): void {
    $uri = 'private://application_attachments/2026-12/quarantine-test.pdf';
    $file = $this->writeManagedPdf($uri, 'quarantined-sample');
    $app_id = (int) $this->application->id();
    $attachment = ApplicationAttachment::create([
      'uuid' => '66666666-6666-4666-8666-666666666666',
      'field_application' => $app_id,
      'field_field_id' => 'nachweis',
      'field_original_filename' => 'quarantine-test.pdf',
      'field_file' => ['target_id' => (int) $file->id()],
      'field_scan_status' => 'quarantined',
      'field_scan_message' => 'Test signature',
    ]);
    $attachment->save();

    $staff = $this->createMock(AccountInterface::class);
    $staff->method('id')->willReturn(17);
    $staff->method('hasPermission')->willReturnCallback(
      static fn(string $perm): bool => in_array($perm, [
        'manage quarantined application attachments',
        'edit application entities',
        'administer application entities',
      ], TRUE),
    );
    $this->container->get('current_user')->setAccount($staff);

    $application = $this->createMock(ApplicationInterface::class);
    $application->method('id')->willReturn($app_id);
    $application->method('uuid')->willReturn((string) $this->application->uuid());
    $application->method('getRevisionId')->willReturn(3);
    $application->method('access')->willReturn(TRUE);

    $controller = ApplicationAttachmentApiController::create($this->container);
    $request = Request::create(
      '/api/admin/applications/' . $app_id . '/attachments/' . $attachment->uuid(),
      'DELETE',
      content: json_encode(['reason' => 'Quarantined test upload.'], JSON_THROW_ON_ERROR),
    );

    // 1. Enclosing transaction rolls back after controller finishes savepoint.
    $outer = $this->database->startTransaction('outer_quarantine_rollback');
    $response = $controller->deleteQuarantinedApplicationAttachment($application, $attachment->uuid(), $request);
    self::assertSame(Response::HTTP_OK, $response->getStatusCode());
    self::assertTrue($this->store->exists($file));
    $outer->rollBack();
    unset($outer);

    $att_storage = $this->container->get('entity_type.manager')->getStorage('application_attachment');
    $att_storage->resetCache();
    self::assertNotNull($att_storage->loadUnchanged($attachment->id()));
    self::assertTrue($this->store->exists($file));

    // 2. Non-transaction schedule() under lock contention also persists an
    // intent, and exponential backoff prevents a locked item from starving a
    // second unlocked item when recover() runs with limit = 1.
    $non_tx_file = $this->writeManagedPdf(
      'private://application_attachments/2026-12/non-tx-locked.pdf',
      'non-tx-locked',
    );
    $other_worker_lock = new DatabaseLockBackend($this->database);
    $tx_lock = 'beantragt_private_files.delete:' . (int) $file->id();
    $non_tx_lock = 'beantragt_private_files.delete:' . (int) $non_tx_file->id();
    self::assertTrue($other_worker_lock->acquire($tx_lock, 30.0));
    self::assertTrue($other_worker_lock->acquire($non_tx_lock, 30.0));

    $this->deferredDelete->schedule([(int) $non_tx_file->id()]);
    $committed = $controller->deleteQuarantinedApplicationAttachment($application, $attachment->uuid(), $request);
    self::assertSame(Response::HTTP_OK, $committed->getStatusCode());
    self::assertTrue($this->store->exists($file));
    self::assertTrue($this->store->exists($non_tx_file));

    $kv = $this->container->get('keyvalue.database')->get(DeferredFileDelete::COLLECTION);
    self::assertCount(2, $kv->getAll());

    // Keep $non_tx_file locked while releasing $file: first recover(limit: 1)
    // backs off the locked item if picked, and the next recover(limit: 1)
    // drains the unlocked item instead of starving behind the locked one.
    $other_worker_lock->release($tx_lock);
    $now = $this->container->get('datetime.time')->getCurrentTime();
    self::assertSame(0, $this->deferredDelete->recover($now));
    $drained = $this->deferredDelete->recover($now + 61, 1)
      + $this->deferredDelete->recover($now + 61, 1);
    self::assertSame(1, $drained);
    self::assertFalse($this->store->exists($file));
    self::assertTrue($this->store->exists($non_tx_file));

    $other_worker_lock->release($non_tx_lock);
    self::assertSame(1, $this->deferredDelete->recover($now + 185, 1));
    self::assertFalse($this->store->exists($non_tx_file));
    self::assertSame([], $kv->getAll());

    // 3. Reference guards for file_usage and external response documents,
    // plus negative directory pruning cases (leftover file, symlink, root dir).
    $keep_dir = 'private://application_attachments/prune-guard';
    $usage_file = $this->writeManagedPdf($keep_dir . '/used.pdf', 'usage-ref');
    $resp_file = $this->writeManagedPdf($keep_dir . '/resp.pdf', 'response-ref');
    $stage_in_non_empty = $this->privateRoot . '/application_attachments/prune-guard/.btf-stage-'
      . str_repeat('b', 32);
    file_put_contents($stage_in_non_empty, 'keep-while-regular-exists');

    $this->container->get('file.usage')->add($usage_file, 'custom_guard', 'case', '1');
    $this->database->insert('beantragt_external_response_document')->fields([
      'uuid' => '88888888-8888-4888-8888-888888888888',
      'response_uuid' => '99999999-8888-4888-8888-888888888888',
      'file_id' => (int) $resp_file->id(),
      'sha512' => str_repeat('a', 128),
    ])->execute();

    self::assertTrue($this->deferredDelete->isReferenced((int) $usage_file->id()));
    self::assertTrue($this->deferredDelete->isReferenced((int) $resp_file->id()));

    // Attempting to delete referenced files or prune top-level / non-empty /
    // symlinked directories preserves everything.
    $symlink_dir = $this->privateRoot . '/application_attachments/symlink-guard';
    mkdir($symlink_dir, 0700, TRUE);
    symlink($this->privateRoot, $symlink_dir . '/escape');

    $this->deferredDelete->schedule(
      [(int) $usage_file->id(), (int) $resp_file->id()],
      $keep_dir,
    );
    $this->deferredDelete->schedule([], 'private://application_attachments');
    $this->deferredDelete->schedule([], 'public://outside-private/sub');
    $this->deferredDelete->schedule([], 'private://application_attachments/symlink-guard');

    self::assertTrue($this->store->exists($usage_file));
    self::assertTrue($this->store->exists($resp_file));
    self::assertFileExists($stage_in_non_empty);
    self::assertDirectoryExists($this->privateRoot . '/application_attachments');
    self::assertDirectoryExists($symlink_dir);
    @unlink($symlink_dir . '/escape');
  }

  /**
   * Unmanaged copies age out only when no managed URI owns the subtree.
   */
  public function testDirectoryRecoveryChecksOwnersAgeAndSymlinks(): void {
    $kv = $this->container->get('keyvalue.database')->get(DeferredFileDelete::COLLECTION);
    $uri = 'private://application_attachments/guard_1';
    $path = $this->privateRoot . '/application_attachments/guard_1';
    $owner = $this->writeManagedPdf($uri . '/nested/owner.pdf', 'managed');
    $sibling = $this->writeManagedPdf('private://application_attachments/guardX1/sibling.pdf', 'other');
    $copy = $path . '/nested/copy.pdf';
    file_put_contents($copy, 'unmanaged');
    $now = filectime($copy);
    self::assertIsInt($now);
    $this->deferredDelete->schedule([], $uri);
    self::assertSame(0, $this->deferredDelete->recover($now + 901));
    self::assertFileExists($copy);
    self::assertTrue($this->store->exists($owner));
    $intent = array_values($kv->getAll())[0];
    self::assertSame(2, $intent['attempts']);
    self::assertGreaterThan($now + 901, $intent['next_attempt']);
    $this->deferredDelete->schedule([$owner->id()]);
    self::assertSame(1, $this->deferredDelete->recover($intent['next_attempt']));
    self::assertDirectoryDoesNotExist($path);
    self::assertTrue($this->store->exists($sibling));

    mkdir($path, 0700);
    $copy = $path . '/fresh.pdf';
    file_put_contents($copy, 'recent');
    $now = filectime($copy);
    self::assertIsInt($now);
    $this->deferredDelete->schedule([], $uri);
    self::assertSame(0, $this->deferredDelete->recover($now + 900));
    self::assertFileExists($copy);
    $alias = $path . '-alias';
    symlink($path, $alias);
    $this->deferredDelete->schedule([], $uri . '-alias');
    self::assertSame(1, $this->deferredDelete->recover($now + 901));
    self::assertDirectoryDoesNotExist($path);
    self::assertTrue(is_link($alias));
    self::assertCount(1, $kv->getAll());
    unlink($alias);
  }

  /**
   * A blocked directory escalates only once and stays recoverable.
   */
  public function testDirectoryEscalation(): void {
    $kv = $this->container->get('keyvalue.database')->get(DeferredFileDelete::COLLECTION);
    $uri = 'private://application_attachments/blocked';
    $owner = $this->writeManagedPdf($uri . '/owner.pdf', 'managed');
    $logger = $this->createMock(LoggerInterface::class);
    $context = self::callback(static fn(array $context): bool => $context === ['@id' => array_key_first($kv->getAll())]);
    $logger->expects(self::once())->method('warning')->with(self::stringContains('@id'), $context);
    $logger->expects(self::once())->method('error')->with(self::stringContains('@id'), $context);
    $delete = new DeferredFileDelete(
      $this->container->get('database'), $this->container->get('keyvalue.database'),
      $this->container->get('entity_type.manager'), $this->container->get('entity_field.manager'),
      $this->container->get('file_system'), $this->container->get('lock'),
      $this->container->get('datetime.time'), $logger,
    );
    $delete->schedule([], $uri);
    $id = array_key_first($kv->getAll());
    $day = $kv->get($id)['created'] + 86400;
    self::assertSame(0, $delete->recover($day));
    self::assertSame($day + 21600, $kv->get($id)['next_attempt']);
    self::assertSame(0, $delete->recover($day + 21600));
    self::assertSame($day + 43200, $kv->get($id)['next_attempt']);
    $this->deferredDelete->schedule([$owner->id()]);
    self::assertSame(1, $delete->recover($day + 43200));
    self::assertSame([], $kv->getAll());
  }

  /**
   * Writes an encrypted permanent managed PDF in the isolated private root.
   */
  private function writeManagedPdf(string $uri, string $marker): FileInterface {
    $directory = dirname($uri);
    $this->container->get('file_system')->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    );
    $bytes = "%PDF-1.4\n% " . $marker . "\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";
    [$file, $publication] = $this->store->writeWithReceipt($bytes, $uri, FileExists::Error);
    $file->setPermanent();
    $file->save();
    $this->store->finish($publication);
    return $file;
  }

}
