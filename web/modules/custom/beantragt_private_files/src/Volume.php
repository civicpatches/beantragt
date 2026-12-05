<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Core\State\StateInterface;

/**
 * Checks the native volume and ties it to the site database.
 */
final class Volume {

  private const ID_STATE = 'beantragt_private_files.volume_identity';
  private const BINDING_STATE = 'beantragt_private_files.volume_binding_intent';
  private const ID_FILE = '/.beantragt-private-files-volume';

  /**
   * Checks that the private root is on an explicit persistent mount.
   */
  public static function requirePersistentMount(string $root): void {
    $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
    $best = '';
    $type = '';
    foreach ($mounts ?: [] as $mount) {
      [$left, $right] = explode(' - ', $mount, 2);
      $point = stripcslashes(explode(' ', $left)[4]);
      if (($root === $point || str_starts_with($root, rtrim($point, '/') . '/')) && strlen($point) >= strlen($best)) {
        $best = $point;
        $type = explode(' ', $right, 2)[0];
      }
    }
    if ($best === '' || $best === '/' || in_array($type, ['tmpfs', 'ramfs', 'overlay'], TRUE)) {
      throw new PrivateFileException('The private root is not on an explicit persistent volume.');
    }
  }

  /**
   * Requires a durable volume pairing on an established installation.
   */
  public static function requireBinding(string $root, StateInterface $state): void {
    $expected = $state->get(self::ID_STATE);
    if (!is_string($expected) || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1) {
      throw new PrivateFileException('No established private volume identity. Capture the pairing on the verified old installation in the closed maintenance window before upgrading.');
    }
    self::validateIdentity($root, $state);
  }

  /**
   * Checks the ID once the site and volume have been paired.
   */
  public static function validateIdentity(string $root, StateInterface $state, bool $resumeBinding = FALSE): void {
    $expected = $state->get(self::ID_STATE);
    $intent = $state->get(self::BINDING_STATE);
    $stat = Paths::statFile($root . self::ID_FILE, TRUE);
    if ($expected === NULL && $stat === NULL && ($intent === NULL || $resumeBinding)) {
      return;
    }
    $expected ??= $resumeBinding ? $intent : NULL;
    if (!is_string($expected) || $stat === NULL || $stat['size'] !== 64
      || !hash_equals($expected, (string) @file_get_contents($root . self::ID_FILE, FALSE, NULL, 0, 65))) {
      throw new PrivateFileException('Private volume identity does not match the site database.');
    }
  }

  /**
   * Pairs the volume and database, resuming an interrupted verified binding.
   */
  public static function bind(string $root, StateInterface $state): void {
    self::validateIdentity($root, $state, TRUE);
    if ($state->get(self::ID_STATE) !== NULL) {
      return;
    }
    $id = $state->get(self::BINDING_STATE);
    if ($id === NULL) {
      $id = bin2hex(random_bytes(32));
      $state->set(self::BINDING_STATE, $id);
      $state->resetCache();
      if ($state->get(self::BINDING_STATE) !== $id) {
        throw new PrivateFileException('Could not persist the private volume binding intent.');
      }
    }
    $path = $root . self::ID_FILE;
    if (Paths::statFile($path, TRUE) === NULL) {
      self::publishIdentity($path, $id);
    }
    self::validateIdentity($root, $state, TRUE);
    $state->set(self::ID_STATE, $id);
    $state->resetCache();
    self::validateIdentity($root, $state);
    $state->delete(self::BINDING_STATE);
  }

  /**
   * Publishes a fully synced volume identity without overwriting a marker.
   */
  private static function publishIdentity(string $path, string $id): void {
    $stage = $path . '-' . bin2hex(random_bytes(16));
    $file = @fopen($stage, 'xb');
    if ($file === FALSE) {
      throw new PrivateFileException('Could not stage the private volume identity.');
    }
    try {
      $written = fwrite($file, $id) === strlen($id) && fflush($file) && fsync($file);
      $closed = fclose($file);
      if (!$written || !$closed || !@link($stage, $path)) {
        throw new PrivateFileException('Could not publish the private volume identity.');
      }
    }
    finally {
      if (!@unlink($stage)) {
        throw new PrivateFileException('Could not remove the private volume identity stage.');
      }
    }
  }

  /**
   * Qualifies exclusive creation, no-replace, replacement, sync and locking.
   */
  public static function qualify(string $root): void {
    $prefix = $root . '/.btf-probe-' . bin2hex(random_bytes(16));
    $source = $prefix . '-source';
    $target = $prefix . '-target';
    $file = @fopen($source, 'xb');
    if ($file === FALSE) {
      throw new PrivateFileException('Private volume staging probe failed.');
    }
    $other = NULL;
    try {
      if (!flock($file, LOCK_EX | LOCK_NB) || fwrite($file, 'BTF preflight') !== 13 || !fflush($file) || !fsync($file)) {
        throw new PrivateFileException('Private volume sync or lock probe failed.');
      }
      $other = @fopen($source, 'rb');
      if ($other === FALSE || flock($other, LOCK_EX | LOCK_NB, $blocked) || !$blocked) {
        throw new PrivateFileException('Private volume does not provide exclusive locks.');
      }
      if (!@link($source, $target) || @link($source, $target)) {
        throw new PrivateFileException('Private volume does not provide atomic no-replace.');
      }
      // Move the link to a different inode before testing replacement.
      if (!@unlink($target)) {
        throw new PrivateFileException('Private volume probe cleanup failed.');
      }
      $destination = @fopen($target, 'xb');
      if ($destination === FALSE || !fclose($destination) || !@rename($source, $target) || @file_get_contents($target) !== 'BTF preflight') {
        throw new PrivateFileException('Private volume does not provide atomic replacement.');
      }
    }
    finally {
      if (is_resource($other)) {
        fclose($other);
      }
      $closed = fclose($file);
      $clean = TRUE;
      foreach ([$source, $target] as $path) {
        if (file_exists($path) && !@unlink($path)) {
          $clean = FALSE;
        }
      }
      if (!$closed || !$clean) {
        throw new PrivateFileException('Private volume probe cleanup failed.');
      }
    }
  }

}
