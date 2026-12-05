<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

/**
 * Owns an authenticated RAM-backed scratch file and its active lease.
 */
final class MaterializedFile {

  public function __construct(
    private readonly string $path,
    private mixed $lease,
  ) {}

  /**
   * Returns the path for native consumers such as ZipArchive.
   */
  public function getPath(): string {
    return $this->path;
  }

  /**
   * Deletes the scratch file and releases the active lease.
   */
  public function delete(): void {
    if (is_resource($this->lease)) {
      if (!@unlink($this->path)) {
        throw new PrivateFileException('Could not delete private scratch file.');
      }
      fclose($this->lease);
      $this->lease = NULL;
    }
  }

  /**
   * Provides best-effort cleanup at shutdown.
   */
  public function __destruct() {
    try {
      $this->delete();
    }
    catch (\Throwable) {
      // A stale scratch file can be recovered after its lease closes.
    }
  }

}
