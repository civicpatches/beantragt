<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_private_files\Migration;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\Volume;
use Drupal\Core\Utility\UpdateException;
use Drupal\file\Entity\File;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the first private-volume upgrade from the old module set.
 */
#[Group('beantragt_private_files')]
#[RunTestsInSeparateProcesses]
final class PrivateFileUpgradeKernelTest extends GroupKernelTestBase {

  use NativePrivateFilesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth', 'datetime', 'file', 'jsonapi', 'json_form_widget',
    'serialization', 'beantragt_schema', 'beantragt_workflow',
    'beantragt_workflow_status', 'beantragt_application', 'beantragt_group',
    'beantragt_roles_api',
  ];

  private const MASTER_KEY = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';
  private const URI = 'private://application_attachments/case/old-proof.pdf';

  /**
   * The original test environment key.
   */
  private string|false $previousKey;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->previousKey = getenv(self::MASTER_KEY);
    $this->prepareNativePrivateFiles();
    $this->installEntitySchema('file');
    $this->installEntitySchema('application');
    $this->installEntitySchema('application_attachment');
    $this->installSchema('file', ['file_usage']);
    $this->setSetting('file_temp_path', '/dev/shm');
    $this->container->get('module_handler')->loadInclude('beantragt_application', 'post_update.php');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->cleanNativePrivateFiles();
    putenv($this->previousKey === FALSE ? self::MASTER_KEY : self::MASTER_KEY . '=' . $this->previousKey);
    parent::tearDown();
  }

  /**
   * Verifies a historical envelope, installs the store and checks strict mode.
   */
  public function testClosedUpgradeFromLegacyModuleSet(): void {
    foreach (['README.md', 'README.de.md'] as $name) {
      $guide = file_get_contents(dirname(__DIR__, 7) . '/deploy/selfhost/' . $name);
      self::assertMatchesRegularExpression(
        "~docker compose run [^\\n]+ drupal .{0,180}?sh -ec '.*?drush updatedb --yes.*?private-files-encrypt --backup-verified.*?private-files-encrypt --check.*?'\\s+docker compose up -d --wait~s",
        $guide,
      );
    }

    $state = \Drupal::state();
    self::assertFalse(\Drupal::hasService('beantragt_private_files.migration'));
    $this->insertHistoricalData();
    $this->captureVolumeIdentity();
    $path = $this->nativePrivateRoot . '/application_attachments/case';
    mkdir($path, 0700, TRUE);
    file_put_contents($path . '/old-proof.pdf', 'old proof');
    $file = File::create(['uri' => self::URI, 'status' => 1, 'filesize' => 9]);
    $file->save();
    $state->set('system.maintenance_mode', TRUE);

    beantragt_application_post_update_enable_private_file_store();
    $state = \Drupal::state();
    self::assertTrue(\Drupal::hasService('beantragt_private_files.migration'));
    self::assertTrue($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertIsString($state->get(PrivateFileStore::KEY_CHECK_STATE));
    self::assertSame('old proof', file_get_contents($path . '/old-proof.pdf'));

    // The test tree is disposable. Check its real identity and native I/O
    // without requiring a separately mounted deployment volume.
    $store = \Drupal::service('beantragt_private_files.store');
    $migration = new class($store, \Drupal::entityTypeManager(), \Drupal::database(), $state, \Drupal::time(), \Drupal::lock()) extends Migration {

      /**
       * {@inheritdoc}
       */
      protected function checkVolume(string $root, bool $resumeBinding = FALSE): void {
        Volume::requireBinding($root, \Drupal::state());
      }

    };
    $messages = [];
    $report = static function (string $message) use (&$messages): void {
      $messages[] = $message;
    };
    self::assertTrue($migration->execute('dry-run', FALSE, $report)['ok'], implode("\n", $messages));
    self::assertTrue($migration->execute('run', TRUE, $report)['ok'], implode("\n", $messages));

    $attachment_storage = \Drupal::entityTypeManager()->getStorage('application_attachment');
    $attachment = $attachment_storage->create([
      'field_file' => ['target_id' => $file->id()],
      'field_field_id' => 'proof',
      'field_schema' => ['target_id' => 1],
    ]);
    $attachment->save();
    $id = $attachment->id();
    $attachment = $attachment_storage->loadUnchanged($id);
    $attachment->get('field_guard_derivative')->appendItem(['target_id' => NULL]);
    self::assertTrue($attachment->get('field_guard_derivative')->first()->isEmpty());

    $result = $migration->execute('check', FALSE, $report);
    self::assertTrue($result['ok'], implode("\n", $messages));
    self::assertSame($result, $state->get(Migration::RESULT_STATE));
    self::assertFalse($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertSame('old proof', $store->read(self::URI, 9));
    self::assertSame(98, filesize(Paths::payload(self::URI)));

    \Drupal::database()->update('application_attachment')
      ->fields(['field_guard_derivative__target_id' => 99999])
      ->condition('id', $id)
      ->execute();
    $attachment_storage->resetCache([$id]);
    $result = $migration->execute('check', FALSE, $report);
    self::assertFalse($result['ok']);
    self::assertSame(1, $result['counts']['unresolved']);
    self::assertContains('Dangling attachment reference: application_attachment #' . $id, $messages);
  }

  /**
   * Refuses missing and mismatched historical key evidence before activation.
   */
  public function testPostUpdateRequiresAuthenticatedHistory(): void {
    $this->captureVolumeIdentity();
    $state = \Drupal::state();
    try {
      beantragt_application_post_update_enable_private_file_store();
      self::fail('An installed site must supply historical key evidence.');
    }
    catch (UpdateException $exception) {
      self::assertStringContainsString('No authenticated historical', $exception->getMessage());
    }
    self::assertNull($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertNull($state->get(PrivateFileStore::KEY_CHECK_STATE));
    self::assertFalse(\Drupal::hasService('beantragt_private_files.migration'));

    $this->insertHistoricalData();
    putenv(self::MASTER_KEY . '=' . bin2hex(random_bytes(32)));
    try {
      beantragt_application_post_update_enable_private_file_store();
      self::fail('An unrelated key must fail to authenticate historical data.');
    }
    catch (UpdateException $exception) {
      self::assertStringContainsString('mismatched', $exception->getMessage());
    }
    self::assertNull($state->get(PrivateFileStore::LEGACY_STATE));
    self::assertFalse(\Drupal::hasService('beantragt_private_files.migration'));
  }

  /**
   * Sets the marker and database state as they were captured on the old site.
   */
  private function captureVolumeIdentity(): void {
    $id = bin2hex(random_bytes(32));
    file_put_contents($this->nativePrivateRoot . '/.beantragt-private-files-volume', $id);
    \Drupal::state()->set('beantragt_private_files.volume_identity', $id);
  }

  /**
   * Stores a synthetic historical envelope in the original application table.
   */
  private function insertHistoricalData(): void {
    $dataProtection = \Drupal::service('beantragt_application.data_protection');
    $data = $dataProtection->protectData(['proof_id' => 'historical fixture'], [
      'sections' => [['fields' => [['id' => 'proof_id', 'type' => 'text', 'sensitive' => TRUE]]]],
    ]);
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    self::assertStringContainsString(ApplicationDataProtectionService::ENCRYPTED_MARKER, $json);
    \Drupal::database()->insert('application')->fields([
      'id' => 9001,
      'revision_id' => 9001,
      'uuid' => '11a87815-1122-4411-8123-990011223344',
      'uid' => 0,
      'status' => 1,
      'field_data' => $json,
    ])->execute();
    \Drupal::database()->insert('application_revision')->fields([
      'id' => 9001,
      'revision_id' => 9001,
      'uid' => 0,
      'status' => 1,
      'field_data' => $json,
    ])->execute();
  }

}
