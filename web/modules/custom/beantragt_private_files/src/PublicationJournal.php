<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

/**
 * Persists target-specific ownership while a publication is unresolved.
 */
final class PublicationJournal {

  public function __construct(private readonly string $path) {}

  /**
   * Returns the recorded generation and optional logical copy owner.
   */
  public function load(): ?array {
    if (Paths::statFile($this->path, TRUE) === NULL) {
      return NULL;
    }
    $raw = @file_get_contents($this->path, FALSE, NULL, 0, 512);
    $record = is_string($raw) ? json_decode($raw, TRUE) : NULL;
    if (!is_array($record) || !is_int($record['dev'] ?? NULL) || !is_int($record['ino'] ?? NULL)
      || !preg_match('/^\.btf-stage-[a-f0-9]{32}$/D', $record['stage'] ?? '')) {
      throw new PrivateFileException('Invalid private file publication journal.');
    }
    return $record;
  }

  /**
   * Atomically publishes a synced generation record under the target lock.
   */
  public function save(array $record): void {
    $stage = $this->path . '-' . bin2hex(random_bytes(16));
    $mode = umask(0077);
    try {
      $handle = @fopen($stage, 'xb');
    }
    finally {
      umask($mode);
    }
    if ($handle === FALSE) {
      throw new PrivateFileException('Could not stage private publication ownership.');
    }
    try {
      $bytes = json_encode($record, JSON_THROW_ON_ERROR);
      $written = fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle);
      $closed = fclose($handle);
      if (!$written || !$closed || !@rename($stage, $this->path)) {
        throw new PrivateFileException('Could not persist private publication ownership.');
      }
    }
    finally {
      if (Paths::statFile($stage, TRUE) !== NULL && !@unlink($stage)) {
        throw new PrivateFileException('Could not remove private publication journal stage.');
      }
    }
  }

  /**
   * Clears ownership only after the outcome is known.
   */
  public function clear(): void {
    if (!@unlink($this->path)) {
      throw new PrivateFileException('Could not clear private publication ownership.');
    }
  }

}
