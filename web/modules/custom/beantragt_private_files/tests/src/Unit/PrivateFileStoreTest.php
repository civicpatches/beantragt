<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_private_files\Unit;

use Defuse\Crypto\Encoding;
use Defuse\Crypto\Key;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\PrivateFileTooLargeException;
use Drupal\beantragt_private_files\Scratch;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises native storage and authenticated framing with synthetic keys.
 */
#[Group('beantragt_private_files')]
final class PrivateFileStoreTest extends UnitTestCase {

  private const URI = 'private://application_attachments/case/attachment.pdf';
  private const KEY_ENV = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';

  /**
   * Native private directory for this test.
   */
  private string $privateRoot;
  /**
   * Generated synthetic master key.
   */
  private string $key;
  /**
   * Previous value of the isolated test key.
   */
  private string|false $previousKey;
  /**
   * Whether the site accepts plaintext during transition.
   */
  private bool $legacy = FALSE;
  /**
   * The verifier for the configured synthetic key.
   */
  private ?string $verifier = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->privateRoot = sys_get_temp_dir() . '/pfe-unit-' . bin2hex(random_bytes(10));
    mkdir($this->privateRoot, 0700);
    $this->previousKey = getenv(self::KEY_ENV);
    $this->key = bin2hex(random_bytes(32));
    putenv(self::KEY_ENV . '=' . $this->key);
    new Settings(['file_private_path' => $this->privateRoot, 'file_temp_path' => '/dev/shm']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->privateRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iter as $entry) {
      $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->privateRoot);
    putenv($this->previousKey === FALSE ? self::KEY_ENV : self::KEY_ENV . '=' . $this->previousKey);
    parent::tearDown();
  }

  /**
   * Returns a store with injectable native IO operations.
   */
  private function store(?string $fault = NULL): PrivateFileStore {
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(fn ($key, $default = NULL) => match ($key) {
      PrivateFileStore::LEGACY_STATE => $this->legacy,
      PrivateFileStore::KEY_CHECK_STATE => $this->verifier,
      default => $default,
    });
    return new class($this->createMock(EntityTypeManagerInterface::class), $this->createMock(AccountInterface::class), $this->createMock(Connection::class), $state, new NullLogger(), $fault) extends PrivateFileStore {

      /**
       * Whether the injected cleanup fault has fired.
       */
      private bool $failed = FALSE;

      public function __construct($entities, $current_user, $database, $state, $logger, private readonly ?string $fault) {
        parent::__construct($entities, $current_user, $database, $state, $logger);
      }

      /**
       * {@inheritdoc}
       */
      protected function writeChunk(mixed $stream, string $bytes): int|false {
        return match ($this->fault) {
          'zero' => 0,
          'short' => parent::writeChunk($stream, substr($bytes, 0, 3)),
          default => parent::writeChunk($stream, $bytes),
        };
      }

      /**
       * {@inheritdoc}
       */
      protected function readChunk(mixed $stream, int $length): string|false {
        return match ($this->fault) {
          'readback' => str_repeat('x', $length),
          'no-progress' => '',
          'short-read' => parent::readChunk($stream, min(2, $length)),
          default => parent::readChunk($stream, $length),
        };
      }

      /**
       * {@inheritdoc}
       */
      protected function flush(mixed $stream): bool {
        return $this->fault !== 'flush' && parent::flush($stream);
      }

      /**
       * {@inheritdoc}
       */
      protected function sync(mixed $stream): bool {
        return $this->fault !== 'sync' && parent::sync($stream);
      }

      /**
       * {@inheritdoc}
       */
      protected function close(mixed $stream): bool {
        return parent::close($stream) && $this->fault !== 'close';
      }

      /**
       * {@inheritdoc}
       */
      protected function link(string $stage, string $destination): bool {
        return $this->fault !== 'link' && parent::link($stage, $destination);
      }

      /**
       * {@inheritdoc}
       */
      protected function rename(string $stage, string $destination): bool {
        return $this->fault !== 'rename' && parent::rename($stage, $destination);
      }

      /**
       * {@inheritdoc}
       */
      protected function unlink(string $path): bool {
        if ($this->fault === 'retry-cleanup' && !$this->failed) {
          $this->failed = TRUE;
          return FALSE;
        }
        return $this->fault !== 'cleanup' && parent::unlink($path);
      }

    };
  }

  /**
   * Round-trips empty and nonempty files with exact plaintext bounds.
   */
  #[DataProvider('payloads')]
  public function testFrame(string $bytes): void {
    $store = $this->store('short');
    $store->writeUnmanaged($bytes, self::URI)->commit();
    $path = Paths::payload(self::URI);
    $stored = file_get_contents($path);
    self::assertSame("BTF\x01\x01", substr($stored, 0, 5));
    self::assertSame(strlen($bytes) + 89, strlen($stored));
    self::assertSame(0600, fileperms($path) & 0777);
    self::assertSame($bytes, $this->store('short-read')->read(self::URI, strlen($bytes)));
    self::assertSame(strlen($bytes), $store->plaintextSize(self::URI));
    self::assertSame(hash('sha256', $bytes), $store->sha256(self::URI, strlen($bytes)));
    if ($bytes !== '') {
      self::assertStringNotContainsString($bytes, $stored);
      $this->expectException(PrivateFileTooLargeException::class);
      $store->read(self::URI, strlen($bytes) - 1);
    }
  }

  /**
   * Provides empty and nonempty payloads.
   */
  public static function payloads(): array {
    return [[''], ['standalone marker for native encryption']];
  }

  /**
   * Refuses version changes, truncation and authenticated-frame corruption.
   */
  #[DataProvider('corruptions')]
  public function testCorruptedFrame(string $mutation): void {
    $store = $this->store();
    $store->writeUnmanaged('marker', self::URI)->commit();
    $path = Paths::payload(self::URI);
    $frame = file_get_contents($path);
    $changed = match ($mutation) {
      'magic-b' => substr_replace($frame, 'X', 0, 1),
      'magic-t' => substr_replace($frame, 'X', 1, 1),
      'magic-f' => substr_replace($frame, 'X', 2, 1),
      'format' => substr_replace($frame, "\x02", 3, 1),
      'key-version' => substr_replace($frame, "\x02", 4, 1),
      'header' => 'BTF',
      'frame' => substr($frame, 0, 30),
      'mac' => substr_replace($frame, $frame[-1] ^ "\x01", -1, 1),
      'trailing' => $frame . 'x',
      'wrong-key' => $frame,
    };
    if ($mutation === 'wrong-key') {
      putenv(self::KEY_ENV . '=' . bin2hex(random_bytes(32)));
    }
    file_put_contents($path, $changed);
    $this->legacy = TRUE;
    $this->expectException(PrivateFileException::class);
    $store->read(self::URI, 100);
  }

  /**
   * Provides invalid native frames.
   */
  public static function corruptions(): array {
    return array_map(static fn ($name) => [$name], [
      'magic-b', 'magic-t', 'magic-f', 'format', 'key-version', 'header', 'frame', 'mac', 'trailing', 'wrong-key',
    ]);
  }

  /**
   * Requires the same shared key identity and separates derivation purposes.
   */
  public function testKeyVerifierAndPurpose(): void {
    $this->verifier = PrivateFileStore::keyVerifier();
    $store = $this->store();
    $derived = hash_hkdf('sha256', hex2bin($this->key), 32, 'beantragt_application_field_data_v1');
    $key = Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, $derived));
    self::assertNotSame($key->saveToAsciiSafeString(), $store->key()->saveToAsciiSafeString());
    putenv(self::KEY_ENV . '=' . bin2hex(random_bytes(32)));
    $this->expectException(PrivateFileException::class);
    $store->key();
  }

  /**
   * Enforces scope, legacy transition and intentionally excluded documents.
   */
  public function testLegacyAndExclusions(): void {
    $store = $this->store();
    file_put_contents(Paths::payload(self::URI, TRUE), 'legacy');
    $uri = 'private://public_documents/leaflet.pdf';
    file_put_contents(Paths::payload($uri, TRUE), 'public');
    self::assertSame('public', $store->read($uri, 6));
    self::assertSame(6, $store->plaintextSize($uri));
    $this->legacy = TRUE;
    self::assertSame('legacy', $store->read(self::URI, 6));
    $this->legacy = FALSE;
    $this->expectException(PrivateFileException::class);
    $store->read(self::URI, 6);
  }

  /**
   * Rejects traversal, aliases and unclassified roots before writing.
   */
  #[DataProvider('invalidPaths')]
  public function testInvalidScope(string $uri): void {
    $this->expectException(PrivateFileException::class);
    $this->store()->writeUnmanaged('marker', $uri);
  }

  /**
   * Provides paths that must never classify as protected native payloads.
   */
  public static function invalidPaths(): array {
    return array_map(static fn ($uri) => [$uri], [
      'private://application_attachments_extra/case/file',
      'private://application_attachments/case/../file',
      'private://application_attachments//file',
      'private://application_attachments/./file',
      'private://application_attachments/dir\\file',
      'private://application_attachments/.btf-stage-test',
      'private://docgen/templates/file',
      'temporary://application_attachments/file',
    ]);
  }

  /**
   * Rejects symlink parents and leaves.
   */
  public function testSymlink(): void {
    $path = Paths::payload(self::URI, TRUE);
    symlink($this->privateRoot, $path);
    $this->expectException(PrivateFileException::class);
    $this->store()->read(self::URI, 16);
  }

  /**
   * Preserves all existing bytes on failures before publication.
   */
  #[DataProvider('ioFaults')]
  public function testBeforePublication(string $fault, bool $migration): void {
    $path = Paths::payload(self::URI, TRUE);
    file_put_contents($path, 'old');
    try {
      if ($migration) {
        $this->store($fault)->migrate(self::URI);
      }
      else {
        $this->store($fault)->writeUnmanaged('new', str_replace('attachment.pdf', 'new.pdf', self::URI));
      }
      self::fail('The injected IO failure must abort publication.');
    }
    catch (PrivateFileException) {
      self::assertSame('old', file_get_contents($path));
      self::assertFileDoesNotExist(dirname($path) . '/new.pdf');
      self::assertSame([], glob(dirname($path) . '/.btf-stage-*'));
    }
  }

  /**
   * Provides stage and publication failure injections.
   */
  public static function ioFaults(): array {
    return [
      ['zero', TRUE], ['flush', TRUE], ['sync', TRUE], ['close', TRUE],
      ['readback', FALSE], ['no-progress', FALSE], ['rename', TRUE], ['link', FALSE],
    ];
  }

  /**
   * Retries an owned stage cleanup while preserving the published payload.
   */
  public function testStageCleanupRetry(): void {
    $store = $this->store('retry-cleanup');
    $store->writeUnmanaged('marker', self::URI)->commit();
    self::assertSame('marker', $store->read(self::URI, 6));
    self::assertSame([], glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*'));
  }

  /**
   * Checks that failed rollback cannot unlink a competing generation.
   */
  public function testGenerationOwnership(): void {
    $store = $this->store();
    $receipt = $store->writeUnmanaged('first', self::URI);
    $path = Paths::payload(self::URI);
    $other = str_replace('attachment.pdf', 'other.pdf', self::URI);
    $store->writeUnmanaged('second', $other)->commit();
    // Simulates a noncooperating writer bypassing the store lease.
    rename(Paths::payload($other), $path);
    try {
      $receipt->rollback();
      self::fail('Rollback cannot delete someone else’s bytes.');
    }
    catch (PrivateFileException) {
      self::assertSame('second', $store->read(self::URI, 6));
    }
  }

  /**
   * Blocks unknown retries and safely adopts a proven interrupted copy.
   */
  public function testInterruptedDeterministicPublication(): void {
    $store = $this->store();
    $receipt = $store->copyVerified('marker', self::URI, static fn (): bool => FALSE, 'fixture-item-1');
    unset($receipt);
    self::assertSame('marker', $store->read(self::URI, 6));
    try {
      $store->copyVerified('marker', self::URI, static fn (): bool => TRUE, 'fixture-item-2');
      self::fail('A different item must not acquire an unresolved target.');
    }
    catch (PrivateFileException $e) {
      self::assertStringContainsString('reconciliation', $e->getMessage());
    }
    $stages = glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*');
    self::assertCount(1, $stages);
    try {
      $store->copyVerified('changed marker', self::URI, static fn (): bool => FALSE, 'fixture-item-1');
      self::fail('A differing retry must not replace an unresolved generation.');
    }
    catch (PrivateFileException $e) {
      self::assertStringContainsString('Reconcile', $e->getMessage());
      self::assertSame('marker', $store->read(self::URI, 6));
      self::assertSame($stages, glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*'));
    }
    $retry = $store->copyVerified('marker', self::URI, static fn (): bool => FALSE, 'fixture-item-1');
    $retry->commit();
    self::assertSame('marker', $store->read(self::URI, 6));
    self::assertSame([], glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*'));
  }

  /**
   * Races two independently scheduled publishers on the same initial URI.
   */
  #[DataProvider('publicationModes')]
  public function testTwoPublishers(FileExists $mode, int $successes): void {
    if (!function_exists('pcntl_fork')) {
      self::markTestSkipped('The runtime lacks pcntl_fork.');
    }
    // Establish the directory tree before the start barrier.
    Paths::payload(self::URI, TRUE);
    $children = [];
    foreach (['writer one', 'writer two'] as $bytes) {
      [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $child_id = pcntl_fork();
      if ($child_id < 0) {
        self::fail('Could not start concurrent writer.');
      }
      if ($child_id === 0) {
        fclose($parent);
        fread($child, 1);
        try {
          $store = $this->store();
          $publish = new \ReflectionMethod(PrivateFileStore::class, 'publish');
          $receipt = $publish->invoke($store, $bytes, self::URI, $mode);
          // Keep the candidate occupied while the other process competes.
          usleep(30000);
          $receipt->commit();
          fwrite($child, json_encode([$receipt->uri, $bytes], JSON_THROW_ON_ERROR));
        }
        catch (PrivateFileException $e) {
          fwrite($child, json_encode([$e->getMessage()], JSON_THROW_ON_ERROR));
        }
        fclose($child);
        exit(0);
      }
      fclose($child);
      $children[$child_id] = $parent;
    }
    foreach ($children as $connection) {
      fwrite($connection, 'x');
    }
    $winners = [];
    foreach ($children as $child_id => $connection) {
      $outcome = json_decode(stream_get_contents($connection), TRUE, flags: JSON_THROW_ON_ERROR);
      fclose($connection);
      pcntl_waitpid($child_id, $status);
      self::assertSame(0, pcntl_wexitstatus($status));
      if (count($outcome) === 2) {
        [$uri, $bytes] = $outcome;
        self::assertArrayNotHasKey($uri, $winners);
        $winners[$uri] = $bytes;
      }
      else {
        self::assertSame(['The private destination already exists.'], $outcome);
      }
    }
    self::assertCount($successes, $winners);
    foreach ($winners as $uri => $bytes) {
      self::assertSame($bytes, $this->store()->read($uri, strlen($bytes)));
    }
    self::assertSame([], glob(dirname(Paths::payload(self::URI)) . '/.btf-stage-*'));
  }

  /**
   * Provides no-replace modes with expected successful publishers.
   */
  public static function publicationModes(): array {
    return [[FileExists::Error, 1], [FileExists::Rename, 2]];
  }

  /**
   * Verifies full-body and HEAD semantics and an encoded filename fallback.
   */
  public function testResponse(): void {
    $store = $this->store();
    $store->writeUnmanaged('marker', self::URI)->commit();
    $response = $store->response(self::URI, 6, [
      'Content-Type' => 'application/pdf',
      'Cache-Control' => 'private, no-store',
    ]);
    PrivateFileStore::setDisposition($response, 'attachment', 'Größe %.pdf');
    $response->prepare(Request::create('/download', 'GET', server: ['HTTP_RANGE' => 'bytes=1-2']));
    self::assertSame(200, $response->getStatusCode());
    self::assertSame('marker', $response->getContent());
    self::assertSame('6', $response->headers->get('Content-Length'));
    self::assertNull($response->headers->get('Accept-Ranges'));
    self::assertStringContainsString('filename*=', $response->headers->get('Content-Disposition'));
    $response->prepare(Request::create('/download', 'HEAD'));
    self::assertSame('', $response->getContent());
    self::assertSame('6', $response->headers->get('Content-Length'));
  }

  /**
   * Materializes the authenticated marker and deletes scratch idempotently.
   */
  public function testMaterialization(): void {
    $store = $this->store();
    $store->writeUnmanaged('marker', self::URI)->commit();
    $scratch = $store->materialize(self::URI, 6, hash('sha256', 'marker'));
    self::assertStringStartsWith('/dev/shm/', $scratch->getPath());
    self::assertSame('marker', file_get_contents($scratch->getPath()));
    self::assertSame(0600, fileperms($scratch->getPath()) & 0777);
    $scratch->delete();
    $scratch->delete();
    self::assertFileDoesNotExist($scratch->getPath());
  }

  /**
   * Reclaims abandoned internal packages and libzip siblings, sparing leases.
   */
  public function testScratchRecoverReclaimsInternalPackageAndLibzipSiblings(): void {
    $scratchBase = '/dev/shm/pfe-recover-' . bin2hex(random_bytes(8));
    mkdir($scratchBase, 0700);
    $previousSettings = Settings::getAll();
    $activeHandle = NULL;
    try {
      new Settings(['file_private_path' => $this->privateRoot, 'file_temp_path' => $scratchBase]);
      $dir = Scratch::directory(TRUE);
      $now = time();
      $staleMtime = $now - 7200;

      $staleMaterialized = $dir . '/btf-' . bin2hex(random_bytes(16));
      $stalePackage = $dir . '/btf-case-' . bin2hex(random_bytes(16)) . '.zip';
      $staleLibzipSibling = $stalePackage . '.a1B2c3';
      $flockedPackage = $dir . '/btf-case-' . bin2hex(random_bytes(16)) . '.zip';
      $flockedLibzipSibling = $flockedPackage . '.x9Y8z7';
      $freshPackage = $dir . '/btf-case-' . bin2hex(random_bytes(16)) . '.zip';
      $unrelated = $dir . '/unrelated-note.txt';

      $allPaths = [
        $staleMaterialized,
        $stalePackage,
        $staleLibzipSibling,
        $flockedPackage,
        $flockedLibzipSibling,
        $freshPackage,
        $unrelated,
      ];
      foreach ($allPaths as $path) {
        file_put_contents($path, 'fictional-scratch-bytes');
        chmod($path, 0600);
      }
      $stalePaths = [
        $staleMaterialized,
        $stalePackage,
        $staleLibzipSibling,
        $flockedPackage,
        $flockedLibzipSibling,
        $unrelated,
      ];
      foreach ($stalePaths as $path) {
        touch($path, $staleMtime);
      }
      touch($freshPackage, $now - 60);

      // Hold an exclusive flock lease on one stale package file.
      $activeHandle = fopen($flockedPackage, 'r+b');
      self::assertIsResource($activeHandle);
      self::assertTrue(flock($activeHandle, LOCK_EX | LOCK_NB));

      // Dry run counts only abandoned unlocked candidates (3 files).
      self::assertSame(3, Scratch::recover($now, FALSE));
      self::assertFileExists($staleMaterialized);
      self::assertFileExists($stalePackage);
      self::assertFileExists($staleLibzipSibling);
      self::assertFileExists($flockedPackage);
      self::assertFileExists($flockedLibzipSibling);
      self::assertFileExists($freshPackage);
      self::assertFileExists($unrelated);

      // Removal deletes abandoned materialized, internal package and libzip
      // sibling files while preserving the actively flocked file, its sibling,
      // fresh files and unrelated entries.
      self::assertSame(3, Scratch::recover($now, TRUE));
      self::assertFileDoesNotExist($staleMaterialized);
      self::assertFileDoesNotExist($stalePackage);
      self::assertFileDoesNotExist($staleLibzipSibling);
      self::assertFileExists($flockedPackage);
      self::assertFileExists($flockedLibzipSibling);
      self::assertFileExists($freshPackage);
      self::assertFileExists($unrelated);
    }
    finally {
      if (is_resource($activeHandle)) {
        flock($activeHandle, LOCK_UN);
        fclose($activeHandle);
      }
      new Settings($previousSettings);
      if (is_dir($scratchBase)) {
        $iter = new \RecursiveIteratorIterator(
          new \RecursiveDirectoryIterator($scratchBase, \FilesystemIterator::SKIP_DOTS),
          \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $entry) {
          $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($scratchBase);
      }
    }
  }

}
