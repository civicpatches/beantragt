<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Defuse\Crypto\Core;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Encoding;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\File;
use Defuse\Crypto\Key;
use Defuse\Crypto\KeyOrPassword;
use Drupal\beantragt_schema\Security\MasterKey;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishes and authenticates case payloads in the stock private filesystem.
 */
class PrivateFileStore {

  public const HEADER = "BTF\x01\x01";
  public const OVERHEAD = 89;
  public const LEGACY_STATE = 'beantragt_private_files.plaintext_read_allowed';
  public const KEY_CHECK_STATE = 'beantragt_private_files.key_verifier';

  /**
   * Whether this request already logged a transitional read.
   */
  private bool $legacyLogged = FALSE;

  /**
   * Local handles protect against reentrant locking of the same candidate.
   *
   * @var array<string, true>
   */
  private array $owned = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountInterface $currentUser,
    private readonly Connection $database,
    private readonly StateInterface $state,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Writes a managed file and retains ownership through the root transaction.
   */
  public function write(string $plaintext, string $uri, FileExists $mode): FileInterface {
    [$file, $receipt] = $this->writeWithReceipt($plaintext, $uri, $mode);
    $this->finish($receipt);
    return $file;
  }

  /**
   * Writes a file and returns ownership for the caller's reference transaction.
   *
   * @return array{\Drupal\file\FileInterface, \Drupal\beantragt_private_files\Publication}
   *   The managed file and its publication receipt.
   */
  public function writeWithReceipt(string $plaintext, string $uri, FileExists $mode): array {
    $receipt = $this->publish($plaintext, $uri, $mode, managed: TRUE);
    $transaction = $this->database->startTransaction();
    try {
      $storage = $this->entities->getStorage('file');
      $matches = $storage->loadByProperties(['uri' => $receipt->uri]);
      /** @var \Drupal\file\FileInterface $file */
      $file = reset($matches) ?: $storage->create([
        'uri' => $receipt->uri,
        'filename' => basename($uri),
        'uid' => $this->currentUser->id(),
      ]);
      if (count($matches) > 1 || ($matches !== [] && $mode !== FileExists::Replace)) {
        throw new PrivateFileException('Conflicting managed private file metadata.');
      }
      clearstatcache(TRUE, $receipt->uri);
      $file->setSize(strlen($plaintext) + self::OVERHEAD);
      if ($file->isNew()) {
        $file->setPermanent();
      }
      $file->save();
    }
    catch (\Throwable $e) {
      // If rollback itself fails, the receipt preserves the generation.
      $transaction->rollBack();
      $receipt->rollback();
      throw new PrivateFileException('Private file metadata could not be saved.', 0, $e);
    }
    $transaction->commitOrRelease();
    return [$file, $receipt];
  }

  /**
   * Publishes a new unmanaged file without replacing an existing target.
   */
  public function writeUnmanaged(string $plaintext, string $uri): Publication {
    return $this->publish($plaintext, $uri, FileExists::Error);
  }

  /**
   * Publishes a new unmanaged file by streaming from a local path.
   *
   * Avoids loading large plaintext files (e.g. 60 MiB case archives) into PHP
   * memory by encrypting and authenticating in bounded 1 MiB chunks.
   */
  public function writeUnmanagedFromPath(string $sourcePath, string $uri, ?string $expectedSha256 = NULL): Publication {
    if (!Paths::protected($uri)) {
      throw new PrivateFileException('The target is outside encrypted private storage.');
    }
    $key = $this->key();
    $limit = Paths::limit($uri);
    $source = $this->openRead($sourcePath);
    try {
      $stat = fstat($source);
      if ($stat === FALSE) {
        throw new PrivateFileException('Private source stat failed.');
      }
      $plaintextSize = (int) $stat['size'];
      if ($plaintextSize > $limit) {
        throw new PrivateFileTooLargeException('Private payload exceeds its storage class limit.');
      }
      $hash = hash_init('sha256');
      $counted = 0;
      while (!feof($source)) {
        $chunk = $this->readChunk($source, 65536);
        if ($chunk === FALSE || ($chunk === '' && !feof($source))) {
          throw new PrivateFileException('Private source read made no progress.');
        }
        $counted += strlen($chunk);
        if ($counted > $limit || $counted > $plaintextSize) {
          throw new PrivateFileTooLargeException('Private payload exceeds its storage class limit.');
        }
        if ($chunk !== '') {
          hash_update($hash, $chunk);
        }
      }
      if ($counted !== $plaintextSize) {
        throw new PrivateFileException('Private source size changed during read.');
      }
      $sourceSha256 = hash_final($hash);
      if ($expectedSha256 !== NULL && !hash_equals($expectedSha256, $sourceSha256)) {
        throw new PrivateFileDigestMismatchException('Private source failed its recorded digest check.');
      }
      if (!rewind($source)) {
        throw new PrivateFileException('Could not rewind private source stream.');
      }
      $base = Paths::payload($uri, TRUE);
      $stage = $this->stageFromStream($source, $plaintextSize, $sourceSha256, $base, $uri, $key);
    }
    finally {
      fclose($source);
    }

    $release = NULL;
    try {
      $path = Paths::payload($uri);
      $release = $this->claim($path);
      $existing = Paths::statFile($path, TRUE);
      $journal = new PublicationJournal($this->lockPath($path) . '.pending');
      $pending = $journal->load();
      if ($pending !== NULL || $this->state->get($this->reconciliationKey($uri))) {
        throw new PrivateFileException('The private destination requires reconciliation before retry.');
      }
      if ($existing !== NULL) {
        throw new PrivateFileException('The private destination already exists.');
      }
      $generation = Paths::statFile($stage);
      $journal->save([
        'owner' => NULL,
        'dev' => $generation['dev'],
        'ino' => $generation['ino'],
        'stage' => basename($stage),
      ]);
      if (!$this->link($stage, $path)) {
        $journal->clear();
        if (Paths::statFile($path, TRUE) === NULL) {
          throw new PrivateFileException('Atomic no-replace private publication failed.');
        }
        throw new PrivateFileException('The private destination already exists.');
      }
      $receipt = $this->receipt($uri, $path, $stage, $generation, FileExists::Error, $release, $journal);
      $stage = NULL;
      $release = NULL;
      return $receipt;
    }
    finally {
      try {
        if ($stage !== NULL) {
          $this->removeStage($stage, $uri);
        }
      }
      finally {
        if ($release !== NULL) {
          $release();
        }
      }
    }
  }

  /**
   * Adopts or repairs a destination only when its item ownership is proven.
   */
  public function copyVerified(string $bytes, string $destination, callable $belongsToItem, ?string $logicalOwner = NULL): Publication {
    return $this->publish($bytes, $destination, FileExists::Error, $belongsToItem, $logicalOwner);
  }

  /**
   * Removes a verified source under the same lock used by publishers.
   */
  public function deleteVerified(FileInterface|string $file, int $maxPlaintextBytes, string $sha256): void {
    $uri = $this->uri($file);
    if (!Paths::protected($uri)) {
      throw new PrivateFileException('Unclassified private deletion target.');
    }
    try {
      $path = Paths::payload($uri);
    }
    catch (MissingPrivatePathException) {
      return;
    }
    $release = $this->claim($path);
    try {
      if (Paths::statFile($path, TRUE) === NULL) {
        return;
      }
      if ((new PublicationJournal($this->lockPath($path) . '.pending'))->load() !== NULL) {
        throw new PrivateFileException('The private deletion target requires reconciliation.');
      }
      if (!hash_equals($sha256, $this->sha256($uri, $maxPlaintextBytes)) || !$this->unlink($path)) {
        throw new PrivateFileException('Could not remove the verified private source.');
      }
    }
    finally {
      $release();
    }
  }

  /**
   * Stages an expired payload until its reference deletion commits.
   */
  public function stageExpiredPayloadDeletion(FileInterface $file): void {
    $uri = $file->getFileUri();
    if (!$this->database->inTransaction() || !Paths::protected($uri)) {
      throw new PrivateFileException('Expired private deletion requires a protected file and a transaction.');
    }
    try {
      $path = Paths::payload($uri);
    }
    catch (MissingPrivatePathException) {
      return;
    }
    $release = $this->claim($path);
    try {
      $journal = new PublicationJournal($this->lockPath($path) . '.pending');
      if ($journal->load() !== NULL || $this->state->get($this->reconciliationKey($uri))) {
        throw new PrivateFileException('The private deletion target requires reconciliation.');
      }
      $generation = Paths::statFile($path, TRUE);
      if ($generation === NULL) {
        return;
      }

      $stage = dirname($path) . '/.btf-stage-' . bin2hex(random_bytes(16));
      $journal->save([
        'owner' => NULL,
        'dev' => $generation['dev'],
        'ino' => $generation['ino'],
        'stage' => basename($stage),
      ]);
      if (!$this->rename($path, $stage)) {
        $journal->clear();
        throw new PrivateFileException('Could not stage the expired private payload.');
      }

      $receipt = new Publication($uri, function (?bool $committed) use ($uri, $path, $stage, $generation, $release, $journal): void {
        try {
          if ($committed === NULL) {
            $this->recordReconciliation($uri);
            return;
          }
          if ($committed === FALSE
            && (!$this->sameGeneration($generation, Paths::statFile($stage)) || !$this->link($stage, $path))) {
            throw new PrivateFileException('Could not restore the staged private payload.');
          }
          $this->cleanJournalStage($stage, $generation, $uri);
          $journal->clear();
        }
        catch (PrivateFileException $exception) {
          $this->recordReconciliation($uri);
          throw $exception;
        }
        finally {
          $release();
        }
      });
      $release = NULL;
      try {
        $this->finish($receipt);
      }
      catch (\Throwable $exception) {
        $receipt->rollback();
        throw $exception;
      }
    }
    finally {
      if ($release !== NULL) {
        $release();
      }
    }
  }

  /**
   * Releases or rolls back ownership when the outer database transaction ends.
   */
  public function finish(Publication $receipt): void {
    if (!$this->database->inTransaction()) {
      $receipt->commit();
      return;
    }
    // A witness written inside the current savepoint tells a real rollback
    // apart from an uncertain commit or a rollback of only this savepoint.
    $id = bin2hex(random_bytes(16));
    $collection = 'beantragt_private_files.transaction';
    $this->database->insert('key_value')->fields([
      'collection' => $collection,
      'name' => $id,
      'value' => '1',
    ])->execute();
    $this->database->transactionManager()->addPostTransactionCallback(
      function (bool $committed) use ($receipt, $collection, $id): void {
        try {
          $witness = $this->database->select('key_value', 'k')
            ->fields('k', ['name'])->condition('collection', $collection)
            ->condition('name', $id)->execute()->fetchField();
          if ($witness === FALSE) {
            $receipt->rollback();
          }
          elseif ($committed) {
            $receipt->commit();
            $this->database->delete('key_value')->condition('collection', $collection)->condition('name', $id)->execute();
          }
          // If the witness exists after a reported failure, let the receipt
          // preserve the file and record its unresolved outcome.
        }
        catch (\Throwable) {
          // A failed callback must not prevent other receipts from completing.
        }
      },
    );
  }

  /**
   * Checks whether a classified private payload exists.
   */
  public function exists(FileInterface|string $file): bool {
    return Paths::exists($this->uri($file));
  }

  /**
   * Authenticates a complete payload within an operation-specific limit.
   */
  public function read(FileInterface|string $file, int $maxPlaintextBytes): string {
    $uri = $this->uri($file);
    $path = Paths::payload($uri);
    return $this->readPath($path, $uri, $maxPlaintextBytes);
  }

  /**
   * Reads plaintext size metadata without authenticating the payload.
   */
  public function plaintextSize(FileInterface|string $file): int {
    $uri = $this->uri($file);
    $path = Paths::payload($uri);
    $stat = Paths::statFile($path);
    if (!Paths::protected($uri)) {
      return (int) $stat['size'];
    }
    $this->key();
    $stream = $this->openRead($path);
    try {
      $header = $this->readUpTo($stream, strlen(self::HEADER));
      $stat = fstat($stream);
      if ($stat === FALSE) {
        throw new PrivateFileException('Private payload stat failed.');
      }
      $version = $this->readUpTo($stream, strlen(Core::CURRENT_VERSION));
      if ($this->encrypted($header)) {
        if ($stat['size'] < self::OVERHEAD || $version !== Core::CURRENT_VERSION) {
          throw new PrivateFileException('Truncated private file frame.');
        }
        return $stat['size'] - self::OVERHEAD;
      }
      if ($version === Core::CURRENT_VERSION) {
        throw new PrivateFileException('Invalid private file envelope prefix.');
      }
      $this->allowLegacy($uri);
      return $stat['size'];
    }
    finally {
      fclose($stream);
    }
  }

  /**
   * Computes SHA-256 over authenticated plaintext.
   */
  public function sha256(FileInterface|string $file, int $maxPlaintextBytes): string {
    return hash('sha256', $this->read($file, $maxPlaintextBytes));
  }

  /**
   * Returns a full response from one authenticated read, without byte ranges.
   */
  public function response(FileInterface|string $file, int $maxPlaintextBytes, array $headers = []): Response {
    return self::responseBytes($this->read($file, $maxPlaintextBytes), $headers);
  }

  /**
   * Uses the same bytes that a caller has already checked or scanned.
   */
  public static function responseBytes(string $bytes, array $headers = []): Response {
    $response = new Response($bytes, 200, $headers);
    $response->headers->set('Content-Length', (string) strlen($bytes));
    $response->headers->remove('Accept-Ranges');
    return $response;
  }

  /**
   * Sets a download disposition with the same fallback as BinaryFileResponse.
   */
  public static function setDisposition(Response $response, string $disposition, string $filename): void {
    $fallback = preg_replace('/[^\x20-\x7e]|%/u', '_', $filename) ?? 'download';
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition($disposition, $filename, $fallback));
  }

  /**
   * Materializes an authenticated payload for a native ZIP reader.
   */
  public function materialize(FileInterface|string $file, int $maxPlaintextBytes, ?string $expectedSha256 = NULL): MaterializedFile {
    $bytes = $this->read($file, $maxPlaintextBytes);
    if ($expectedSha256 !== NULL && !hash_equals($expectedSha256, hash('sha256', $bytes))) {
      throw new PrivateFileDigestMismatchException('Private archive failed its recorded digest check.');
    }
    $path = Scratch::directory() . '/btf-' . bin2hex(random_bytes(16));
    $lease = $this->openExclusive($path);
    try {
      if (!flock($lease, LOCK_EX)) {
        throw new PrivateFileException('Could not lock private scratch file.');
      }
      $writer = @fopen($path, 'wb');
      if ($writer === FALSE) {
        throw new PrivateFileException('Could not open private scratch writer.');
      }
      try {
        $this->writeAll($writer, $bytes);
        if (!$this->flush($writer)) {
          throw new PrivateFileException('Could not flush private scratch file.');
        }
      }
      finally {
        if (!$this->close($writer)) {
          throw new PrivateFileException('Could not close private scratch file.');
        }
      }
      return new MaterializedFile($path, $lease);
    }
    catch (\Throwable $e) {
      @unlink($path);
      fclose($lease);
      throw $e;
    }
  }

  /**
   * Returns the key for the current site and verifies its recorded identity.
   */
  public function key(): Key {
    try {
      $derived = hash_hkdf('sha256', MasterKey::material(), 32, 'beantragt_private_files_v1');
    }
    catch (\RuntimeException $e) {
      throw new PrivateFileException('Invalid private file master key configuration.', 0, $e);
    }
    $expected = $this->state->get(self::KEY_CHECK_STATE);
    if ($expected !== NULL && (!is_string($expected) || !hash_equals($expected, self::keyVerifier()))) {
      throw new PrivateFileException('The private file key does not match the installed site.');
    }
    return Key::loadFromAsciiSafeString(Encoding::saveBytesToChecksummedAsciiSafeString(Key::KEY_CURRENT_VERSION, $derived));
  }

  /**
   * Returns a site key verifier under an independent purpose.
   */
  public static function keyVerifier(): string {
    return bin2hex(hash_hkdf('sha256', MasterKey::material(), 32, 'beantragt_private_files_key_verification_v1'));
  }

  /**
   * Reads a classified native payload, allowing legacy inspection in migration.
   *
   * @return array{string, bool}
   *   The plaintext and whether it was encrypted.
   */
  public function inspect(string $uri): array {
    $path = Paths::payload($uri);
    $encrypted = FALSE;
    $bytes = $this->readPath($path, $uri, Paths::limit($uri), TRUE, $encrypted);
    if (!$encrypted && Paths::statFile($path)['nlink'] > 1) {
      throw new PrivateFileException('Legacy private payload has multiple hard links. Reconcile all names before migrating.');
    }
    return [$bytes, $encrypted];
  }

  /**
   * Replaces a legacy file under the migration's exclusive maintenance window.
   */
  public function migrate(string $uri): bool {
    $path = Paths::payload($uri);
    $release = $this->claim($path);
    $stage = NULL;
    try {
      $before = Paths::statFile($path);
      [$bytes, $encrypted] = $this->inspect($uri);
      if ($encrypted) {
        return FALSE;
      }
      $stage = $this->stage($bytes, $path, $uri, $before);
      $now = Paths::statFile($path);
      [$current, $isEncrypted] = $this->inspect($uri);
      if ($isEncrypted || $before['nlink'] !== 1 || $now['nlink'] !== 1 || !$this->sameGeneration($before, $now) || $before['size'] !== $now['size'] || $before['mtime'] !== $now['mtime'] || !hash_equals(hash('sha256', $bytes), hash('sha256', $current))) {
        throw new PrivateFileException('Legacy source changed during migration.');
      }
      if (!$this->rename($stage, $path)) {
        throw new PrivateFileException('Could not replace the legacy private payload.');
      }
      $stage = NULL;
      return TRUE;
    }
    finally {
      try {
        if ($stage !== NULL) {
          $this->removeStage($stage, $uri);
        }
      }
      finally {
        $release();
      }
    }
  }

  /**
   * Publishes a verified stage while holding the selected candidate.
   */
  private function publish(string $bytes, string $uri, FileExists $mode, ?callable $belongs = NULL, ?string $logicalOwner = NULL, bool $managed = FALSE): Publication {
    if (!Paths::protected($uri)) {
      throw new PrivateFileException('The target is outside encrypted private storage.');
    }
    if (strlen($bytes) > Paths::limit($uri)) {
      throw new PrivateFileTooLargeException('Private payload exceeds its storage class limit.');
    }
    $this->key();
    $base = Paths::payload($uri, TRUE);
    $stage = $this->stage($bytes, $base, $uri);
    $replaceWitness = NULL;
    $release = NULL;
    $candidate = $uri;
    try {
      for ($suffix = 0; $suffix < 10000; $suffix++) {
        $path = Paths::payload($candidate);
        $release = $this->claim($path);
        $existing = Paths::statFile($path, TRUE);
        $journal = new PublicationJournal($this->lockPath($path) . '.pending');
        $pending = $journal->load();
        $owner = $logicalOwner === NULL ? NULL : hash('sha256', $logicalOwner);
        $pendingOwned = $pending !== NULL && $owner !== NULL && $pending['owner'] === $owner
          && $existing !== NULL && $this->sameGeneration($pending, $existing);
        if (($pending !== NULL && !$pendingOwned) || ($pending === NULL && $this->state->get($this->reconciliationKey($candidate)))) {
          throw new PrivateFileException('The private destination requires reconciliation before retry.');
        }
        if ($existing !== NULL && $belongs !== NULL) {
          if (!$pendingOwned && !$belongs()) {
            throw new PrivateFileException('Private destination belongs to another operation.');
          }
          try {
            $matching = hash_equals(hash('sha256', $bytes), $this->sha256($candidate, strlen($bytes)));
            // Legacy bytes may match but still need encrypted publication.
            $matching = $matching && $this->inspect($candidate)[1];
          }
          catch (PrivateFileException) {
            $matching = FALSE;
          }
          if ($matching) {
            $this->removeStage($stage, $candidate);
            $stage = NULL;
            $receipt = $pendingOwned
              ? $this->receipt($candidate, $path, dirname($path) . '/' . $pending['stage'], $existing, FileExists::Replace, $release, $journal)
              : new Publication($candidate, static function (?bool $committed) use ($release): void {
                $release();
              });
            $release = NULL;
            return $receipt;
          }
          if ($pendingOwned) {
            throw new PrivateFileException('The interrupted private publication differs from the retry. Reconcile it before replacing it.');
          }
          $mode = FileExists::Replace;
        }
        if ($mode !== FileExists::Replace && ($existing !== NULL
          || ($managed && $this->entities->getStorage('file')->loadByProperties(['uri' => $candidate]) !== []))) {
          if ($mode !== FileExists::Rename) {
            throw new PrivateFileException('The private destination already exists.');
          }
          $release();
          $release = NULL;
          $candidate = $this->renamedUri($uri, $suffix);
          continue;
        }
        $generation = Paths::statFile($stage);
        if ($mode === FileExists::Replace) {
          // A separate link survives rename. Its presence after a crash makes
          // an interrupted Replace visible even if no DB callback could run.
          $witness = dirname($stage) . '/.btf-stage-' . bin2hex(random_bytes(16));
          if (!$this->link($stage, $witness)) {
            throw new PrivateFileException('Could not retain the replacement generation witness.');
          }
          $replaceWitness = $witness;
        }
        $journal->save([
          'owner' => $owner,
          'dev' => $generation['dev'],
          'ino' => $generation['ino'],
          'stage' => basename($replaceWitness ?? $stage),
        ]);
        if ($mode === FileExists::Replace) {
          if (!$this->rename($stage, $path)) {
            $journal->clear();
            throw new PrivateFileException('Atomic private replacement failed.');
          }
          $stage = $replaceWitness;
          $replaceWitness = NULL;
        }
        elseif (!$this->link($stage, $path)) {
          $journal->clear();
          // A failed link alone does not distinguish an unsupported operation
          // from a real collision. The validated destination must exist.
          if (Paths::statFile($path, TRUE) === NULL) {
            throw new PrivateFileException('Atomic no-replace private publication failed.');
          }
          if ($mode !== FileExists::Rename) {
            throw new PrivateFileException('The private destination already exists.');
          }
          $release();
          $release = NULL;
          $candidate = $this->renamedUri($uri, $suffix);
          continue;
        }
        $receipt = $this->receipt($candidate, $path, $stage, $generation, $mode, $release, $journal);
        $stage = NULL;
        $release = NULL;
        return $receipt;
      }
      throw new PrivateFileException('Private destination collision limit reached.');
    }
    finally {
      try {
        try {
          if ($stage !== NULL) {
            $this->removeStage($stage, $uri);
          }
        }
        finally {
          if ($replaceWitness !== NULL) {
            $this->removeStage($replaceWitness, $uri);
          }
        }
      }
      finally {
        if ($release !== NULL) {
          $release();
        }
      }
    }
  }

  /**
   * Returns a receipt that can act only on the generation it published.
   */
  private function receipt(string $uri, string $path, ?string $stage, array $generation, FileExists $mode, \Closure $release, PublicationJournal $journal): Publication {
    return new Publication($uri, function (?bool $committed) use ($uri, $path, $stage, $generation, $mode, $release, $journal): void {
      try {
        if ($committed === FALSE && $mode !== FileExists::Replace) {
          $current = Paths::statFile($path, TRUE);
          if ($current === NULL || !$this->sameGeneration($generation, $current) || !$this->unlink($path)) {
            throw new PrivateFileException('Could not roll back the owned private payload.');
          }
        }
        elseif ($committed !== TRUE) {
          // Keep the stage as evidence of an unresolved no-replace publication.
          $this->recordReconciliation($uri);
          return;
        }
        if ($stage !== NULL) {
          $this->cleanJournalStage($stage, $generation, $uri);
        }
        $journal->clear();
        if ($committed === TRUE && $this->state->get($this->reconciliationKey($uri))) {
          $this->state->delete($this->reconciliationKey($uri));
        }
      }
      catch (PrivateFileException $e) {
        $this->recordReconciliation($uri);
        throw $e;
      }
      finally {
        $release();
      }
    });
  }

  /**
   * Holds an OS lock between publication and durable metadata completion.
   *
   * Lock files remain in a dedicated directory so a waiter cannot acquire a
   * different inode for a lock name. Every writer must share this filesystem.
   */
  private function claim(string $path): \Closure {
    $lock = $this->lockPath($path);
    if (isset($this->owned[$lock])) {
      throw new PrivateFileException('This private target already has an active publication.');
    }
    Paths::statFile($lock, TRUE);
    $handle = @fopen($lock, 'cb');
    if ($handle === FALSE) {
      throw new PrivateFileException('Could not open private publication lock.');
    }
    $deadline = hrtime(TRUE) + 10_000_000_000;
    while (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
      if (!$wouldBlock || hrtime(TRUE) >= $deadline) {
        fclose($handle);
        throw new PrivateFileException('Could not acquire private publication ownership.');
      }
      usleep(10000);
    }
    $this->owned[$lock] = TRUE;
    return function () use ($lock, $handle): void {
      unset($this->owned[$lock]);
      fclose($handle);
    };
  }

  /**
   * Resolves the shared lock and journal directory.
   */
  private function lockPath(string $path): string {
    $directory = Paths::root() . '/.beantragt-private-files';
    Paths::directory($directory, TRUE, TRUE);
    return $directory . '/' . hash('sha256', $path);
  }

  /**
   * Cleans a recorded staging link only if its generation still matches.
   */
  private function cleanJournalStage(string $stage, array $generation, string $uri): void {
    $actual = Paths::statFile($stage, TRUE);
    if ($actual === NULL) {
      return;
    }
    if (!$this->sameGeneration($generation, $actual)) {
      throw new PrivateFileException('Private staging ownership no longer matches.');
    }
    $this->removeStage($stage, $uri);
  }

  /**
   * Stages ciphertext by streaming a local source resource in bounded chunks.
   *
   * @param resource $source
   *   Seekable, rewound plaintext source handle.
   * @param int $plaintextSize
   *   Verified exact byte length of the source stream.
   * @param string $sourceSha256
   *   Lowercase SHA-256 digest of the plaintext source stream.
   * @param string $target
   *   Resolved native destination path whose directory hosts the stage file.
   * @param string $uri
   *   Target private:// URI used for logging and stage cleanup.
   * @param \Defuse\Crypto\Key $key
   *   Derived encryption key for the current site.
   */
  private function stageFromStream($source, int $plaintextSize, string $sourceSha256, string $target, string $uri, Key $key): string {
    $path = dirname($target) . '/.btf-stage-' . bin2hex(random_bytes(16));
    $stream = $this->openExclusive($path);
    try {
      $this->writeAll($stream, self::HEADER);
      try {
        File::encryptResource($source, $stream, $key);
      }
      catch (CryptoException $e) {
        throw new PrivateFileException('Private file encryption failed.', 0, $e);
      }
      if (!$this->flush($stream) || !$this->sync($stream)) {
        throw new PrivateFileException('Could not synchronize staged private file.');
      }
      $closed = $this->close($stream);
      $stream = NULL;
      if (!$closed) {
        throw new PrivateFileException('Could not close staged private file.');
      }
      $this->verifyStagedStream($path, $plaintextSize, $sourceSha256, $key);
      return $path;
    }
    catch (\Throwable $e) {
      if (is_resource($stream)) {
        fclose($stream);
      }
      $this->removeStage($path, $uri);
      throw $e;
    }
  }

  /**
   * Authenticates and verifies a staged ciphertext file in 1 MiB chunks.
   */
  private function verifyStagedStream(string $path, int $expectedPlaintextSize, string $expectedSha256, Key $key): void {
    $stream = $this->openRead($path);
    try {
      $stat = fstat($stream);
      if ($stat === FALSE || (int) $stat['size'] !== $expectedPlaintextSize + self::OVERHEAD) {
        throw new PrivateFileException('Staged private file size mismatch.');
      }
      $header = $this->readUpTo($stream, strlen(self::HEADER));
      if ($header !== self::HEADER) {
        throw new PrivateFileException('Staged private file header mismatch.');
      }
      $version = $this->readUpTo($stream, Core::HEADER_VERSION_SIZE);
      if ($version !== Core::CURRENT_VERSION) {
        throw new PrivateFileException('Staged private file version mismatch.');
      }
      $salt = $this->readUpTo($stream, Core::SALT_BYTE_SIZE);
      $iv = $this->readUpTo($stream, Core::BLOCK_BYTE_SIZE);
      if (strlen($salt) !== Core::SALT_BYTE_SIZE || strlen($iv) !== Core::BLOCK_BYTE_SIZE) {
        throw new PrivateFileException('Staged private file truncated header.');
      }
      try {
        $keys = KeyOrPassword::createFromKey($key)->deriveKeys($salt);
      }
      catch (CryptoException $e) {
        throw new PrivateFileException('Staged private file key derivation failed.', 0, $e);
      }
      $ekey = $keys->getEncryptionKey();
      $akey = $keys->getAuthenticationKey();

      if (fseek($stream, -Core::MAC_BYTE_SIZE, SEEK_END) !== 0) {
        throw new PrivateFileException('Could not seek staged private file MAC.');
      }
      $storedMac = $this->readUpTo($stream, Core::MAC_BYTE_SIZE);
      if (strlen($storedMac) !== Core::MAC_BYTE_SIZE) {
        throw new PrivateFileException('Staged private file truncated MAC.');
      }

      $cipherOffset = strlen(self::HEADER) + Core::HEADER_VERSION_SIZE + Core::SALT_BYTE_SIZE + Core::BLOCK_BYTE_SIZE;
      if (fseek($stream, $cipherOffset, SEEK_SET) !== 0) {
        throw new PrivateFileException('Could not seek staged private file ciphertext.');
      }

      // Pass 1: authenticate complete ciphertext before decrypting any chunk.
      $hmac = hash_init(Core::HASH_FUNCTION_NAME, HASH_HMAC, $akey);
      hash_update($hmac, $version);
      hash_update($hmac, $salt);
      hash_update($hmac, $iv);
      $remaining = $expectedPlaintextSize;
      while ($remaining > 0) {
        $want = min(Core::BUFFER_BYTE_SIZE, $remaining);
        $chunk = $this->readUpTo($stream, $want);
        if (strlen($chunk) !== $want) {
          throw new PrivateFileException('Staged private file truncated ciphertext.');
        }
        hash_update($hmac, $chunk);
        $remaining -= $want;
      }
      $computedMac = hash_final($hmac, TRUE);
      if (!hash_equals($computedMac, $storedMac)) {
        throw new PrivateFileException('Staged private file failed authentication.');
      }

      // Pass 2: decrypt authenticated ciphertext in chunks and verify SHA-256.
      if (fseek($stream, $cipherOffset, SEEK_SET) !== 0) {
        throw new PrivateFileException('Could not rewind staged private file ciphertext.');
      }
      $plainHash = hash_init('sha256');
      $counter = $iv;
      $inc = (int) (Core::BUFFER_BYTE_SIZE / Core::BLOCK_BYTE_SIZE);
      $remaining = $expectedPlaintextSize;
      while ($remaining > 0) {
        $want = min(Core::BUFFER_BYTE_SIZE, $remaining);
        $chunk = $this->readUpTo($stream, $want);
        if (strlen($chunk) !== $want) {
          throw new PrivateFileException('Staged private file truncated ciphertext.');
        }
        $plain = openssl_decrypt($chunk, Core::CIPHER_METHOD, $ekey, OPENSSL_RAW_DATA, $counter);
        if (!is_string($plain) || strlen($plain) !== $want) {
          throw new PrivateFileException('Staged private file decryption failed.');
        }
        hash_update($plainHash, $plain);
        $remaining -= $want;
        if ($remaining > 0) {
          try {
            $counter = Core::incrementCounter($counter, $inc);
          }
          catch (CryptoException $e) {
            throw new PrivateFileException('Staged private file counter increment failed.', 0, $e);
          }
        }
      }
      if (!hash_equals($expectedSha256, hash_final($plainHash))) {
        throw new PrivateFileException('Staged private file failed readback.');
      }
    }
    finally {
      fclose($stream);
    }
  }

  /**
   * Stages ciphertext, verifies it and optionally restores migration metadata.
   */
  private function stage(string $bytes, string $target, string $uri, ?array $metadata = NULL): string {
    try {
      $frame = self::HEADER . Crypto::encrypt($bytes, $this->key(), TRUE);
    }
    catch (CryptoException $e) {
      throw new PrivateFileException('Private file encryption failed.', 0, $e);
    }
    $path = dirname($target) . '/.btf-stage-' . bin2hex(random_bytes(16));
    $stream = $this->openExclusive($path);
    try {
      $this->writeAll($stream, $frame);
      unset($frame);
      if ($metadata !== NULL) {
        $mode = $metadata['mode'] & 0777;
        if (!@chmod($path, $mode) || !@touch($path, $metadata['mtime'])) {
          throw new PrivateFileException('Could not preserve private file metadata.');
        }
        $actual = Paths::statFile($path);
        if (($actual['mode'] & 0777) !== $mode || $actual['mtime'] !== $metadata['mtime']) {
          throw new PrivateFileException('Unexpected private file mode or timestamp.');
        }
      }
      if (!$this->flush($stream) || !$this->sync($stream)) {
        throw new PrivateFileException('Could not synchronize staged private file.');
      }
      $closed = $this->close($stream);
      $stream = NULL;
      if (!$closed) {
        throw new PrivateFileException('Could not close staged private file.');
      }
      $verified = $this->readPath($path, $uri, strlen($bytes), FALSE, $encrypted);
      if (!$encrypted || strlen($verified) !== strlen($bytes) || !hash_equals(hash('sha256', $bytes), hash('sha256', $verified))) {
        throw new PrivateFileException('Staged private file failed readback.');
      }
      return $path;
    }
    catch (\Throwable $e) {
      if (is_resource($stream)) {
        fclose($stream);
      }
      $this->removeStage($path, $uri);
      throw $e;
    }
  }

  /**
   * Reads to EOF with an overflow probe and decrypts complete frames only.
   */
  private function readPath(string $path, string $uri, int $max, bool $migration = FALSE, ?bool &$encrypted = NULL): string {
    if ($max < 0 || $max > PHP_INT_MAX - self::OVERHEAD - 1) {
      throw new PrivateFileException('Invalid private read bound.');
    }
    $protected = Paths::protected($uri);
    $key = $protected ? $this->key() : NULL;
    $stream = $this->openRead($path);
    try {
      $header = $this->readUpTo($stream, strlen(self::HEADER));
      $encrypted = $protected && $this->encrypted($header);
      $limit = $max + ($encrypted ? self::OVERHEAD : 0);
      if ($protected && !$encrypted && !$migration) {
        $this->allowLegacy($uri);
      }
      if (strlen($header) > $limit) {
        throw new PrivateFileTooLargeException('Private file exceeds its read bound.');
      }
      $data = $this->readUpTo($stream, $limit - strlen($header) + 1);
      if (strlen($data) + strlen($header) > $limit || !feof($stream)) {
        throw new PrivateFileTooLargeException('Private file exceeds its read bound.');
      }
      if (!$encrypted) {
        if ($protected && str_starts_with($data, Core::CURRENT_VERSION)) {
          throw new PrivateFileException('Invalid private file envelope prefix.');
        }
        return $header . $data;
      }
      if (strlen($data) < self::OVERHEAD - strlen(self::HEADER) || $key === NULL) {
        throw new PrivateFileException('Truncated private file frame.');
      }
      try {
        $plain = Crypto::decrypt($data, $key, TRUE);
      }
      catch (CryptoException $e) {
        throw new PrivateFileException('Private file authentication failed.', 0, $e);
      }
      if (strlen($plain) > $max) {
        throw new PrivateFileTooLargeException('Private file exceeds its plaintext bound.');
      }
      return $plain;
    }
    finally {
      fclose($stream);
    }
  }

  /**
   * Reserves the BTF magic and rejects unsupported format and key versions.
   */
  private function encrypted(string $header): bool {
    if (str_starts_with($header, 'BTF')) {
      if ($header !== self::HEADER) {
        throw new PrivateFileException('Unsupported or truncated private file header.');
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Applies and logs the site's legacy-read policy.
   */
  private function allowLegacy(string $uri): void {
    if ($this->state->get(self::LEGACY_STATE, FALSE) !== TRUE) {
      $this->logger->error('Blocked a legacy private file read (@id).', ['@id' => hash('sha256', $uri)]);
      throw new PrivateFileException('Plaintext private file reads are disabled.');
    }
    if (!$this->legacyLogged) {
      $this->legacyLogged = TRUE;
      $this->logger->warning('Read a legacy private file (@id).', ['@id' => hash('sha256', $uri)]);
    }
  }

  /**
   * Resolves the canonical store input URI.
   */
  private function uri(FileInterface|string $file): string {
    return $file instanceof FileInterface ? (string) $file->getFileUri() : $file;
  }

  /**
   * Returns another candidate, leaving its reservation to atomic publication.
   */
  private function renamedUri(string $uri, int $suffix): string {
    $dot = strrpos($uri, '.');
    $slash = strrpos($uri, '/');
    if ($dot !== FALSE && $dot > $slash + 1) {
      return substr($uri, 0, $dot) . '_' . $suffix . substr($uri, $dot);
    }
    return $uri . '_' . $suffix;
  }

  /**
   * Removes a verified, owned stage with one immediate cleanup retry.
   */
  private function removeStage(string $stage, string $uri): void {
    if (!$this->unlink($stage)) {
      $this->logger->warning('Retrying private staging cleanup (@id).', ['@id' => hash('sha256', $uri)]);
      if (!$this->unlink($stage)) {
        throw new PrivateFileException('Could not remove owned private stage.');
      }
    }
  }

  /**
   * Records an opaque reference for operator reconciliation.
   */
  private function recordReconciliation(string $uri): void {
    $id = hash('sha256', $uri);
    $this->logger->error('Private file publication requires reconciliation (@id).', ['@id' => $id]);
    $this->state->set($this->reconciliationKey($uri), TRUE);
  }

  /**
   * Returns the opaque reconciliation status key.
   */
  private function reconciliationKey(string $uri): string {
    return 'beantragt_private_files.reconcile.' . hash('sha256', $uri);
  }

  /**
   * Checks identity rather than comparing path strings.
   */
  private function sameGeneration(array $a, array $b): bool {
    return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
  }

  /**
   * Opens a restrictive exclusive file.
   *
   * @return resource
   *   The opened stream.
   */
  private function openExclusive(string $path) {
    $previous = umask(0077);
    try {
      $stream = @fopen($path, 'xb');
    }
    finally {
      umask($previous);
    }
    if ($stream === FALSE) {
      throw new PrivateFileException('Could not create an exclusive private stage.');
    }
    return $stream;
  }

  /**
   * Opens a regular payload and verifies its identity.
   *
   * @return resource
   *   The opened stream.
   */
  private function openRead(string $path) {
    $stat = Paths::statFile($path);
    $stream = @fopen($path, 'rb');
    if ($stream === FALSE) {
      throw new PrivateFileException('Could not open private payload.');
    }
    $opened = fstat($stream);
    if ($opened === FALSE || !$this->sameGeneration($stat, $opened)) {
      fclose($stream);
      throw new PrivateFileException('Private payload changed during open.');
    }
    return $stream;
  }

  /**
   * Collects up to the supplied bound with explicit progress checks.
   *
   * @param resource $stream
   *   Source stream.
   * @param int $limit
   *   Maximum bytes to read.
   */
  private function readUpTo($stream, int $limit): string {
    $bytes = '';
    while (strlen($bytes) < $limit && !feof($stream)) {
      $chunk = $this->readChunk($stream, min(1048576, $limit - strlen($bytes)));
      if ($chunk === FALSE || ($chunk === '' && !feof($stream))) {
        throw new PrivateFileException('Private file read made no progress.');
      }
      $bytes .= $chunk;
    }
    return $bytes;
  }

  /**
   * Writes all bytes and treats a zero or failed write as an I/O failure.
   *
   * @param resource $stream
   *   Destination stream.
   * @param string $bytes
   *   Bytes to write.
   */
  private function writeAll($stream, string $bytes): void {
    $offset = 0;
    $length = strlen($bytes);
    while ($offset < $length) {
      $chunk = substr($bytes, $offset, 1048576);
      $written = $this->writeChunk($stream, $chunk);
      if ($written === FALSE || $written <= 0 || $written > strlen($chunk)) {
        throw new PrivateFileException('Private file write made no progress.');
      }
      $offset += $written;
    }
  }

  /**
   * Reads one bounded native chunk.
   */
  protected function readChunk(mixed $stream, int $length): string|false {
    return @fread($stream, $length);
  }

  /**
   * Writes one native chunk.
   */
  protected function writeChunk(mixed $stream, string $bytes): int|false {
    return @fwrite($stream, $bytes);
  }

  /**
   * Flushes an open native stream.
   */
  protected function flush(mixed $stream): bool {
    return @fflush($stream);
  }

  /**
   * Synchronizes a flushed native stream.
   */
  protected function sync(mixed $stream): bool {
    return @fsync($stream);
  }

  /**
   * Closes an open native stream and reports failure.
   */
  protected function close(mixed $stream): bool {
    return @fclose($stream);
  }

  /**
   * Publishes without replacing an existing native name.
   */
  protected function link(string $stage, string $destination): bool {
    return @link($stage, $destination);
  }

  /**
   * Replaces a native name on the same filesystem.
   */
  protected function rename(string $stage, string $destination): bool {
    return @rename($stage, $destination);
  }

  /**
   * Unlinks an owned native name.
   *
   * @phpstan-impure
   */
  protected function unlink(string $path): bool {
    return @unlink($path);
  }

}
