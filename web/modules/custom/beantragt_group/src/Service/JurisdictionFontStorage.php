<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\group\Entity\GroupInterface;
use Psr\Log\LoggerInterface;

/**
 * Stores content-addressed fonts privately and assigns them to jurisdictions.
 */
final class JurisdictionFontStorage {

  public const DIRECTORY = 'private://jurisdiction-fonts';

  public function __construct(
    private readonly JurisdictionConfigServiceInterface $config,
    private readonly FileSystemInterface $fileSystem,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Validates and upserts one font face under the jurisdiction config lock.
   */
  public function assign(GroupInterface $group, string $filename, string $bytes, string $role, string $family, int $weight, string $style): GroupInterface {
    if (!in_array($role, BrandingFontValidator::ROLES, TRUE)) {
      throw new \InvalidArgumentException('invalidRole');
    }
    $error = BrandingFontValidator::faceError($family, $weight, $style)
      ?? BrandingFontValidator::fileError($filename, $bytes);
    if ($error !== NULL) {
      throw new \InvalidArgumentException($error);
    }

    $originalName = BrandingFontValidator::originalName($filename);
    return $this->config->withLockedGroup($group, function (GroupInterface $fresh) use ($bytes, $role, $family, $weight, $style, $originalName): GroupInterface {
      $fonts = $this->assignments($fresh);
      $entry = $fonts[$role] ?? ['family' => $family, 'faces' => []];
      if ($entry['family'] !== $family) {
        throw new \InvalidArgumentException('familyMismatch');
      }
      $hash = hash('sha256', $bytes);
      $faces = [];
      foreach ($entry['faces'] as $face) {
        $faces[$face['weight'] . ':' . $face['style']] = $face;
      }
      $faces[$weight . ':' . $style] = [
        'hash' => $hash,
        'weight' => $weight,
        'style' => $style,
        'originalName' => $originalName,
        'size' => strlen($bytes),
      ];
      $fonts[$role] = ['family' => $family, 'faces' => array_values($faces)];
      if (($error = BrandingFontValidator::assignmentError($fonts)) !== NULL) {
        throw new \InvalidArgumentException($error);
      }

      $uri = $this->uri($fresh, $hash);
      $created = $this->read($fresh, $hash) === NULL;
      try {
        if ($created) {
          $directory = dirname($uri);
          if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY)
            || $this->fileSystem->saveData($bytes, $uri, FileExists::Replace) !== $uri) {
            throw new \RuntimeException('Could not write jurisdiction font.');
          }
        }
        $this->config->mergeSection($fresh, 'theme', ['fonts' => $fonts]);
      }
      finally {
        if ($created) {
          // A failed group save or rollback must leave no new orphan file.
          $this->cleanupAfterTransaction($fresh, [$hash]);
        }
      }
      return $fresh;
    });
  }

  /**
   * Returns validated assignments from the current configuration.
   */
  public function assignments(GroupInterface $group): array {
    $fonts = $this->config->getSection($group, 'theme')['fonts'] ?? [];
    return BrandingFontValidator::assignmentError($fonts) === NULL && is_array($fonts) ? $fonts : [];
  }

  /**
   * Projects assignments with the size of the verified private file.
   */
  public function adminAssignments(GroupInterface $group): array {
    $fonts = $this->assignments($group);
    $sizes = [];
    foreach ($fonts as &$entry) {
      foreach ($entry['faces'] as &$face) {
        // Earlier assignments stored only the content hash and attributes.
        $hash = $face['hash'];
        $face['originalName'] ??= $hash . '.woff2';
        $face['size'] = $sizes[$hash] ??= strlen($this->read($group, $hash) ?? '');
      }
      unset($face);
    }
    unset($entry);
    return $fonts;
  }

  /**
   * Returns all hashes referenced by one jurisdiction's stored assignments.
   *
   * @return string[]
   *   The distinct referenced SHA-256 hashes.
   */
  public function hashes(GroupInterface $group): array {
    $hashes = [];
    foreach ($this->assignments($group) as $entry) {
      foreach ($entry['faces'] as $face) {
        $hashes[$face['hash']] = $face['hash'];
      }
    }
    return array_values($hashes);
  }

  /**
   * Reads one assigned font, verifying the immutable bytes before serving.
   */
  public function readAssigned(GroupInterface $group, string $hash): ?string {
    if (!BrandingFontValidator::isHash($hash) || !in_array($hash, $this->hashes($group), TRUE)) {
      return NULL;
    }
    return $this->read($group, $hash);
  }

  /**
   * Protects references from direct entity saves and revision reverts.
   */
  public function validateReferencesBeforeSave(GroupInterface $group): void {
    $hashes = $this->hashes($group);
    $original = $group->getOriginal();
    if ($original instanceof GroupInterface) {
      // Existing references may outlive the private volume after a restore.
      $hashes = array_diff($hashes, $this->hashes($original));
    }
    if ($hashes === []) {
      return;
    }
    $validate = function () use ($group, $hashes): void {
      foreach ($hashes as $hash) {
        if ($this->read($group, $hash) === NULL) {
          throw new EntityStorageException('A jurisdiction font referenced by this configuration is missing or invalid.');
        }
      }
    };
    if ($group->isNew()) {
      $validate();
      return;
    }
    // A revision revert can reintroduce a hash while a cleanup is running.
    // Keep this lock until the reference is committed or rolled back.
    $this->config->withGroupLock($group, $validate, $this->database);
  }

  /**
   * Deletes unreferenced hashes once any outer database transaction ends.
   *
   * @param \Drupal\group\Entity\GroupInterface $group
   *   The group as of the write or deletion.
   * @param string[]|null $hashes
   *   Deletion candidates, or NULL for all managed files of a deleted group.
   */
  public function cleanupAfterTransaction(GroupInterface $group, ?array $hashes): void {
    if ($hashes === []) {
      return;
    }
    $cleanup = function () use ($group, $hashes): void {
      try {
        $this->config->withGroupLock($group, function () use ($group, $hashes): void {
          $storage = $this->entityTypeManager->getStorage('group');
          $current = $storage->loadUnchanged($group->id());
          if (!$current instanceof GroupInterface || $current->uuid() !== $group->uuid()) {
            $this->deleteHashes($group, $hashes ?? $this->storedHashes($group));
            if ($hashes === NULL) {
              // Remove only an empty directory and leave unmanaged files alone.
              @$this->fileSystem->rmdir($this->directory($group));
            }
            return;
          }
          if ($hashes === NULL) {
            // The group deletion was rolled back.
            return;
          }
          $unused = array_diff($hashes, $this->hashes($current));
          if ($unused !== [] && $storage instanceof RevisionableStorageInterface) {
            // Keep files used by a historical or pending group revision, which
            // can still become the default through a Drupal revision revert.
            $revisions = $storage->getQuery()->allRevisions()->accessCheck(FALSE)
              ->condition('id', $group->id())
              ->exists(JurisdictionConfigService::CONFIG_FIELD)
              ->execute();
            foreach (array_chunk(array_keys($revisions), 50) as $ids) {
              foreach ($storage->loadMultipleRevisions($ids) as $revision) {
                if ($revision instanceof GroupInterface) {
                  $unused = array_diff($unused, $this->hashes($revision));
                }
              }
              if ($unused === []) {
                break;
              }
            }
          }
          $this->deleteHashes($group, $unused);
        });
      }
      catch (\Exception $exception) {
        $this->logger->warning('Font cleanup failed for jurisdiction @id: @message', [
          '@id' => $group->id(),
          '@message' => $exception->getMessage(),
        ]);
      }
    };
    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback($cleanup);
    }
    else {
      $cleanup();
    }
  }

  /**
   * Lists managed hashes in a deleted jurisdiction's own directory.
   */
  private function storedHashes(GroupInterface $group): array {
    $directory = $this->directory($group);
    if (!is_dir($directory)) {
      return [];
    }
    $hashes = [];
    foreach ($this->fileSystem->scanDirectory($directory, '/\A' . BrandingFontValidator::HASH_PATTERN . '\.woff2\z/', ['recurse' => FALSE]) as $file) {
      $hashes[] = $file->name;
    }
    return $hashes;
  }

  /**
   * Deletes a set of validated hashes from this group's private directory.
   */
  private function deleteHashes(GroupInterface $group, array $hashes): void {
    foreach ($hashes as $hash) {
      $this->fileSystem->delete($this->uri($group, $hash));
    }
  }

  /**
   * Reads a bounded payload and verifies its type and digest.
   */
  private function read(GroupInterface $group, string $hash): ?string {
    $uri = $this->uri($group, $hash);
    $bytes = @file_get_contents($uri, FALSE, NULL, 0, BrandingFontValidator::MAX_BYTES + 1);
    if ($bytes === FALSE || BrandingFontValidator::fileError($uri, $bytes) !== NULL || hash('sha256', $bytes) !== $hash) {
      return NULL;
    }
    return $bytes;
  }

  /**
   * Derives the storage location from a group UUID and SHA-256 hash.
   */
  private function uri(GroupInterface $group, string $hash): string {
    if (!BrandingFontValidator::isHash($hash)) {
      throw new \LogicException('Invalid jurisdiction font hash.');
    }
    return $this->directory($group) . '/' . $hash . '.woff2';
  }

  /**
   * Derives the isolated private directory from a group UUID.
   */
  private function directory(GroupInterface $group): string {
    $uuid = $group->uuid();
    if (!is_string($uuid) || preg_match('/\A[a-f0-9-]{36}\z/', $uuid) !== 1) {
      throw new \LogicException('Invalid jurisdiction UUID.');
    }
    return self::DIRECTORY . '/' . $uuid;
  }

}
