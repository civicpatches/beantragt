<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_delivery\Kernel;

use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\AttachmentScanResult;
use Drupal\beantragt_application\Service\AttachmentScanServiceInterface;
use Drupal\beantragt_delivery\Service\ExternalResponseRepository;
use Drupal\beantragt_delivery\Service\ExternalResponseService;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\beantragt_workflow\Service\SemanticStatusChanger;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\beantragt_private_files\DeferredFileDelete;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\file\FileInterface;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\Publication;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers ingestion, replay, security scanning and explicit citizen release.
 */
#[Group('beantragt_delivery')]
#[RunTestsInSeparateProcesses]
final class ExternalResponseServiceKernelTest extends KernelTestBase {

  /**
   * Modules enabled for this test.
   *
   * @var string[]
   */
  protected static $modules = ['system'];

  /**
   * Repository under test.
   */
  private ExternalResponseRepository $repository;

  /**
   * Application mock that owns the external responses.
   */
  private ApplicationInterface $application;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $database = $this->container->get('database');
    foreach (ExternalResponseRepository::schema() as $table => $schema) {
      $database->schema()->createTable($table, $schema);
    }
    $this->repository = new ExternalResponseRepository($database);
    $this->application = $this->createMock(ApplicationInterface::class);
    $this->application->method('id')->willReturn(1);
    $this->application->method('uuid')->willReturn('application-one');
    $this->application->method('getOwnerId')->willReturn(7);
  }

  /**
   * Tests that replays keep one response and release notifies once.
   *
   * A communication on route portal (a reply without outcome would be a
   * decision and go by post without a mail).
   */
  public function testPendingReplayReleaseAndOneNotification(): void {
    $service = $this->service(TRUE, TRUE, 1);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()], isDecision: FALSE);
    self::assertSame('pending', $response['status']);
    self::assertSame(1000, $response['receivedAt']);
    self::assertNull($response['releasedAt']);
    self::assertSame('FIT-Connect', $response['source']);
    self::assertSame('pending', $response['notificationState']);
    self::assertSame([], $service->listForApplication($this->application, FALSE));
    self::assertCount(1, $service->listForApplication($this->application, TRUE));
    $duplicate = $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()], TRUE, isDecision: FALSE);
    self::assertSame($response['id'], $duplicate['id']);
    self::assertSame('pending', $duplicate['status']);
    $released = $service->release($this->application, $response['id']);
    self::assertSame('released', $released['status']);
    self::assertSame(1000, $released['releasedAt']);
    self::assertSame('sent', $released['notificationState']);
    self::assertCount(1, $service->listForApplication($this->application, FALSE));
    $service->release($this->application, $response['id']);
    self::assertSame('sent', $this->repository->find(['uuid' => $response['id']])['notification_state']);
    $service->cleanupForApplication($this->application);
    self::assertSame([], $this->repository->list(1, TRUE));
  }

  /**
   * Bulk release and pending recovery never invoke citizen mail transport.
   */
  public function testBulkReleaseAndRecoveryNeverNotifyCitizens(): void {
    $origin = $this->createMock(FieldItemListInterface::class);
    $origin->method('__get')->with('value')->willReturn('bulk');
    $this->application->method('hasField')->willReturnCallback(static fn(string $field): bool => $field === 'field_origin');
    $this->application->method('get')->with('field_origin')->willReturn($origin);
    $service = $this->service(TRUE, TRUE, 0);
    $response = $service->ingest($this->application, 'docgen', 'bulk-letter', '', 'Nachforderung', [$this->document()], TRUE);
    self::assertSame('not_applicable', $response['notificationState']);
    self::assertSame('not_applicable', $this->repository->find(['uuid' => $response['id']])['notification_state']);
    $this->container->get('database')->update('beantragt_external_response')->fields(['notification_state' => 'pending'])->execute();
    self::assertSame(1, $service->recoverPendingNotifications());
    self::assertSame([], $this->repository->pendingNotifications());
    self::assertSame('not_applicable', $service->release($this->application, $response['id'])['notificationState']);
  }

  /**
   * A filing receipt is stored for staff only and never announced.
   */
  public function testFilingReceiptStaysWithStaff(): void {
    $changer = $this->createMock(SemanticStatusChanger::class);
    $changer->expects(self::once())->method('caseSystemResponded')
      ->with($this->application, 'filed', FALSE, ['filed' => 'closed'], 'fit_connect')->willReturn(TRUE);
    $service = $this->service(TRUE, TRUE, 0, $changer);
    // Even a released flag from the sender cannot release a receipt.
    $response = $service->ingest($this->application, 'fit_connect', 'reply-filed', 'HSt-2026-10001', 'Ablagequittung', [$this->document()], TRUE, outcome: 'filed', followUp: ['filed' => 'closed']);
    self::assertSame('filing_receipt', $response['kind']);
    self::assertSame('filed', $response['outcome']);
    self::assertSame('pending', $response['status']);
    self::assertSame([], $service->listForApplication($this->application, FALSE));
    // A replay stores nothing and changes no status.
    $service->ingest($this->application, 'fit_connect', 'reply-filed', 'HSt-2026-10001', 'Ablagequittung', [$this->document()], outcome: 'filed');
    self::assertCount(1, $service->listForApplication($this->application, TRUE));
    try {
      $service->release($this->application, $response['id']);
      self::fail('A filing receipt was released.');
    }
    catch (\DomainException) {
      self::assertNull($this->repository->find(['uuid' => $response['id']])['released']);
    }
  }

  /**
   * Old responses and old callers keep working; unknown outcomes are refused.
   */
  public function testResponsesWithoutOutcomeAndUnknownOutcomes(): void {
    $changer = $this->createMock(SemanticStatusChanger::class);
    $changer->expects(self::once())->method('caseSystemResponded')
      ->with($this->application, NULL, FALSE, [], 'fit_connect')->willReturn(TRUE);
    $service = $this->service(TRUE, TRUE, 0, $changer);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-legacy', 'case-one', 'Bescheid', [$this->document()]);
    self::assertNull($response['outcome']);
    self::assertSame('decision', $response['kind']);
    try {
      $service->ingest($this->application, 'fit_connect', 'reply-unknown', 'case-one', 'Bescheid', [$this->document()], outcome: 'granted');
      self::fail('An unknown outcome was accepted.');
    }
    catch (\InvalidArgumentException) {
      self::assertNull($this->repository->findExternal('fit_connect', 'reply-unknown'));
    }
    self::assertNull($response['outcomeLabel']);
  }

  /**
   * The case system's word for the outcome is kept, only next to an outcome.
   */
  public function testOutcomeLabel(): void {
    $service = $this->service(TRUE, TRUE, 0);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-labelled', 'HSt-2026-10002', 'Festsetzungsbescheid', [$this->document()], outcome: 'approved', outcomeLabel: ' Festsetzung ');
    self::assertSame('approved', $response['outcome']);
    self::assertSame('Festsetzung', $response['outcomeLabel']);
    // Staff see the case system's word; the applicant's list carries none.
    self::assertSame('Festsetzung', $service->listForApplication($this->application, TRUE)[0]['outcomeLabel']);
    self::assertNull($service->listForApplication($this->application, FALSE)[0]['outcomeLabel'] ?? NULL);
    try {
      $service->ingest($this->application, 'fit_connect', 'reply-label-only', 'HSt-2026-10003', 'Bescheid', [$this->document()], outcomeLabel: 'Festsetzung');
      self::fail('A label without an outcome was accepted.');
    }
    catch (\InvalidArgumentException) {
      self::assertNull($this->repository->findExternal('fit_connect', 'reply-label-only'));
    }
  }

  /**
   * Tests that a failed notification is neither reported sent nor repeated.
   */
  public function testFailedNotificationDoesNotPretendSentOrRepeat(): void {
    $service = $this->service(TRUE, FALSE, 1);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()], TRUE, isDecision: FALSE);
    self::assertSame('failed', $this->repository->find(['uuid' => $response['id']])['notification_state']);
    $service->release($this->application, $response['id']);
    self::assertSame('released', $response['status']);
  }

  /**
   * Tests that a quarantined PDF is neither persisted nor notified.
   */
  public function testQuarantinedPdfNeverPersistsOrNotifies(): void {
    $service = $this->service(FALSE, FALSE, 0);
    try {
      $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()], TRUE);
      self::fail('Quarantined response was accepted.');
    }
    catch (\UnexpectedValueException) {
      self::assertSame([], $this->repository->list(1, TRUE));
    }
  }

  /**
   * Tests that a known external reply cannot move to another application.
   */
  public function testDuplicateCannotMoveToAnotherApplication(): void {
    $this->repository->insert([
      'uuid' => 'prior',
      'application_id' => 2,
      'source' => 'fit_connect',
      'external_id_hash' => hash('sha256', 'reply-one'),
      'external_reference' => 'case-other',
      'title' => 'Other',
    ], []);
    $service = $this->service(FALSE, FALSE, 0);
    $this->expectException(\UnexpectedValueException::class);
    $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()]);
  }

  /**
   * Tests that downloads reject pending and foreign-application documents.
   */
  public function testDownloadsRejectPendingApplicantAndForeignApplication(): void {
    $service = $this->service(TRUE, FALSE, 0);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', [$this->document()]);
    $other = $this->createMock(ApplicationInterface::class);
    $other->method('id')->willReturn(2);
    foreach ([[$this->application, FALSE], [$other, FALSE], [$other, TRUE]] as [$application, $staff]) {
      try {
        $service->download($application, $response['id'], $response['documents'][0]['id'], $staff);
        self::fail('Pending or foreign document was accessible.');
      }
      catch (\OutOfBoundsException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * A failed second publication rolls back the import and its first receipt.
   */
  public function testSecondPublicationFailureRollsBackOwnedFile(): void {
    $receipt = $this->createMock(Publication::class);
    $receipt->expects(self::once())->method('rollback');
    $receipt->expects(self::never())->method('commit');
    $service = $this->service(TRUE, FALSE, 0, firstPublication: $receipt);
    try {
      $documents = [$this->document(), $this->document()];
      $service->ingest($this->application, 'fit_connect', 'reply-one', 'case-one', 'Bescheid', $documents, TRUE);
      self::fail('The second write failure should abort the import.');
    }
    catch (PrivateFileException) {
      self::assertNull($this->repository->findExternal('fit_connect', 'reply-one'));
      self::assertSame([], $this->repository->documents('uuid-1'));
      self::assertFalse($this->container->get('database')->inTransaction());
    }
  }

  /**
   * Multi-document responses store their expected set and reject missing rows.
   */
  public function testIncompleteMultiDocumentSetBlocksImportVerificationReplayAndRelease(): void {
    $service = $this->service(TRUE, FALSE, 0);
    $first = $this->document('bescheid.pdf', 'first');
    $second = $this->document('rechtsbehelf.pdf', 'second');
    $documents_input = [$first, $second];
    $response = $service->ingest(
      $this->application, 'fit_connect', 'reply-multi', 'case-multi', 'Bescheid mit Anlage', $documents_input,
    );
    $stored = $this->repository->find(['uuid' => $response['id']]);
    self::assertSame(
      [$first['sha512'], $second['sha512']],
      json_decode((string) $stored['expected_documents'], TRUE, flags: JSON_THROW_ON_ERROR),
    );

    // Complete set passes import verification and rejects invalid tag counts.
    $service->verifyImport($this->application, 'fit_connect', 'reply-multi', 2);
    foreach ([0, 3, 11] as $bad_count) {
      try {
        $service->verifyImport($this->application, 'fit_connect', 'reply-multi', $bad_count);
        self::fail('Invalid expected count should fail import verification.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    // Incomplete, reordered or substituted replay payloads are rejected while
    // both stored rows remain intact.
    $third = $this->document('ersatz.pdf', 'third');
    $bad_replays = [
      [$first],
      [$second, $first],
      [$first, $third],
    ];
    foreach ($bad_replays as $bad_payload) {
      try {
        $service->ingest(
          $this->application, 'fit_connect', 'reply-multi', 'case-multi', 'Bescheid mit Anlage', $bad_payload,
        );
        self::fail('Mismatched replay payload should fail verification.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    // Unknown document UUID on an intact set fails with OutOfBoundsException.
    try {
      $service->downloadContents($this->application, $response['id'], 'unknown-doc-uuid', TRUE);
      self::fail('Unknown document UUID should throw OutOfBoundsException.');
    }
    catch (\OutOfBoundsException) {
      $this->addToAssertionCount(1);
    }

    // Mutating stored document digests or expected_documents fails closed.
    $documents = $this->repository->documents($response['id']);
    self::assertCount(2, $documents);
    $database = $this->container->get('database');
    $database->update('beantragt_external_response_document')
      ->fields(['sha512' => $documents[1]['sha512']])
      ->condition('uuid', $documents[0]['uuid'])
      ->execute();
    try {
      $service->verifyImport($this->application, 'fit_connect', 'reply-multi', 2);
      self::fail('Tampered document row sha512 was accepted.');
    }
    catch (PrivateFileException) {
      $this->addToAssertionCount(1);
    }
    $database->update('beantragt_external_response_document')
      ->fields(['sha512' => $documents[0]['sha512']])
      ->condition('uuid', $documents[0]['uuid'])
      ->execute();

    $malformed_sets = [
      '',
      'null',
      '[]',
      '{"a":"' . $first['sha512'] . '"}',
      json_encode([strtoupper($first['sha512']), $second['sha512']], JSON_THROW_ON_ERROR),
      json_encode([$second['sha512'], $first['sha512']], JSON_THROW_ON_ERROR),
    ];
    foreach ($malformed_sets as $bad_expected) {
      $database->update('beantragt_external_response')
        ->fields(['expected_documents' => $bad_expected])
        ->condition('uuid', $response['id'])
        ->execute();
      try {
        $service->verifyImport($this->application, 'fit_connect', 'reply-multi', 2);
        self::fail('Malformed or reordered expected_documents was accepted.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }
    $database->update('beantragt_external_response')
      ->fields(['expected_documents' => $stored['expected_documents']])
      ->condition('uuid', $response['id'])
      ->execute();

    // An extra third document row when two are expected fails closed across
    // import verification, release, download and replay.
    $database->insert('beantragt_external_response_document')
      ->fields([
        'uuid' => 'extra-doc-uuid',
        'response_uuid' => $response['id'],
        'file_id' => (int) $documents[1]['file_id'] + 100,
        'sha512' => $third['sha512'],
      ])
      ->execute();
    foreach ([
      fn() => $service->verifyImport($this->application, 'fit_connect', 'reply-multi', 2),
      fn() => $service->verifyImport($this->application, 'fit_connect', 'reply-multi'),
      fn() => $service->release($this->application, $response['id']),
      fn() => $service->downloadContents($this->application, $response['id'], $documents[0]['uuid'], TRUE),
      fn() => $service->ingest(
        $this->application, 'fit_connect', 'reply-multi', 'case-multi', 'Bescheid mit Anlage', $documents_input,
      ),
    ] as $extra_row_operation) {
      try {
        $extra_row_operation();
        self::fail('Extra stored document row was accepted.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }
    $database->delete('beantragt_external_response_document')
      ->condition('uuid', 'extra-doc-uuid')
      ->execute();

    // Remove the second document row while keeping the first row intact.
    $database->delete('beantragt_external_response_document')
      ->condition('uuid', $documents[1]['uuid'])
      ->execute();

    $applicant = $this->createMock(AccountInterface::class);
    $applicant->method('id')->willReturn(7);
    foreach ([
      fn() => $service->verifyImport($this->application, 'fit_connect', 'reply-multi', 2),
      fn() => $service->verifyImport($this->application, 'fit_connect', 'reply-multi'),
      fn() => $service->release($this->application, $response['id']),
      fn() => $service->downloadContents($this->application, $response['id'], $documents[0]['uuid'], TRUE),
      fn() => $service->ingest(
        $this->application, 'fit_connect', 'reply-multi', 'case-multi', 'Bescheid mit Anlage', $documents_input,
      ),
    ] as $operation) {
      try {
        $operation();
        self::fail('Incomplete stored document set was accepted.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    // Even an already-released response refuses partial downloads and never
    // records applicant retrieval evidence when a sibling row is missing.
    $database->update('beantragt_external_response')
      ->fields(['released' => 1000, 'available' => 1000])
      ->condition('uuid', $response['id'])
      ->execute();
    try {
      $service->downloadContents($this->application, $response['id'], $documents[0]['uuid'], FALSE, $applicant);
      self::fail('Applicant received a partial multi-document notice.');
    }
    catch (PrivateFileException) {
      self::assertNull($this->repository->find(['uuid' => $response['id']])['retrieved']);
    }
  }

  /**
   * Update 10018 is idempotent and legacy rows require an expected tag count.
   */
  public function testUpdate10018AddsExpectedDocumentsAndLegacyRowsRequireTagCount(): void {
    require_once dirname(__DIR__, 3) . '/beantragt_delivery.install';
    $database = $this->container->get('database');
    $database->schema()->dropTable('beantragt_external_response');
    $legacy_schema = ExternalResponseRepository::schema()['beantragt_external_response'];
    unset($legacy_schema['fields']['expected_documents']);
    $database->schema()->createTable('beantragt_external_response', $legacy_schema);
    self::assertFalse($database->schema()->fieldExists('beantragt_external_response', 'expected_documents'));

    beantragt_delivery_update_10018();
    beantragt_delivery_update_10018();
    self::assertTrue($database->schema()->fieldExists('beantragt_external_response', 'expected_documents'));

    $service = $this->service(TRUE, TRUE, 1);
    $response = $service->ingest($this->application, 'fit_connect', 'reply-legacy-set', 'case-legacy', 'Bescheid', [$this->document()]);
    $database->update('beantragt_external_response')
      ->fields(['expected_documents' => NULL])
      ->condition('uuid', $response['id'])
      ->execute();

    foreach ([
      fn() => $service->verifyImport($this->application, 'fit_connect', 'reply-legacy-set'),
      fn() => $service->release($this->application, $response['id']),
      fn() => $service->downloadContents(
        $this->application, $response['id'], $response['documents'][0]['id'], TRUE,
      ),
    ] as $legacy_operation) {
      try {
        $legacy_operation();
        self::fail('Legacy FIT-Connect row without stored set or ack tags passed.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    try {
      $service->verifyImport($this->application, 'fit_connect', 'reply-legacy-set', 2);
      self::fail('Legacy row with one document passed expected count of two.');
    }
    catch (PrivateFileException) {
      $this->addToAssertionCount(1);
    }

    $service->verifyImport($this->application, 'fit_connect', 'reply-legacy-set', 1);

    // Multi-document docgen responses replay cleanly when complete, fail closed
    // when expected_documents is NULL, and are backfilled by update 10018.
    $doc_one = $this->document('brief.pdf', 'docgen-one');
    $doc_two = $this->document('deckblatt.pdf', 'docgen-two');
    $docgen = $service->ingest(
      $this->application, 'docgen', 'docgen-legacy', '', 'Schreiben', [$doc_one, $doc_two], FALSE, isDecision: FALSE,
    );
    $docgen_replay = $service->ingest(
      $this->application, 'docgen', 'docgen-legacy', '', 'Schreiben', [$doc_one, $doc_two], FALSE, isDecision: FALSE,
    );
    self::assertSame($docgen['id'], $docgen_replay['id']);
    foreach ([[$doc_one], [$doc_two, $doc_one]] as $bad_docgen_replay) {
      try {
        $service->ingest(
          $this->application, 'docgen', 'docgen-legacy', '', 'Schreiben', $bad_docgen_replay, FALSE, isDecision: FALSE,
        );
        self::fail('Incomplete or reordered multi-document docgen replay passed.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    $database->update('beantragt_external_response')
      ->fields(['expected_documents' => NULL])
      ->condition('uuid', $docgen['id'])
      ->execute();
    foreach ([
      fn() => $service->verifyImport($this->application, 'docgen', 'docgen-legacy'),
      fn() => $service->release($this->application, $docgen['id']),
    ] as $unbackfilled_docgen_op) {
      try {
        $unbackfilled_docgen_op();
        self::fail('Docgen row with NULL expected_documents passed before backfill.');
      }
      catch (PrivateFileException) {
        $this->addToAssertionCount(1);
      }
    }

    beantragt_delivery_update_10018();
    self::assertSame(
      [$doc_one['sha512'], $doc_two['sha512']],
      json_decode((string) $this->repository->find(['uuid' => $docgen['id']])['expected_documents'], TRUE, flags: JSON_THROW_ON_ERROR),
    );
    self::assertSame('released', $service->release($this->application, $docgen['id'])['status']);
  }

  /**
   * Builds the service under test with scanner, file, mailer and lock doubles.
   */
  private function service(bool $clean, bool $sent, int $notifications, ?SemanticStatusChanger $changer = NULL, ?Publication $firstPublication = NULL): ExternalResponseService {
    $files = [];
    $next_id = 12;
    $file_storage = $this->createMock(EntityStorageInterface::class);
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn([]);
    $file_storage->method('getQuery')->willReturn($query);
    $file_storage->method('load')->willReturnCallback(static function (int|string $id) use (&$files): ?FileInterface {
      return $files[(int) $id]['file'] ?? NULL;
    });
    $app_storage = $this->createMock(EntityStorageInterface::class);
    $app_storage->method('load')->with(1)->willReturn($this->application);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([['application', $app_storage], ['file', $file_storage]]);
    $store = $this->createMock(PrivateFileStore::class);
    $store->method('exists')->willReturn(TRUE);
    $store->method('read')->willReturnCallback(static function (FileInterface $file) use (&$files): string {
      return $files[(int) $file->id()]['bytes'] ?? '';
    });
    $store->method('plaintextSize')->willReturnCallback(static function (FileInterface $file) use (&$files): int {
      return strlen($files[(int) $file->id()]['bytes'] ?? '');
    });
    $store->method('writeWithReceipt')->willReturnCallback(function (string $plaintext, string $destination) use (&$files, &$next_id, $firstPublication): array {
      if ($firstPublication !== NULL && $files !== []) {
        throw new PrivateFileException('Simulated second write failure.');
      }
      $id = $next_id++;
      $filename = 'bescheid.pdf';
      $file = $this->createMock(FileInterface::class);
      $file->method('id')->willReturn($id);
      $file->method('getFileUri')->willReturn($destination);
      $file->method('setFilename')->willReturnCallback(static function (string $name) use (&$filename, $file): FileInterface {
        $filename = $name;
        return $file;
      });
      $file->method('getFilename')->willReturnCallback(static function () use (&$filename): string {
        return $filename;
      });
      $response_uuid = basename(dirname($destination));
      $file->method('setPermanent')->willReturnCallback(function () use ($file, $response_uuid): FileInterface {
        self::assertNotEmpty($this->repository->documents($response_uuid));
        self::assertTrue($this->container->get('database')->inTransaction());
        return $file;
      });
      $files[$id] = ['file' => $file, 'bytes' => $plaintext];
      return [$file, $firstPublication ?? $this->createMock(Publication::class)];
    });
    if (!$clean) {
      $store->expects(self::never())->method('writeWithReceipt');
    }
    $deferred = $this->createMock(DeferredFileDelete::class);
    $scanner = $this->createMock(AttachmentScanServiceInterface::class);
    $scanner->method('scan')->willReturn(new AttachmentScanResult($clean ? 'clean' : 'quarantined'));
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $uuid = $this->createMock(UuidInterface::class);
    $i = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$i): string {
      return 'uuid-' . ++$i;
    });
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1000);
    $mailer = $this->createMock(NotificationMailer::class);
    $mailer->expects(self::exactly($notifications))->method('sendCitizenNotificationWithResult')->with($this->application, 'external_response_available')->willReturn($sent);
    return new ExternalResponseService($this->repository, $manager, $deferred, $store, $scanner, new ApplicationDependentMutationLock($manager, $lock), $uuid, $time, $mailer, $changer);
  }

  /**
   * Returns a valid PDF document payload for ingestion.
   */
  private function document(string $filename = 'bescheid.pdf', string $marker = 'default'): array {
    $bytes = "%PDF-1.4\n% " . $marker . "\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";
    return [
      'bytes' => $bytes,
      'filename' => $filename,
      'mimeType' => 'application/pdf',
      'sha512' => hash('sha512', $bytes),
    ];
  }

}
