<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\file\FileInterface;
use Psr\Log\LoggerInterface;

/**
 * Defers managed file deletion until root commit and verifies zero references.
 *
 * Per-file locks serialize concurrent deleters and cron recovery. Callers that
 * overwrite a managed URI in place via FileExists::Replace (such as Docgen
 * draft previews) already serialize writes under their own case or family lock;
 * a delayed cron recovery on the same URI still checks isReferenced() right
 * before deletion, leaving only a sub-millisecond window if an unlocked writer
 * re-referenced an already-orphaned file row concurrently.
 */
class DeferredFileDelete {

  public const COLLECTION = 'beantragt_private_files.delete_intent';
  private const LOCK_PREFIX = 'beantragt_private_files.delete:';
  private const LOCK_SECONDS = 30.0;
  private const INITIAL_RETRY_SECONDS = 60;
  private const MAX_RETRY_SECONDS = 3600;
  private const DIRECTORY_ESCALATION_SECONDS = 86400;
  private const DIRECTORY_RETRY_SECONDS = 21600;
  private const STAGE_MIN_AGE_SECONDS = 900;

  /**
   * Nesting depth for active batch or reference-check passes.
   */
  private int $batchDepth = 0;

  /**
   * Cached SQL reference (table, column) pairs during a batch pass.
   *
   * @var list<array{0: string, 1: string}>|null
   */
  private ?array $sqlReferenceTargets = NULL;

  /**
   * Cached non-SQL fieldable entity reference map during a batch pass.
   *
   * @var array<string, array{revisionable: bool, base_table: string|null, fields: list<string>}>|null
   */
  private ?array $queryReferenceTargets = NULL;

  public function __construct(
    private readonly Connection $database,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Records a file deletion intent in the active transaction or executes now.
   *
   * @param array<int, mixed> $file_ids
   *   Candidate managed file IDs whose referencing rows were just removed.
   * @param string|null $empty_directory
   *   Optional private:// subdirectory (at least two segments) to prune once
   *   no managed files or recent writes remain after root commit.
   * @param string|null $bulk_archive
   *   Unmanaged incoming ZIP owned by a bulk batch.
   */
  public function schedule(array $file_ids, ?string $empty_directory = NULL, ?string $bulk_archive = NULL): void {
    $fids = $this->normalizeFileIds($file_ids);
    $directory = $this->normalizeDirectory($empty_directory);
    if ($bulk_archive !== NULL && !$this->isBulkArchive($bulk_archive)) {
      throw new \InvalidArgumentException('Invalid bulk archive path.');
    }
    if ($fids === [] && $directory === NULL && $bulk_archive === NULL) {
      return;
    }

    $now = $this->time->getCurrentTime();
    $intent_id = bin2hex(random_bytes(16));
    $this->store()->set($intent_id, [
      'fids' => $fids,
      'directory' => $directory,
      'bulk_archive' => $bulk_archive,
      'created' => $now,
      'next_attempt' => $now + self::INITIAL_RETRY_SECONDS,
      'attempts' => 0,
    ]);

    if (!$this->database->inTransaction()) {
      try {
        $this->drainIntent($intent_id, $now);
      }
      catch (\Throwable $exception) {
        $this->logger->error('Deferred file deletion failed: @class.', [
          '@class' => $exception::class,
        ]);
      }
      return;
    }

    $this->database->transactionManager()->addPostTransactionCallback(
      function (bool $committed) use ($intent_id): void {
        if (!$committed) {
          return;
        }
        try {
          $this->drainIntent($intent_id);
        }
        catch (\Throwable $exception) {
          $this->logger->error('Deferred file deletion callback failed: @class.', [
            '@class' => $exception::class,
          ]);
        }
      },
    );
  }

  /**
   * Returns managed files already covered by a committed or local intent.
   *
   * @return list<int>
   *   Unique file IDs awaiting deletion.
   */
  public function pendingFileIds(): array {
    $ids = [];
    foreach ($this->store()->getAll() as $raw) {
      foreach ($this->normalizeRecord($raw)['fids'] ?? [] as $fid) {
        $ids[$fid] = $fid;
      }
    }
    return array_values($ids);
  }

  /**
   * Drains due committed intents ordered by next_attempt without starvation.
   */
  public function recover(int $now, int $limit = 50): int {
    if ($limit < 1 || $this->database->inTransaction()) {
      return 0;
    }
    $all = $this->store()->getAll();
    if ($all === []) {
      return 0;
    }
    $due = [];
    foreach ($all as $name => $raw) {
      $intent_id = (string) $name;
      $decoded = $this->normalizeRecord($raw);
      if ($decoded === NULL) {
        $this->logger->warning('Removed malformed deferred file deletion intent @id.', [
          '@id' => $intent_id,
        ]);
        $this->store()->delete($intent_id);
        continue;
      }
      if ($decoded['next_attempt'] <= $now) {
        $due[$intent_id] = $decoded;
      }
    }
    if ($due === []) {
      return 0;
    }
    uasort(
      $due,
      static fn(array $a, array $b): int => $a['next_attempt'] <=> $b['next_attempt']
        ?: $a['created'] <=> $b['created'],
    );
    $processed = 0;
    foreach (array_slice(array_keys($due), 0, $limit) as $intent_id) {
      if ($this->drainIntent((string) $intent_id, $now)) {
        $processed++;
      }
    }
    return $processed;
  }

  /**
   * Checks whether any entity field, custom table or file_usage references fid.
   */
  public function isReferenced(int $fid): bool {
    if ($fid < 1) {
      return FALSE;
    }
    $this->batchDepth++;
    try {
      if ($this->sqlReferenceTargets === NULL || $this->queryReferenceTargets === NULL) {
        $this->buildReferenceTargets();
      }
      return $this->checkReferenceTargets($fid);
    }
    finally {
      if (--$this->batchDepth === 0) {
        $this->sqlReferenceTargets = NULL;
        $this->queryReferenceTargets = NULL;
      }
    }
  }

  /**
   * Executes one persisted intent if it survived the root commit.
   *
   * This can run inside Core's callback loop. Do not rely on newly registered
   * post-transaction callbacks firing during the same commit.
   */
  private function drainIntent(string $intent_id, ?int $now = NULL): bool {
    if ($intent_id === '' || $this->database->inTransaction()) {
      return FALSE;
    }
    $store = $this->store();
    $raw = $store->get($intent_id);
    if ($raw === NULL) {
      // Savepoint or root transaction rolled back; nothing to delete.
      return FALSE;
    }
    $decoded = $this->normalizeRecord($raw);
    if ($decoded === NULL) {
      $this->logger->warning('Removed malformed deferred file deletion intent @id.', [
        '@id' => $intent_id,
      ]);
      $store->delete($intent_id);
      return FALSE;
    }
    $current_time = $now ?? $this->time->getCurrentTime();
    [$remaining, $defer_until] = $this->executeBatch($decoded['fids'], $decoded['directory'], $current_time);
    $archive = $decoded['bulk_archive'];
    if ($archive !== NULL) {
      try {
        $this->deleteBulkArchive($archive);
        $archive = NULL;
      }
      catch (\Throwable $exception) {
        $this->logger->error('Could not delete bulk archive: @class.', ['@class' => $exception::class]);
      }
    }
    if ($remaining === [] && $defer_until === NULL && $archive === NULL) {
      $store->delete($intent_id);
      return TRUE;
    }
    $attempts = $decoded['attempts'] + 1;
    $delay = min(self::MAX_RETRY_SECONDS, self::INITIAL_RETRY_SECONDS * (1 << min(6, $attempts - 1)));
    $escalated = $decoded['directory_escalated'];
    if ($defer_until !== NULL) {
      if ($current_time - $decoded['created'] >= self::DIRECTORY_ESCALATION_SECONDS) {
        if (!$escalated) {
          $this->logger->error('Private directory cleanup intent @id is still pending after 24 hours.', ['@id' => $intent_id]);
          $escalated = TRUE;
        }
        $delay = self::DIRECTORY_RETRY_SECONDS;
      }
      else {
        $this->logger->warning('Private directory cleanup postponed for intent @id.', ['@id' => $intent_id]);
      }
    }
    $next_attempt = $current_time + $delay;
    if ($defer_until !== NULL && $defer_until > $next_attempt) {
      $next_attempt = $defer_until;
    }
    $store->set($intent_id, [
      'fids' => $remaining,
      'directory' => $decoded['directory'],
      'directory_escalated' => $escalated,
      'bulk_archive' => $archive,
      'created' => $decoded['created'],
      'next_attempt' => $next_attempt,
      'attempts' => $attempts,
    ]);
    return FALSE;
  }

  /**
   * Accepts only the UUID-based archive path returned by BulkBatch.
   */
  private function isBulkArchive(string $uri): bool {
    return preg_match('@\Aprivate://bulk/incoming/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\.zip\z@i', $uri) === 1;
  }

  /**
   * Rechecks both unmanaged and managed ownership before removing a ZIP.
   */
  private function deleteBulkArchive(string $uri): void {
    if ($this->database->schema()->tableExists('bulk_batch') && $this->database->select('bulk_batch', 'b')
      ->fields('b', ['id'])->condition('field_archive', $uri)->range(0, 1)->execute()->fetchField() !== FALSE) {
      return;
    }
    if ($this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri])) {
      return;
    }
    if (Paths::exists($uri)) {
      $this->fileSystem->delete(Paths::payload($uri));
    }
  }

  /**
   * Deletes each truly unreferenced file under its per-file lock.
   *
   * @param list<int> $fids
   *   Candidate file IDs.
   * @param string|null $directory
   *   Private directory owned by the removed record.
   * @param int $now
   *   Reference UNIX timestamp for orphan age verification.
   *
   * @return array{0: list<int>, 1: int|null}
   *   Remaining file IDs and an optional directory retry timestamp.
   */
  private function executeBatch(array $fids, ?string $directory, int $now): array {
    $remaining = [];
    if ($fids !== []) {
      $this->batchDepth++;
      try {
        if ($this->sqlReferenceTargets === NULL || $this->queryReferenceTargets === NULL) {
          $this->buildReferenceTargets();
        }
        $file_storage = $this->entityTypeManager->getStorage('file');
        foreach ($fids as $fid) {
          $lock_name = self::LOCK_PREFIX . $fid;
          if (!$this->lock->acquire($lock_name, self::LOCK_SECONDS)) {
            $remaining[] = $fid;
            $this->logger->notice('Deferred deletion of file @fid postponed due to active lock.', [
              '@fid' => $fid,
            ]);
            continue;
          }
          try {
            $file_storage->resetCache([$fid]);
            if ($this->checkReferenceTargets($fid)) {
              $this->logger->warning('Skipped deferred deletion of still-referenced file @fid.', [
                '@fid' => $fid,
              ]);
              continue;
            }
            $file = $file_storage->load($fid);
            if ($file instanceof FileInterface) {
              // File::preDelete() swallows unlink errors. Keep the file row
              // for cron when the payload could not actually be removed.
              $transaction = $this->database->startTransaction();
              try {
                $uri = $file->getFileUri();
                $file->delete();
                clearstatcache();
                if (is_file($uri)) {
                  throw new PrivateFileException('Managed payload deletion failed.');
                }
              }
              catch (\Throwable $error) {
                $transaction->rollBack();
                throw $error;
              }
              finally {
                unset($transaction);
              }
            }
          }
          catch (\Throwable $exception) {
            $remaining[] = $fid;
            $this->logger->error('Could not delete unreferenced file @fid: @class.', [
              '@fid' => $fid,
              '@class' => $exception::class,
            ]);
          }
          finally {
            $this->lock->release($lock_name);
          }
        }
      }
      finally {
        if (--$this->batchDepth === 0) {
          $this->sqlReferenceTargets = NULL;
          $this->queryReferenceTargets = NULL;
        }
      }
    }
    $defer_until = NULL;
    if ($remaining === [] && $directory !== NULL) {
      try {
        $defer_until = $this->pruneDirectory($directory, $now);
      }
      catch (\Throwable) {
        // Keep the intent even if the filesystem or ownership check failed.
        $defer_until = $now;
      }
    }
    return [$remaining, $defer_until];
  }

  /**
   * Builds SQL and entity-query reference targets once for the current batch.
   */
  private function buildReferenceTargets(): void {
    $schema = $this->database->schema();
    $sql_targets = [];
    $query_targets = [];

    $custom_tables = [
      'beantragt_docgen_document' => ['docx_file_id', 'pdf_file_id', 'cover_pdf_file_id'],
      'beantragt_external_response_document' => ['file_id'],
    ];
    foreach ($custom_tables as $table => $columns) {
      if (!$schema->tableExists($table)) {
        continue;
      }
      foreach ($columns as $column) {
        if ($schema->fieldExists($table, $column)) {
          $sql_targets[] = [$table, $column];
        }
      }
    }

    foreach ($this->entityFieldManager->getFieldMap() as $entity_type_id => $fields) {
      if ($entity_type_id === 'file' || !$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      $definition = $this->entityTypeManager->getDefinition($entity_type_id);
      if (!$definition->entityClassImplements(FieldableEntityInterface::class)) {
        continue;
      }
      $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      $target_fields = [];
      foreach ($fields as $field_name => $info) {
        if (!isset($storage_definitions[$field_name])) {
          continue;
        }
        $type = (string) ($info['type'] ?? '');
        if ($type === 'file' || $type === 'image') {
          $target_fields[] = $field_name;
        }
        elseif ($type === 'entity_reference' && $storage_definitions[$field_name]->getSetting('target_type') === 'file') {
          $target_fields[] = $field_name;
        }
      }
      if ($target_fields === []) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      if ($storage instanceof SqlContentEntityStorage) {
        $mapping = $storage->getTableMapping();
        foreach ($target_fields as $field_name) {
          $columns = $mapping->getColumnNames($field_name);
          $column = $columns['target_id'] ?? NULL;
          if (!is_string($column) || $column === '') {
            continue;
          }
          foreach (array_unique($mapping->getAllFieldTableNames($field_name)) as $table) {
            if ($schema->tableExists($table) && $schema->fieldExists($table, $column)) {
              $sql_targets[] = [$table, $column];
            }
          }
        }
      }
      else {
        $base_table = $definition->getBaseTable();
        $query_targets[$entity_type_id] = [
          'revisionable' => $definition->isRevisionable(),
          'base_table' => is_string($base_table) ? $base_table : NULL,
          'fields' => $target_fields,
        ];
      }
    }

    $this->sqlReferenceTargets = $sql_targets;
    $this->queryReferenceTargets = $query_targets;
  }

  /**
   * Evaluates cached reference targets for one file ID.
   */
  private function checkReferenceTargets(int $fid): bool {
    if ($this->sqlReferenceTargets === NULL || $this->queryReferenceTargets === NULL) {
      $this->buildReferenceTargets();
    }
    $schema = $this->database->schema();
    if ($schema->tableExists('file_usage')) {
      $used = $this->database->select('file_usage', 'u')
        ->fields('u', ['fid'])
        ->condition('fid', $fid)
        ->condition('count', 0, '>')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($used !== FALSE) {
        return TRUE;
      }
    }

    $by_table = [];
    foreach ($this->sqlReferenceTargets as [$table, $column]) {
      $by_table[$table][$column] = $column;
    }
    foreach ($by_table as $table => $columns) {
      $query = $this->database->select($table, 't');
      $query->addExpression('1');
      $or = $query->orConditionGroup();
      foreach ($columns as $column) {
        $or->condition($column, $fid);
      }
      if ($query->condition($or)->range(0, 1)->execute()->fetchField() !== FALSE) {
        return TRUE;
      }
    }

    foreach ($this->queryReferenceTargets as $entity_type_id => $meta) {
      if ($meta['base_table'] !== NULL && !$schema->tableExists($meta['base_table'])) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      $query = $storage->getQuery()->accessCheck(FALSE)->range(0, 1);
      if ($meta['revisionable']) {
        $query->allRevisions();
      }
      $or = $query->orConditionGroup();
      foreach ($meta['fields'] as $field_name) {
        $or->condition($field_name . '.target_id', $fid);
      }
      if ($query->condition($or)->execute() !== []) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Removes orphaned copies only after all managed owners have gone.
   *
   * @return int|null
   *   Earliest retry time, subject to backoff, or NULL on completion.
   */
  private function pruneDirectory(string $uri, int $now): ?int {
    $managed = $this->database->select('file_managed', 'f')
      ->fields('f', ['fid'])
      ->condition('uri', $this->database->escapeLike($uri . '/') . '%', 'LIKE')
      ->range(0, 1)->execute()->fetchField();
    if ($managed !== FALSE) {
      return $now;
    }

    // Validate each component before descent. Resolving a symlink first
    // would apply the ownership check to a different directory.
    $path = Paths::root();
    foreach (explode('/', substr($uri, strlen('private://'))) as $segment) {
      Paths::segment($segment);
      $path .= '/' . $segment;
      clearstatcache(TRUE, $path);
      if (@lstat($path) === FALSE) {
        return NULL;
      }
      Paths::directory($path, trusted: TRUE);
    }
    return $this->removeOrphans($path, $now);
  }

  /**
   * Removes aged regular files, preserving recent writes and unsafe entries.
   */
  private function removeOrphans(string $path, int $now): ?int {
    Paths::directory($path, trusted: TRUE);
    $entries = @scandir($path);
    if ($entries === FALSE) {
      return $now;
    }
    $retry = NULL;
    foreach ($entries as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      $child = $path . '/' . $entry;
      if (is_dir($child) && !is_link($child)) {
        $pending = $this->removeOrphans($child, $now);
        if ($pending !== NULL) {
          $retry = max($retry ?? $now, $pending);
        }
        continue;
      }
      // Includes stage files and copies whose File entity never committed.
      $stat = Paths::statFile($child);
      $eligible = $stat['ctime'] + self::STAGE_MIN_AGE_SECONDS + 1;
      if ($eligible > $now) {
        $retry = max($retry ?? $now, $eligible);
      }
      elseif (!@unlink($child)) {
        return $now;
      }
    }
    if ($retry !== NULL) {
      return $retry;
    }
    return @rmdir($path) ? NULL : $now;
  }

  /**
   * Returns the database-backed key-value collection.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

  /**
   * Normalizes positive integer file IDs in input order.
   *
   * @param array<int, mixed> $file_ids
   *   Raw candidate IDs.
   *
   * @return list<int>
   *   Unique positive integer file IDs.
   */
  private function normalizeFileIds(array $file_ids): array {
    $normalized = [];
    foreach ($file_ids as $id) {
      $fid = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
      if ($fid > 0) {
        $normalized[$fid] = $fid;
      }
    }
    return array_values($normalized);
  }

  /**
   * Accepts only bounded private:// URIs at least two path segments deep.
   */
  private function normalizeDirectory(?string $directory): ?string {
    if (!is_string($directory)) {
      return NULL;
    }
    $trimmed = rtrim($directory, '/');
    if ($trimmed === '' || !str_starts_with($trimmed, 'private://')
      || str_contains($trimmed, '..')
      || str_contains($trimmed, "\0")
      || str_contains($trimmed, '\\')) {
      return NULL;
    }
    $relative = substr($trimmed, strlen('private://'));
    $segments = explode('/', $relative);
    if (count($segments) < 2) {
      return NULL;
    }
    foreach ($segments as $segment) {
      if ($segment === '' || $segment === '.') {
        return NULL;
      }
    }
    return $trimmed;
  }

  /**
   * Validates a decoded key-value intent record.
   *
   * @return array{fids: list<int>, directory: string|null, directory_escalated: bool, bulk_archive: string|null, created: int, next_attempt: int, attempts: int}|null
   *   Normalized record or NULL if malformed.
   */
  private function normalizeRecord(mixed $raw): ?array {
    if (!is_array($raw) || !is_array($raw['fids'] ?? NULL) || !is_int($raw['created'] ?? NULL)) {
      return NULL;
    }
    $directory = $raw['directory'] ?? NULL;
    if ($directory !== NULL && !is_string($directory)) {
      return NULL;
    }
    $normalized_dir = $directory === NULL ? NULL : $this->normalizeDirectory($directory);
    if ($directory !== NULL && $normalized_dir === NULL) {
      return NULL;
    }
    $fids = $this->normalizeFileIds($raw['fids']);
    $archive = $raw['bulk_archive'] ?? NULL;
    if ($archive !== NULL && (!is_string($archive) || !$this->isBulkArchive($archive))) {
      return NULL;
    }
    if ($fids === [] && $normalized_dir === NULL && $archive === NULL) {
      return NULL;
    }
    $next_attempt = is_int($raw['next_attempt'] ?? NULL) ? $raw['next_attempt'] : $raw['created'];
    $attempts = is_int($raw['attempts'] ?? NULL) && $raw['attempts'] >= 0 ? $raw['attempts'] : 0;
    return [
      'fids' => $fids,
      'directory' => $normalized_dir,
      'directory_escalated' => ($raw['directory_escalated'] ?? FALSE) === TRUE,
      'bulk_archive' => $archive,
      'created' => $raw['created'],
      'next_attempt' => $next_attempt,
      'attempts' => $attempts,
    ];
  }

}
