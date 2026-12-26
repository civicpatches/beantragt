<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Service\AttachmentScanResult;
use Drupal\beantragt_application\Service\AttachmentStorageQuota;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\Core\File\FileExists;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests attachment quota aggregates against real SQL storage.
 */
#[CoversClass(AttachmentStorageQuota::class)]
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class AttachmentStorageQuotaKernelTest extends GroupKernelTestBase {

  use NativePrivateFilesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth',
    'datetime',
    'file',
    'jsonapi',
    'json_form_widget',
    'language',
    'serialization',
    'beantragt_schema',
    'beantragt_workflow_status',
    'beantragt_application',
    'beantragt_group',
    'beantragt_roles_api',
    'beantragt_workflow',
    'beantragt_notification',
    'beantragt_comment',
    'beantragt_private_files',
  ];

  /**
   * Quota service under test.
   */
  private AttachmentStorageQuota $quota;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['user', 'beantragt_group', 'beantragt_application']);
    $this->installEntitySchema('file');
    $this->installEntitySchema('form_schema');
    $this->installEntitySchema('workflow_status');
    $this->installEntitySchema('application');
    $this->installEntitySchema('application_attachment');
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', ['beantragt_ref_sequence']);

    $this->quota = $this->container->get('beantragt_application.attachment_storage_quota');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->cleanNativePrivateFiles();
    parent::tearDown();
  }

  /**
   * Retention removes expired unsubmitted quarantine payloads and rows.
   */
  public function testRetentionRemovesExpiredUnsubmittedQuarantine(): void {
    $this->prepareNativePrivateFiles();
    $this->installSchema('file', ['file_usage']);
    $this->config('beantragt_application.settings')->set('data_retention_days', 0)->save();
    $this->insertForm(11, 7);
    $this->insertApplication(101, 11, 7);

    $store = $this->container->get('beantragt_private_files.store');
    $now = $this->container->get('datetime.time')->getRequestTime();
    $files = [];
    foreach ([
      1001 => [NULL, 'uploaded', $now - 1],
      1002 => [NULL, 'uploaded', $now + 60],
      1003 => [101, 'uploaded', $now - 1],
      1004 => [101, 'claimed', $now - 1],
    ] as $id => [$application, $status, $expires]) {
      $file = $store->write('quarantine fixture', "private://application_attachments/2026-12/00000000-0000-4000-8000-000000000011/evidence/$id.pdf", FileExists::Error);
      $files[$id] = $file;
      $this->insertAttachment($id, 11, $application, 18, $status, AttachmentScanResult::STATUS_QUARANTINED, $expires, (int) $file->id());
    }

    $jurisdiction = $this->jurisdiction(7);
    self::assertSame(36, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction));
    $retention = $this->container->get('beantragt_application.retention_cleanup');
    $dry_run = $retention->run(TRUE)['unclaimedAttachmentUploads'];
    self::assertSame(['matched' => 1, 'deleted' => 0], $dry_run['unclaimedAttachmentUploads']);
    self::assertFileExists(Paths::payload($files[1001]->getFileUri()));

    $transaction = $this->container->get('database')->startTransaction();
    $retention->run();
    self::assertFalse($store->exists($files[1001]));
    $transaction->rollBack();
    unset($transaction);

    $attachment_storage = $this->entityTypeManager()->getStorage('application_attachment');
    $file_storage = $this->entityTypeManager()->getStorage('file');
    self::assertNotNull($attachment_storage->loadUnchanged(1001));
    self::assertNotNull($file_storage->loadUnchanged($files[1001]->id()));
    self::assertSame('quarantine fixture', $store->read($files[1001], 100));
    self::assertSame(36, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction));

    $report = $retention->run()['unclaimedAttachmentUploads'];
    self::assertSame(['matched' => 1, 'deleted' => 1], $report['unclaimedAttachmentUploads']);
    self::assertSame(['matched' => 1, 'deleted' => 1, 'scheduled' => 0], $report['unclaimedAttachmentFiles']);
    self::assertNull($attachment_storage->loadUnchanged(1001));
    self::assertNull($file_storage->loadUnchanged($files[1001]->id()));
    self::assertFalse($store->exists($files[1001]));
    self::assertSame(18, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction));
    foreach ([1002, 1003, 1004] as $id) {
      self::assertNotNull($attachment_storage->loadUnchanged($id));
      self::assertNotNull($file_storage->loadUnchanged($files[$id]->id()));
      self::assertTrue($store->exists($files[$id]));
    }
  }

  /**
   * Retains expired quarantine when a file is shared or at a foreign path.
   */
  public function testRetentionPreservesAmbiguousQuarantineReferences(): void {
    $this->prepareNativePrivateFiles();
    $this->installSchema('file', ['file_usage']);
    $this->config('beantragt_application.settings')->set('data_retention_days', 0)->save();
    $this->insertForm(11, 7);
    $this->insertApplication(101, 11, 7);
    $store = $this->container->get('beantragt_private_files.store');
    $expires = $this->container->get('datetime.time')->getRequestTime() - 1;
    $directory = 'private://application_attachments/2026-12/00000000-0000-4000-8000-000000000011/evidence/';
    $original = $store->write('shared original', $directory . 'shared.pdf', FileExists::Error);
    $outside = $store->write('foreign path', 'private://application_comments/101/comment-attachments/foreign.pdf', FileExists::Error);
    $derivative = $store->write('shared derivative', 'private://application_attachments/derivatives/2026-12/00000000-0000-4000-8000-000000000011/evidence/20000000-0000-4000-8000-000000001005.pdf', FileExists::Error);
    $this->insertAttachment(1001, 11, NULL, 18, 'uploaded', AttachmentScanResult::STATUS_QUARANTINED, $expires, (int) $original->id());
    $this->insertAttachment(1002, 11, 101, 18, 'claimed', fileId: (int) $original->id(), derivativeFileId: (int) $derivative->id());
    $this->insertAttachment(1003, 11, NULL, 18, 'uploaded', AttachmentScanResult::STATUS_QUARANTINED, $expires, (int) $outside->id());
    $unique_original = $store->write('unique original', $directory . 'unique.pdf', FileExists::Error);
    $this->insertAttachment(1005, 11, NULL, 18, 'uploaded', AttachmentScanResult::STATUS_QUARANTINED, $expires, (int) $unique_original->id(), (int) $derivative->id());

    $result = $this->container->get('beantragt_application.retention_cleanup')->run()['unclaimedAttachmentUploads'];

    self::assertSame(['matched' => 3, 'deleted' => 0], $result['unclaimedAttachmentUploads']);
    $attachment_storage = $this->entityTypeManager()->getStorage('application_attachment');
    foreach ([1001, 1002, 1003, 1005] as $id) {
      self::assertNotNull($attachment_storage->loadUnchanged($id));
    }
    foreach ([$original, $outside, $derivative, $unique_original] as $file) {
      self::assertTrue($store->exists($file));
    }
  }

  /**
   * A claim snapshot cannot overwrite the winner after its lock has expired.
   */
  public function testStaleClaimCannotOverwriteBindingAfterLockExpiry(): void {
    $this->insertForm(11, 7);
    $this->insertApplication(101, 11, 7);
    $this->insertApplication(102, 11, 7);
    $this->insertAttachment(1001, 11, NULL, 18, 'uploaded');

    $database = $this->container->get('database');
    $this->container->set('lock', new DatabaseLockBackend($database));
    $claims = $this->container->get('beantragt_application.public_attachment_claims');
    $attachment_storage = $this->entityTypeManager()->getStorage('application_attachment');
    $applications = $this->entityTypeManager()->getStorage('application');
    $stale = $attachment_storage->load(1001);
    $lock_names = $claims->acquireClaimLocks([$stale]);
    self::assertNotNull($lock_names);
    $database->update('semaphore')->fields(['expire' => 1])->condition('name', reset($lock_names))->execute();

    $winner_lock = new DatabaseLockBackend($database);
    self::assertTrue($winner_lock->acquire(reset($lock_names)));
    $transaction = $database->startTransaction();
    $claims->claim([$attachment_storage->loadUnchanged(1001)], $applications->load(101));
    $transaction->commitOrRelease();
    $winner_lock->release(reset($lock_names));

    $transaction = $database->startTransaction();
    $bound = $claims->claim([$stale], $applications->load(102));
    $transaction->commitOrRelease();
    $claims->releaseLocks($lock_names);

    self::assertSame('101', (string) $attachment_storage->loadUnchanged(1001)->get('field_application')->target_id);
    self::assertFalse($bound);
  }

  /**
   * Reserves the stored derivative delta under the same lock as publication.
   */
  public function testDerivativeQuotaCountsFrameAndCreditsReplacement(): void {
    $jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Derivative quota',
      'field_jur_config' => json_encode(['uploads' => ['maxStorageBytes' => 289]], JSON_THROW_ON_ERROR),
    ]);
    $id = (int) $jurisdiction->id();
    $this->insertForm(11, $id);
    $this->insertApplication(101, 11, $id);
    $this->insertAttachment(1001, 11, 101, 100, 'claimed');

    $form = $this->entityTypeManager()->getStorage('form_schema')->create([
      'field_jurisdiction' => $id,
    ]);
    $dispatcher = $this->container->get('beantragt_application.attachment_analysis_dispatcher');
    $reserve = new \ReflectionMethod($dispatcher, 'acquireDerivativeQuotaLock');
    $uri = 'private://application_attachments/derivatives/proof.pdf';
    $lock = $this->container->get('lock');
    try {
      $reserve->invoke($dispatcher, $form, 101, $uri);
      self::fail('The ciphertext frame must count towards the quota.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('quota would be exceeded', $exception->getMessage());
    }
    $lock->release($reserve->invoke($dispatcher, $form, 100, $uri));

    $this->insertFile(503, 100 + PrivateFileStore::OVERHEAD);
    $this->container->get('database')->update('file_managed')->fields(['uri' => $uri])->condition('fid', 503)->execute();
    $this->container->get('database')->update('application_attachment')
      ->fields(['field_guard_derivative__target_id' => 503])->condition('id', 1001)->execute();
    self::assertSame(289, $this->quota->usageForJurisdiction($jurisdiction)['usedStorageBytes']);
    $lock->release($reserve->invoke($dispatcher, $form, 100, $uri));
    try {
      $reserve->invoke($dispatcher, $form, 100, $uri . '.new');
      self::fail('Only the already counted URI can credit the replacement.');
    }
    catch (\RuntimeException $exception) {
      self::assertStringContainsString('quota would be exceeded', $exception->getMessage());
    }
  }

  /**
   * The aggregate matches the previous entity-by-entity size calculation.
   */
  public function testAggregateMatchesPreviousEntityBasedSum(): void {
    $this->insertForm(11, 7);
    $this->insertForm(12, 8);
    $this->insertApplication(101, 11, 7);
    $this->insertApplication(102, 12, 8);
    $this->insertFile(501, 200);
    $this->insertFile(502, 125);
    $this->insertFile(503, 75);
    $this->insertFile(505, 50);

    $sizes = [125, 0, -25, 875];
    foreach ($sizes as $delta => $size) {
      $this->insertAttachment(
        1001 + $delta,
        11,
        101,
        $size,
        'claimed',
        fileId: $delta === 0 ? 502 : NULL,
        derivativeFileId: $delta < 2 ? 503 : NULL,
      );
    }
    $this->insertAttachment(2001, 12, 102, 5000, 'claimed', fileId: 505);
    $this->insertComment(301, 101, [501, 501, 502, 503, 505]);
    $this->insertComment(302, 101, [506]);

    $previous_attachment_sum = array_sum(array_map(
      static fn(int $size): int => max(0, $size),
      $sizes,
    ));
    $previous_derivative_sum = 75;
    $previous_legacy_comment_sum = 200 + 200 + 50;

    $this->assertSame([
      'usedStorageBytes' => $previous_attachment_sum + $previous_derivative_sum + $previous_legacy_comment_sum,
      'attachmentCount' => count($sizes) + 3,
    ], $this->quota->usageForJurisdiction($this->jurisdiction(7)));
  }

  /**
   * Pending bytes are filtered to the jurisdiction before aggregation.
   */
  public function testPendingAggregateIsJurisdictionScoped(): void {
    $this->insertForm(11, 7);
    $this->insertForm(12, 8);
    $this->insertForm(13, NULL, 701);
    $this->insertForm(14, NULL, NULL, 7);
    $this->insertForm(15, NULL, NULL, 702);
    $this->insertForm(16, NULL, 801);
    $this->insertOrganisationScope(701, 7);
    $this->insertOrganisationScope(702, 7);
    $this->insertOrganisationScope(801, 8);
    $this->insertApplication(101, 11, 7);
    $now = $this->container->get('datetime.time')->getRequestTime();

    $this->insertAttachment(1001, 11, NULL, 100, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(1002, 11, NULL, 200, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now - 1);
    $this->insertAttachment(1003, 11, NULL, 300, 'uploaded', AttachmentScanResult::STATUS_QUARANTINED, $now - 1);
    $this->insertAttachment(1004, 11, 101, 400, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(1005, 11, NULL, 500, 'claimed', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(2001, 12, NULL, 1000, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(1006, 13, NULL, 50, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(1007, 14, NULL, 60, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(1008, 15, NULL, 70, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);
    $this->insertAttachment(2002, 16, NULL, 1100, 'uploaded', AttachmentScanResult::STATUS_CLEAN, $now + 300);

    $this->assertSame(
      580,
      $this->quota->pendingUploadBytesForJurisdiction($this->jurisdiction(7)),
    );
  }

  /**
   * Counts open reservations for one sender across forms in one jurisdiction.
   */
  public function testPendingBytesAreScopedToTenantAndSender(): void {
    $this->insertForm(11, 7);
    $this->insertForm(12, 7);
    $this->insertForm(21, 8);
    $this->insertApplication(101, 11, 7);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $sender = hash('sha256', 'sender one');
    $other = hash('sha256', 'sender two');
    $this->insertAttachment(1001, 11, NULL, 40, 'uploaded', claimExpires: $now + 60, senderHash: $sender);
    $this->insertAttachment(1002, 12, NULL, 30, 'uploaded', claimExpires: $now + 60, senderHash: $sender);
    $this->insertAttachment(1003, 11, NULL, 50, 'uploaded', claimExpires: $now + 60, senderHash: $other);
    $this->insertAttachment(1004, 11, NULL, 60, 'uploaded', claimExpires: $now - 1, senderHash: $sender);
    $this->insertAttachment(1005, 11, 101, 70, 'claimed', claimExpires: $now + 60, senderHash: $sender);
    $this->insertAttachment(1006, 21, NULL, 80, 'uploaded', claimExpires: $now + 60, senderHash: $sender);
    $this->insertAttachment(1007, 11, NULL, 90, 'uploaded', claimExpires: $now + 60);

    $jurisdiction = $this->jurisdiction(7);
    self::assertSame(70, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction, $sender));
    self::assertSame(50, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction, $other));
    self::assertSame(210, $this->quota->pendingUploadBytesForJurisdiction($jurisdiction));
    self::assertSame(80, $this->quota->pendingUploadBytesForJurisdiction($this->jurisdiction(8), $sender));
  }

  /**
   * Inserts a minimal form schema row for an aggregate fixture.
   */
  private function insertForm(
    int $id,
    ?int $jurisdictionId,
    ?int $organisationId = NULL,
    ?int $groupId = NULL,
  ): void {
    $database = $this->container->get('database');
    $database->insert('form_schema_revision')->fields([
      'id' => $id,
      'revision_id' => $id,
      'uid' => 0,
      'status' => 1,
      'label' => 'Quota form ' . $id,
    ])->execute();
    $database->insert('form_schema')
      ->fields([
        'id' => $id,
        'revision_id' => $id,
        'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
        'uid' => 0,
        'status' => 1,
        'label' => 'Quota form ' . $id,
        'field_jurisdiction' => $jurisdictionId,
        'field_organisation' => $organisationId,
        'field_group' => $groupId,
      ])
      ->execute();
  }

  /**
   * Inserts an organisation-to-jurisdiction scope relation.
   */
  private function insertOrganisationScope(int $organisationId, int $jurisdictionId): void {
    $this->container->get('database')->insert('group__field_jurisdiction')
      ->fields([
        'bundle' => 'org',
        'deleted' => 0,
        'entity_id' => $organisationId,
        'revision_id' => $organisationId,
        'langcode' => 'en',
        'delta' => 0,
        'field_jurisdiction_target_id' => $jurisdictionId,
      ])
      ->execute();
  }

  /**
   * Inserts a minimal application row for an aggregate fixture.
   */
  private function insertApplication(int $id, int $schemaId, int $jurisdictionId): void {
    $database = $this->container->get('database');
    $database->insert('application_revision')->fields([
      'id' => $id,
      'revision_id' => $id,
      'uid' => 0,
      'status' => 1,
    ])->execute();
    $database->insert('application')
      ->fields([
        'id' => $id,
        'revision_id' => $id,
        'uuid' => sprintf('10000000-0000-4000-8000-%012d', $id),
        'uid' => 0,
        'status' => 1,
        'field_schema' => $schemaId,
        'field_jurisdiction' => $jurisdictionId,
      ])
      ->execute();
  }

  /**
   * Inserts a minimal attachment row for an aggregate fixture.
   */
  private function insertAttachment(
    int $id,
    int $schemaId,
    ?int $applicationId,
    int $size,
    string $uploadStatus,
    string $scanStatus = AttachmentScanResult::STATUS_CLEAN,
    ?int $claimExpires = NULL,
    ?int $fileId = NULL,
    ?int $derivativeFileId = NULL,
    ?string $senderHash = NULL,
  ): void {
    $this->container->get('database')->insert('application_attachment')
      ->fields([
        'id' => $id,
        'uuid' => sprintf('20000000-0000-4000-8000-%012d', $id),
        'uid' => 0,
        'field_file__target_id' => $fileId,
        'field_schema' => $schemaId,
        'field_application' => $applicationId,
        'field_field_id' => 'evidence',
        'field_claim_expires' => $claimExpires,
        'field_upload_sender_hash' => $senderHash,
        'field_upload_status' => $uploadStatus,
        'field_analysis_status' => 'not_requested',
        'field_scan_status' => $scanStatus,
        'field_size' => $size,
        'field_guard_derivative__target_id' => $derivativeFileId,
      ])
      ->execute();
  }

  /**
   * Inserts a managed file row for aggregate fixtures.
   */
  private function insertFile(int $id, int $size): void {
    $this->container->get('database')->insert('file_managed')
      ->fields([
        'fid' => $id,
        'uuid' => sprintf('30000000-0000-4000-8000-%012d', $id),
        'langcode' => 'en',
        'uid' => 0,
        'filename' => 'quota-' . $id . '.pdf',
        'uri' => 'private://quota-' . $id . '.pdf',
        'filemime' => 'application/pdf',
        'filesize' => $size,
        'status' => 1,
        'created' => 1,
        'changed' => 1,
      ])
      ->execute();
  }

  /**
   * Inserts one comment and its file reference rows.
   *
   * @param int $id
   *   Comment ID.
   * @param int $applicationId
   *   ID of the application the comment belongs to.
   * @param int[] $fileIds
   *   Referenced file IDs in field order.
   */
  private function insertComment(int $id, int $applicationId, array $fileIds): void {
    $this->container->get('database')->insert('application_comment')
      ->fields([
        'id' => $id,
        'uuid' => sprintf('40000000-0000-4000-8000-%012d', $id),
        'uid' => 0,
        'status' => 1,
        'field_application' => $applicationId,
        'field_body' => 'Quota fixture',
        'field_author_role' => 'citizen',
        'field_visibility' => 'public',
        'created' => 1,
      ])
      ->execute();

    $insert = $this->container->get('database')->insert('application_comment__field_attachments')
      ->fields([
        'bundle',
        'deleted',
        'entity_id',
        'revision_id',
        'langcode',
        'delta',
        'field_attachments_target_id',
      ]);
    foreach ($fileIds as $delta => $file_id) {
      $insert->values([
        'application_comment',
        0,
        $id,
        $id,
        'en',
        $delta,
        $file_id,
      ]);
    }
    $insert->execute();
  }

  /**
   * Builds a jurisdiction reference for service calls.
   */
  private function jurisdiction(int $id): GroupInterface {
    $jurisdiction = $this->createMock(GroupInterface::class);
    $jurisdiction->method('id')->willReturn($id);
    return $jurisdiction;
  }

}
