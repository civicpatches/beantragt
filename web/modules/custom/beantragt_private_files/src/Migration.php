<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;

/**
 * Walks actual site storage and verifies file metadata and references.
 */
class Migration {

  public const RESULT_STATE = 'beantragt_private_files.verification';
  private const LOCK = 'beantragt_private_files.migration';

  public function __construct(
    private readonly PrivateFileStore $store,
    private readonly EntityTypeManagerInterface $entities,
    private readonly Connection $database,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Scans or migrates payloads and returns the verification result.
   *
   * @param string $mode
   *   One of dry-run, check, or run.
   * @param bool $backupVerified
   *   Operator attestation of the independently restored coherent backup.
   * @param callable $report
   *   Diagnostics sink for a restricted operator console.
   */
  public function execute(string $mode, bool $backupVerified, callable $report): array {
    if (!in_array($mode, ['dry-run', 'check', 'run'], TRUE)) {
      throw new \InvalidArgumentException('Unknown private file migration mode.');
    }
    if (!$this->lock->acquire(self::LOCK, 86400.0)) {
      throw new PrivateFileException('A private file migration or verification is already active.');
    }
    $result = [
      'timestamp' => $this->time->getCurrentTime(),
      'mode' => $mode,
      'complete' => FALSE,
      'ok' => FALSE,
      'counts' => [
        'roots' => 0,
        'absent_roots' => 0,
        'encrypted' => 0,
        'legacy' => 0,
        'migrated' => 0,
        'invalid' => 0,
        'untraversable' => 0,
        'stages' => 0,
        'stale_scratch' => 0,
        'size_mismatch' => 0,
        'reconciled' => 0,
        'unresolved' => 0,
      ],
    ];
    $volumeLock = NULL;
    $recordResult = $mode === 'check';
    try {
      if ($recordResult) {
        $this->persist($result);
      }
      try {
        $this->store->key();
        $root = Paths::root();
        $volumeLock = @fopen($root, 'rb');
        if ($volumeLock === FALSE || !flock($volumeLock, LOCK_EX | LOCK_NB)) {
          throw new PrivateFileException('Could not claim the private volume for verification.');
        }
        $this->checkVolume($root);
        if ($mode === 'run') {
          Volume::requireBinding($root, $this->state);
          if (!$this->state->get(PrivateFileStore::KEY_CHECK_STATE)) {
            throw new PrivateFileException('No authenticated historical key proof. Verify the established application key during the upgrade before migrating.');
          }
          $this->preconditions($backupVerified);
          $this->scan($root, FALSE, $result['counts'], $report);
          $this->metadata(FALSE, $result['counts'], $report);
          $this->verifyStoredReferences($result['counts'], $report);
          $this->scanPublicationJournals($root, $result['counts'], $report);
          $counts = $result['counts'];
          if ($counts['untraversable'] || $counts['invalid'] || $counts['stages'] || $counts['unresolved']) {
            throw new PrivateFileException('Private migration preflight found unresolved files or references. Reconcile the reported inventory before retrying.');
          }
          // Legacy files and interrupted runs may have stale stored sizes.
          // Authorize the first write only after checking the whole inventory.
          $recordResult = TRUE;
          $this->persist($result);
          Volume::qualify($root);
          $result['counts']['stale_scratch'] = Scratch::recover($this->time->getCurrentTime(), TRUE);
          $this->scan($root, TRUE, $result['counts'], $report);
          $this->metadata(TRUE, $result['counts'], $report);
          $result['counts']['size_mismatch'] = 0;
        }
        else {
          $result['counts']['stale_scratch'] = Scratch::recover($this->time->getCurrentTime(), FALSE);
        }
        $this->scan($root, FALSE, $result['counts'], $report);
        $this->metadata(FALSE, $result['counts'], $report);
        $this->verifyStoredReferences($result['counts'], $report);
        $this->scanPublicationJournals($root, $result['counts'], $report);
        $result['complete'] = $result['counts']['untraversable'] === 0;
        $counts = $result['counts'];
        $result['ok'] = $result['complete']
          && ($mode === 'dry-run' || $counts['legacy'] === 0)
          && $counts['invalid'] === 0 && $counts['stages'] === 0 && $counts['unresolved'] === 0
          && $counts['size_mismatch'] === 0;
        if ($mode === 'run' && $result['ok']) {
          $this->completeMigration($result);
          return $result;
        }
      }
      catch (\Throwable $e) {
        $result['complete'] = FALSE;
        $result['ok'] = FALSE;
        $report($e instanceof PrivateFileException ? $e->getMessage() : 'Private file verification failed (' . $e::class . ').');
      }
      if ($recordResult) {
        $this->persist($result);
      }
      return $result;
    }
    finally {
      if (is_resource($volumeLock)) {
        fclose($volumeLock);
      }
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Gates self-host web and worker startup on the verified site and volume.
   */
  public function selfhostPreflight(): void {
    $this->store->key();
    Scratch::verifyRuntime();
    $root = Paths::root();
    $this->state->resetCache();
    $this->checkVolume($root, $this->state->get('beantragt_private_files.fresh_pending') === TRUE);
    if ($this->state->get('beantragt_private_files.fresh_pending') === TRUE) {
      // Only a new installation can qualify its volume without migration.
      Volume::qualify($root);
      Volume::bind($root, $this->state);
      $result = $this->execute('check', FALSE, static function (): void {});
      if ($result['ok']) {
        $this->state->delete('beantragt_private_files.fresh_pending');
      }
    }
    Volume::requireBinding($root, $this->state);
    $result = $this->state->get(self::RESULT_STATE);
    if ($this->state->get(PrivateFileStore::LEGACY_STATE) !== FALSE
      || !$this->state->get(PrivateFileStore::KEY_CHECK_STATE)
      || !is_array($result) || !$result['ok'] || !$result['complete'] || $result['mode'] !== 'check') {
      throw new PrivateFileException('Self-host startup requires private file migration and a successful final check.');
    }
  }

  /**
   * Proves an explicit mount and checks any existing site/volume pairing.
   */
  protected function checkVolume(string $root, bool $resumeBinding = FALSE): void {
    Volume::requirePersistentMount($root);
    Volume::validateIdentity($root, $this->state, $resumeBinding);
  }

  /**
   * Refuses mutation without operator recovery evidence and quiet workers.
   */
  private function preconditions(bool $backupVerified): void {
    if (!$backupVerified || !$this->state->get('system.maintenance_mode', FALSE)) {
      throw new PrivateFileException('Migration requires a verified restore and maintenance mode.');
    }
    $now = $this->time->getCurrentTime();
    if ($this->database->schema()->tableExists('semaphore')) {
      $active = $this->database->select('semaphore', 's')
        ->condition('name', 'cron')
        ->condition('expire', $now, '>')
        ->countQuery()->execute()->fetchField();
      if ($active) {
        throw new PrivateFileException('Drupal cron is still active.');
      }
    }
    if ($this->database->schema()->tableExists('queue')) {
      $active = $this->database->select('queue', 'q')
        ->condition('expire', $now, '>')
        ->condition('name', 'beantragt_%', 'LIKE')
        ->countQuery()->execute()->fetchField();
      if ($active) {
        throw new PrivateFileException('Beantragt queue leases are still active.');
      }
    }
  }

  /**
   * Performs a complete bounded walk, including unmanaged and hidden files.
   */
  private function scan(string $root, bool $migrate, array &$counts, callable $report): void {
    foreach (['roots', 'absent_roots', 'encrypted', 'legacy', 'invalid', 'untraversable', 'stages'] as $name) {
      $counts[$name] = 0;
    }
    foreach (Paths::ROOTS as $prefix) {
      $this->renewLock();
      $counts['roots']++;
      try {
        $directory = $root;
        foreach (explode('/', $prefix) as $part) {
          $directory .= '/' . $part;
          clearstatcache(TRUE, $directory);
          if (@lstat($directory) === FALSE && is_readable(dirname($directory))) {
            $counts['absent_roots']++;
            continue 2;
          }
          Paths::directory($directory, trusted: TRUE);
        }
        $this->walk($directory, $prefix, $migrate, $counts, $report);
      }
      catch (\Throwable $e) {
        $counts['untraversable']++;
        $report('Incomplete traversal at private://' . $prefix);
        if ($migrate) {
          throw new PrivateFileException('Private migration stopped before completing the traversal.', 0, $e);
        }
      }
    }
  }

  /**
   * Traverses validated directories without following symlinks.
   */
  private function walk(string $directory, string $relative, bool $migrate, array &$counts, callable $report): void {
    foreach (new \FilesystemIterator($directory) as $entry) {
      $name = $entry->getFilename();
      $path = $entry->getPathname();
      $uri = 'private://' . $relative . '/' . $name;
      try {
        Paths::segment($name);
        clearstatcache(TRUE, $path);
        $stat = @lstat($path);
        if ($stat !== FALSE && ($stat['mode'] & 0170000) === 0040000) {
          Paths::directory($path, trusted: TRUE);
          $this->walk($path, $relative . '/' . $name, $migrate, $counts, $report);
          continue;
        }
        $stat = Paths::statFile($path);
      }
      catch (\Throwable $e) {
        $counts['untraversable']++;
        $report('Invalid path or unreadable entry: ' . $uri);
        if ($migrate) {
          throw $e;
        }
        continue;
      }

      if (str_starts_with($name, '.btf-stage-')) {
        $counts['stages']++;
        $report('Staging artifact requires reconciliation: ' . $uri);
        if ($migrate) {
          throw new PrivateFileException('Unresolved staging artifact.');
        }
        continue;
      }
      try {
        [$bytes, $encrypted] = $this->store->inspect($uri);
        unset($bytes);
        if (!$encrypted && $migrate && $this->store->migrate($uri)) {
          $counts['migrated']++;
          $encrypted = TRUE;
        }
        $counts[$encrypted ? 'encrypted' : 'legacy']++;
        if (!$encrypted) {
          $report('Legacy plaintext: ' . $uri);
        }
      }
      catch (PrivateFileException $e) {
        $counts['invalid']++;
        $report('Payload verification failed: ' . $uri . ' (' . $e->getMessage() . ')');
        if ($migrate) {
          throw $e;
        }
      }
    }
  }

  /**
   * Reconciles only managed stored size and inventories protected references.
   */
  private function metadata(bool $mutate, array &$counts, callable $report): void {
    $storage = $this->entities->getStorage('file');
    $last = 0;
    do {
      $this->renewLock();
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition('fid', $last, '>')->condition('uri', 'private://%', 'LIKE')->sort('fid')->range(0, 250)->execute();
      $storage->resetCache($ids);
      foreach ($storage->loadMultiple($ids) as $file) {
        if (!Paths::protected($file->getFileUri())) {
          continue;
        }
        $uri = $file->getFileUri();
        try {
          $stat = Paths::statFile(Paths::payload($uri));
          $key = 'beantragt_private_files.reconcile.' . hash('sha256', $uri);
          if ($this->state->get($key)) {
            $counts['unresolved']++;
            $report('Publication requires operator reconciliation: ' . $uri);
          }
          if ((int) $file->getSize() !== (int) $stat['size']) {
            $counts['size_mismatch']++;
            if ($mutate) {
              $this->database->update('file_managed')->fields(['filesize' => $stat['size']])
                ->condition('fid', $file->id())->execute();
              $storage->resetCache([$file->id()]);
              Cache::invalidateTags($file->getCacheTags());
              $counts['reconciled']++;
            }
          }
        }
        catch (PrivateFileException) {
          $counts['unresolved']++;
          $report('Managed file does not resolve to a payload: ' . $uri);
        }
      }
      if ($ids) {
        $last = (int) end($ids);
      }
    } while (count($ids) === 250);

    foreach ([
      'application_attachment' => ['field_file', 'field_guard_derivative'],
      'application_comment' => ['field_attachments'],
      'bulk_item' => ['field_file'],
    ] as $type => $fields) {
      if (!$this->entities->hasDefinition($type)) {
        continue;
      }
      $entityStorage = $this->entities->getStorage($type);
      $idKey = (string) $this->entities->getDefinition($type)->getKey('id');
      $last = 0;
      do {
        $ids = $entityStorage->getQuery()->accessCheck(FALSE)->condition($idKey, $last, '>')->sort($idKey)->range(0, 250)->execute();
        foreach ($entityStorage->loadMultiple($ids) as $entity) {
          if (!$entity instanceof FieldableEntityInterface) {
            continue;
          }
          foreach ($fields as $field) {
            if (!$entity->hasField($field)) {
              continue;
            }
            foreach ($entity->get($field) as $item) {
              if ($item->isEmpty()) {
                continue;
              }
              $file = $item instanceof EntityReferenceItem ? $item->get('entity')->getValue() : NULL;
              if (!$file instanceof FileInterface || !Paths::protected($file->getFileUri())) {
                $counts['unresolved']++;
                $report($file instanceof FileInterface ? 'Out-of-scope attachment reference: ' . $file->getFileUri() : 'Dangling attachment reference: ' . $type . ' #' . $entity->id());
              }
            }
          }
        }
        $entityStorage->resetCache($ids);
        if ($ids) {
          $last = (int) end($ids);
        }
      } while (count($ids) === 250);
    }
  }

  /**
   * Inventories repository references outside Drupal's File field API.
   */
  private function verifyStoredReferences(array &$counts, callable $report): void {
    foreach ([
      'beantragt_external_response_document' => ['external_responses', ['file_id']],
      'beantragt_docgen_document' => ['docgen/cases', ['docx_file_id', 'pdf_file_id', 'cover_pdf_file_id']],
    ] as $table => [$scope, $columns]) {
      if (!$this->database->schema()->tableExists($table)) {
        continue;
      }
      foreach ($columns as $column) {
        if (!$this->database->schema()->fieldExists($table, $column)) {
          continue;
        }
        $query = $this->database->select($table, 'document');
        $file = $query->leftJoin('file_managed', 'managed', "document.$column = %alias.fid");
        $query->fields('document', ['uuid'])->fields($file, ['uri'])
          ->condition("document.$column", 0, '>');
        foreach ($query->execute() as $row) {
          if (!is_string($row->uri) || Paths::scope($row->uri) !== $scope) {
            $counts['unresolved']++;
            $report('Invalid document file reference: ' . ($row->uri ?? $row->uuid));
          }
        }
      }
    }
    if ($this->database->schema()->fieldExists('bulk_batch', 'field_archive')) {
      $archives = $this->database->select('bulk_batch', 'b')
        ->fields('b', ['uuid', 'field_archive'])->isNotNull('field_archive')
        ->condition('field_archive', '', '<>')->execute();
      foreach ($archives as $archive) {
        $uri = $archive->field_archive;
        try {
          if ($uri !== 'private://bulk/incoming/' . $archive->uuid . '.zip' || !Paths::exists($uri)) {
            throw new PrivateFileException('Invalid bulk archive reference.');
          }
        }
        catch (PrivateFileException) {
          $counts['unresolved']++;
          $report('Invalid bulk archive reference: ' . $uri);
        }
      }
    }
  }

  /**
   * Reports unresolved ownership, including unmanaged and orphaned targets.
   */
  private function scanPublicationJournals(string $root, array &$counts, callable $report): void {
    $directory = $root . '/.beantragt-private-files';
    clearstatcache(TRUE, $directory);
    if (@lstat($directory) === FALSE) {
      return;
    }
    Paths::directory($directory, trusted: TRUE);
    foreach (new \FilesystemIterator($directory) as $entry) {
      $name = $entry->getFilename();
      Paths::statFile($entry->getPathname());
      if (preg_match('/^[a-f0-9]{64}$/D', $name)) {
        continue;
      }
      $counts['unresolved']++;
      $report('Unresolved private publication journal: ' . hash('sha256', $name));
    }
  }

  /**
   * Writes a result and verifies the state backend returned it.
   */
  private function persist(array $result): void {
    $this->renewLock();
    $this->state->set(self::RESULT_STATE, $result);
    $this->state->resetCache();
    if ($this->state->get(self::RESULT_STATE) !== $result) {
      throw new PrivateFileException('Could not persist private file verification status.');
    }
  }

  /**
   * Renews the database lease and fences an expired verifier from results.
   */
  private function renewLock(): void {
    if (!$this->lock->acquire(self::LOCK, 86400.0)) {
      throw new PrivateFileException('The private file migration lock was lost.');
    }
  }

  /**
   * Commits success with strict mode.
   */
  private function completeMigration(array $result): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->state->set(PrivateFileStore::LEGACY_STATE, FALSE);
      $this->state->delete('beantragt_private_files.fresh_pending');
      $this->persist($result);
      if ($this->state->get(PrivateFileStore::LEGACY_STATE) !== FALSE) {
        throw new PrivateFileException('Could not close the private file transition.');
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->state->resetCache();
      throw $e;
    }
    $transaction->commitOrRelease();
  }

}
