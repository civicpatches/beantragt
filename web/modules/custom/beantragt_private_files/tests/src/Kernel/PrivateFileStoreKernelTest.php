<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_private_files\Kernel;

use Drupal\beantragt_private_files\Volume;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpFoundation\Request;
use Drupal\beantragt_private_files\Migration;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\File\FileExists;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises file metadata, reference transactions, migration and access.
 */
#[Group('beantragt_private_files')]
#[RunTestsInSeparateProcesses]
final class PrivateFileStoreKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'serialization', 'jsonapi', 'options', 'text', 'json_form_widget',
    'beantragt_schema', 'beantragt_private_files',
  ];

  private const MASTER = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';
  private const URI = 'private://application_attachments/case/proof.pdf';

  /**
   * Native private directory for this test.
   */
  private string $privateRoot;
  /**
   * Previous value of the isolated test key.
   */
  private string|false $previousKey;
  /**
   * The private payload service.
   */
  private PrivateFileStore $store;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->previousKey = getenv(self::MASTER);
    putenv(self::MASTER . '=' . bin2hex(random_bytes(32)));
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->container->get('keyvalue.database')->get('private_file_test')->set('fixture', TRUE);
    $this->store = $this->container->get('beantragt_private_files.store');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    $this->privateRoot = sys_get_temp_dir() . '/pfe-kernel-' . bin2hex(random_bytes(10));
    mkdir($this->privateRoot, 0700);
    $this->setSetting('file_private_path', $this->privateRoot);
    $this->setSetting('file_temp_path', '/dev/shm');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->privateRoot)) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->privateRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
      foreach ($files as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
      }
      rmdir($this->privateRoot);
      putenv($this->previousKey === FALSE ? self::MASTER : self::MASTER . '=' . $this->previousKey);
    }
    parent::tearDown();
  }

  /**
   * Preserves entity identity on Replace and separates Rename generations.
   */
  public function testManagedIdentity(): void {
    $file = $this->store->write('first', self::URI, FileExists::Error);
    self::assertSame(94, (int) $file->getSize());
    $file->setFilename('Original display name.pdf');
    $file->setMimeType('application/pdf');
    $file->save();
    $new = $this->store->write('replacement', self::URI, FileExists::Replace);
    self::assertSame($file->id(), $new->id());
    self::assertSame($file->getFilename(), $new->getFilename());
    self::assertSame('application/pdf', $new->getMimeType());
    self::assertSame(100, (int) $new->getSize());
    $second = $this->store->write('second', self::URI, FileExists::Rename);
    self::assertNotSame($new->id(), $second->id());
    self::assertNotSame($new->getFileUri(), $second->getFileUri());
    self::assertSame('proof.pdf', $second->getFilename());
    self::assertSame('replacement', $this->store->read($new, 11));
    self::assertSame('second', $this->store->read($second, 6));
  }

  /**
   * Reserves a managed URI even when it has no file on disk.
   */
  public function testDanglingManagedUriIsOccupied(): void {
    $dangling = File::create(['uri' => self::URI, 'status' => 1]);
    $dangling->save();
    try {
      $this->store->write('new', self::URI, FileExists::Error);
      self::fail('Error mode must reject a dangling managed URI.');
    }
    catch (PrivateFileException $e) {
      self::assertFalse($this->store->exists(self::URI), $e->getMessage());
    }
    $second = $this->store->write('different', self::URI, FileExists::Rename);
    self::assertSame(str_replace('.pdf', '_0.pdf', self::URI), $second->getFileUri());
    self::assertFalse($this->store->exists($dangling));
    self::assertSame('different', $this->store->read($second, 9));
  }

  /**
   * Rolls back both metadata and the newly published file with its reference.
   */
  public function testOuterRollback(): void {
    $transaction = $this->container->get('database')->startTransaction();
    $file = $this->store->write('new payload', self::URI, FileExists::Error);
    self::assertFileExists(Paths::payload(self::URI));
    $transaction->rollBack();
    unset($transaction);
    self::assertFileDoesNotExist(Paths::payload(self::URI));
    self::assertNull($this->container->get('entity_type.manager')->getStorage('file')->loadUnchanged($file->id()));
    $retry = $this->store->write('retry', self::URI, FileExists::Error);
    self::assertSame('retry', $this->store->read($retry, 5));
  }

  /**
   * Keeps a complete Replace generation and reports metadata reconciliation.
   */
  public function testReplaceOuterRollback(): void {
    $file = $this->store->write('old', self::URI, FileExists::Error);
    $transaction = $this->container->get('database')->startTransaction();
    $this->store->write('replacement', self::URI, FileExists::Replace);
    $transaction->rollBack();
    unset($transaction);
    self::assertSame('replacement', $this->store->read(self::URI, 11));
    self::assertTrue($this->container->get('state')->get('beantragt_private_files.reconcile.' . hash('sha256', self::URI)));
    $persisted = $this->container->get('entity_type.manager')->getStorage('file')->loadUnchanged($file->id());
    self::assertSame(92, (int) $persisted->getSize());
  }

  /**
   * Does not remove a published Replace when managed metadata fails.
   */
  public function testEntitySaveFailure(): void {
    $old = $this->store->write('original', self::URI, FileExists::Error);
    $file = $this->createMock(FileInterface::class);
    $file->method('save')->willThrowException(new EntityStorageException('Synthetic entity save failure.'));
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadByProperties')->willReturnCallback(static fn (array $conditions): array => $conditions['uri'] === self::URI ? [$file] : []);
    $storage->method('create')->willReturn($file);
    $types = $this->createMock(EntityTypeManagerInterface::class);
    $types->method('getStorage')->with('file')->willReturn($storage);
    $store = new PrivateFileStore(
      $types,
      $this->container->get('current_user'),
      $this->container->get('database'),
      $this->container->get('state'),
      $this->container->get('logger.channel.beantragt_private_files'),
    );
    $new = 'private://application_attachments/case/new.pdf';
    foreach ([$new => FileExists::Error, self::URI => FileExists::Replace] as $uri => $mode) {
      try {
        $store->write('replacement', $uri, $mode);
        self::fail('A failed File save must propagate.');
      }
      catch (PrivateFileException $e) {
        self::assertInstanceOf(EntityStorageException::class, $e->getPrevious());
      }
    }
    self::assertFalse($store->exists($new));
    self::assertSame('replacement', $store->read(self::URI, 11));
    self::assertSame(97, (int) $old->getSize());
    $this->expectExceptionMessage('requires reconciliation');
    $store->write('later', self::URI, FileExists::Replace);
  }

  /**
   * Completes an interrupted binding only with its persisted database intent.
   */
  public function testVolumeBindingResume(): void {
    $state = $this->container->get('state');
    $id = bin2hex(random_bytes(32));
    $state->set('beantragt_private_files.volume_binding_intent', $id);
    file_put_contents($this->privateRoot . '/.beantragt-private-files-volume', $id);
    $check = $this->migration()->execute('check', FALSE, static function (): void {});
    self::assertFalse($check['ok']);
    Volume::bind($this->privateRoot, $state);
    self::assertSame($id, $state->get('beantragt_private_files.volume_identity'));
    self::assertNull($state->get('beantragt_private_files.volume_binding_intent'));
    Volume::validateIdentity($this->privateRoot, $state);
  }

  /**
   * Checks a mixed volume, migrates orphans and reconciles stored sizes.
   */
  public function testMigrationModes(): void {
    $state = $this->container->get('state');
    $state->set(PrivateFileStore::LEGACY_STATE, TRUE);
    $state->set('system.maintenance_mode', TRUE);
    $this->recordUpgradeProof();
    $legacy = Paths::payload(self::URI, TRUE);
    file_put_contents($legacy, 'old');
    chmod($legacy, 0640);
    touch($legacy, 1700000000);
    $file = $this->container->get('entity_type.manager')->getStorage('file')->create([
      'uri' => self::URI,
      'status' => 1,
      'filesize' => 3,
    ]);
    $file->save();
    $orphan = 'private://staff_message_attachments/pending/orphan.pdf';
    file_put_contents(Paths::payload($orphan, TRUE), '');
    $seen = [];
    $report = static function (string $message) use (&$seen): void {
      $seen[] = $message;
    };
    $migration = $this->migration();
    $dry = $migration->execute('dry-run', FALSE, $report);
    self::assertTrue($dry['ok'], implode("\n", $seen));
    self::assertSame(2, $dry['counts']['legacy']);
    self::assertNull($state->get(Migration::RESULT_STATE));
    self::assertSame('old', file_get_contents($legacy));
    $check = $migration->execute('check', FALSE, $report);
    self::assertFalse($check['ok']);
    self::assertTrue($check['complete']);
    self::assertSame($check, $state->get(Migration::RESULT_STATE));
    self::assertTrue($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertFalse($migration->execute('run', FALSE, $report)['ok']);
    $run = $migration->execute('run', TRUE, $report);
    self::assertTrue($run['ok'], implode("\n", $seen));
    self::assertSame(2, $run['counts']['migrated']);
    self::assertSame(1, $run['counts']['reconciled']);
    self::assertFalse($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertSame('old', $this->store->read(self::URI, 3));
    self::assertSame('', $this->store->read($orphan, 0));
    self::assertSame(0640, fileperms($legacy) & 0777);
    self::assertSame(1700000000, filemtime($legacy));
    $persisted = $this->container->get('entity_type.manager')->getStorage('file')->load($file->id());
    self::assertSame(92, (int) $persisted->getSize());
    self::assertTrue($migration->execute('check', FALSE, $report)['ok']);
    self::assertSame(0, $migration->execute('run', TRUE, $report)['counts']['migrated']);
  }

  /**
   * Never pairs an unverified legacy mount, even with no managed references.
   */
  public function testMigrationRefusesUnboundVolume(): void {
    $state = $this->container->get('state');
    $state->set(PrivateFileStore::KEY_CHECK_STATE, PrivateFileStore::keyVerifier());
    $state->set(PrivateFileStore::LEGACY_STATE, TRUE);
    $state->set('system.maintenance_mode', TRUE);
    $path = Paths::payload(self::URI, TRUE);
    $messages = [];
    foreach ([FALSE, TRUE] as $hasOrphan) {
      if ($hasOrphan) {
        file_put_contents($path, 'unverified legacy');
      }
      $result = $this->migration()->execute('run', TRUE, static function (string $message) use (&$messages): void {
        $messages[] = $message;
      });
      self::assertFalse($result['ok']);
      self::assertNull($state->get(Migration::RESULT_STATE));
      self::assertNull($state->get('beantragt_private_files.volume_identity'));
    }
    self::assertSame('unverified legacy', file_get_contents($path));
    self::assertStringContainsString('No established private volume identity', implode("\n", $messages));
    $this->recordUpgradeProof();
    file_put_contents($this->privateRoot . '/.beantragt-private-files-volume', bin2hex(random_bytes(32)));
    self::assertFalse($this->migration()->execute('run', TRUE, static function (): void {})['ok']);
    self::assertSame('unverified legacy', file_get_contents($path));
  }

  /**
   * Missing managed references block every replacement on a paired volume.
   */
  public function testMigrationInventoriesReferencesBeforeReplacingFiles(): void {
    $this->recordUpgradeProof();
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $path = Paths::payload(self::URI, TRUE);
    file_put_contents($path, 'legacy');
    File::create(['uri' => str_replace('proof.pdf', 'missing.pdf', self::URI)])->save();
    $result = $this->migration()->execute('run', TRUE, static function (): void {});
    self::assertFalse($result['ok']);
    self::assertSame(1, $result['counts']['unresolved']);
    self::assertSame(0, $result['counts']['migrated']);
    self::assertSame('legacy', file_get_contents($path));
    self::assertNull($this->container->get('state')->get(Migration::RESULT_STATE));
  }

  /**
   * A legacy payload with another name outside the protected roots blocks run.
   */
  public function testLegacyHardLinkBlocksMigration(): void {
    $this->recordUpgradeProof();
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $path = Paths::payload(self::URI, TRUE);
    $other = $this->privateRoot . '/other-name.pdf';
    file_put_contents($path, 'legacy');
    self::assertTrue(link($path, $other));
    $result = $this->migration()->execute('run', TRUE, static function (): void {});
    self::assertFalse($result['ok']);
    self::assertSame(1, $result['counts']['invalid']);
    self::assertSame(0, $result['counts']['migrated']);
    self::assertSame(fileinode($path), fileinode($other));
    self::assertSame('legacy', file_get_contents($path));
  }

  /**
   * Refuses to establish a key verifier from the migration process itself.
   */
  public function testMigrationRequiresEstablishedKeyProof(): void {
    $this->recordUpgradeProof();
    $state = $this->container->get('state');
    $state->delete(PrivateFileStore::KEY_CHECK_STATE);
    $state->set('system.maintenance_mode', TRUE);
    $path = Paths::payload(self::URI, TRUE);
    file_put_contents($path, 'legacy');
    $result = $this->migration()->execute('run', TRUE, static function (): void {});
    self::assertFalse($result['ok']);
    self::assertSame('legacy', file_get_contents($path));
    self::assertNull($state->get(Migration::RESULT_STATE));
    self::assertNull($state->get(PrivateFileStore::KEY_CHECK_STATE));
  }

  /**
   * Records failed authenticated checks and leaves strict policy unchanged.
   */
  public function testCompleteMacFailure(): void {
    $this->store->writeUnmanaged('marker', self::URI)->commit();
    $path = Paths::payload(self::URI);
    $bytes = file_get_contents($path);
    $bytes[-1] = $bytes[-1] ^ "\x01";
    file_put_contents($path, $bytes);
    $migration = $this->migration();
    $report = static function (): void {};
    $result = $migration->execute('check', FALSE, $report);
    self::assertTrue($result['complete']);
    self::assertFalse($result['ok']);
    self::assertSame(1, $result['counts']['invalid']);
    self::assertSame($result, $this->container->get('state')->get(Migration::RESULT_STATE));
    $migration->execute('dry-run', FALSE, $report);
    self::assertSame($result, $this->container->get('state')->get(Migration::RESULT_STATE));
  }

  /**
   * Reports an unmanaged unresolved journal even with no sibling stage.
   */
  public function testUnmanagedJournalBlocksVerification(): void {
    $publication = $this->store->writeUnmanaged('marker', self::URI);
    unset($publication);
    foreach (glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*') as $stage) {
      // Simulate interruption after stage cleanup and before journal cleanup.
      unlink($stage);
    }
    $result = $this->migration()->execute('check', FALSE, static function (): void {});
    self::assertTrue($result['complete']);
    self::assertFalse($result['ok']);
    self::assertSame(1, $result['counts']['unresolved']);
    self::assertSame(0, $result['counts']['stages']);
  }

  /**
   * Runtime requirements return Drupal severity enums.
   */
  public function testRuntimeRequirementSeverities(): void {
    $this->container->get('module_handler')->loadInclude('beantragt_private_files', 'install');
    $state = $this->container->get('state');
    $state->set(PrivateFileStore::LEGACY_STATE, TRUE);
    $state->set(PrivateFileStore::KEY_CHECK_STATE, 'invalid');

    $requirements = beantragt_private_files_runtime_requirements();
    self::assertSame(RequirementSeverity::Error, $requirements['beantragt_private_files_key']['severity']);
    self::assertSame(RequirementSeverity::Warning, $requirements['beantragt_private_files_transition']['severity']);
    self::assertSame(RequirementSeverity::Warning, $requirements['beantragt_private_files_verification']['severity']);

    $state->set(Migration::RESULT_STATE, [
      'ok' => TRUE,
      'complete' => TRUE,
      'mode' => 'check',
      'timestamp' => $this->container->get('datetime.time')->getRequestTime(),
      'counts' => [],
    ]);
    $requirements = beantragt_private_files_runtime_requirements();
    self::assertSame(RequirementSeverity::OK, $requirements['beantragt_private_files_verification']['severity']);
  }

  /**
   * Denies the generic route for all protected roots, including orphan files.
   */
  public function testGenericDownloadAndUrl(): void {
    foreach (Paths::ROOTS as $prefix) {
      $uri = 'private://' . $prefix . '/orphan.pdf';
      $this->store->writeUnmanaged('marker', $uri)->commit();
      self::assertContains(-1, $this->container->get('module_handler')->invokeAll('file_download', [$uri]));
    }
    $file = $this->store->write('marker', self::URI, FileExists::Error);
    self::assertInstanceOf(FileInterface::class, $file);
    self::assertNull($file->get('uri')->first()->get('url')->getValue());
    $resource = $this->container->get('jsonapi.resource_type.repository')->get('file', 'file');
    $json = $this->container->get('jsonapi.serializer')->serialize(ResourceObject::createFromEntity($resource, $file), 'api_json');
    self::assertStringNotContainsString('/system/files', $json);
  }

  /**
   * Blocks JSON:API upload routing for new and existing protected entities.
   */
  public function testGenericUploadControllerDenial(): void {
    $subscriber = $this->container->get('beantragt_private_files.jsonapi');
    foreach (['application_attachment', 'application_comment'] as $type) {
      foreach (['new_resource', 'existing_resource'] as $target) {
        $request = Request::create('/jsonapi', 'POST');
        $request->attributes->set('_route', "jsonapi.$type--$type.file_upload.$target");
        $event = new RequestEvent(
          $this->container->get('http_kernel'),
          $request,
          HttpKernelInterface::MAIN_REQUEST,
        );
        try {
          $subscriber->denyUpload($event);
          self::fail('The generic upload controller must not be reached.');
        }
        catch (AccessDeniedHttpException $e) {
          self::assertSame(403, $e->getStatusCode());
        }
      }
    }
    self::assertSame([], glob($this->privateRoot . '/*'));
  }

  /**
   * Uses a native test tree instead of a deployment mount.
   */
  private function migration(): Migration {
    return new class($this->store, $this->container->get('entity_type.manager'), $this->container->get('database'), $this->container->get('state'), $this->container->get('datetime.time'), $this->container->get('lock')) extends Migration {

      /**
       * {@inheritdoc}
       */
      protected function checkVolume(string $root, bool $resumeBinding = FALSE): void {
        Volume::validateIdentity($root, \Drupal::state(), $resumeBinding);
      }

    };
  }

  /**
   * Simulates the independently recorded legacy volume and key identities.
   */
  private function recordUpgradeProof(): void {
    $state = $this->container->get('state');
    Volume::bind($this->privateRoot, $state);
    $state->set(PrivateFileStore::KEY_CHECK_STATE, PrivateFileStore::keyVerifier());
  }

}
