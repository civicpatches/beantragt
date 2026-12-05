<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Core\Site\Settings;

/**
 * Verifies and maintains leased scratch space for native ZIP readers.
 */
final class Scratch {

  /**
   * Returns the verified Drupal scratch base.
   */
  public static function base(): string {
    $base = Settings::get('file_temp_path', sys_get_temp_dir());
    if (!is_string($base) || !str_starts_with($base, '/') || realpath($base) !== $base) {
      throw new PrivateFileException('Drupal scratch must resolve to a local RAM directory.');
    }
    self::requireRam($base);
    return $base;
  }

  /**
   * Verifies the configured Drupal and PHP temporary directories.
   */
  public static function verifyRuntime(): void {
    $paths = [self::base(), sys_get_temp_dir()];
    foreach (['upload_tmp_dir', 'sys_temp_dir'] as $setting) {
      $paths[] = ini_get($setting) ?: sys_get_temp_dir();
    }
    foreach (array_unique($paths) as $path) {
      if (!is_dir($path) || !is_writable($path) || realpath($path) !== $path) {
        throw new PrivateFileException('Private scratch is not a writable native directory.');
      }
      self::requireRam($path);
    }
  }

  /**
   * Requires RAM backing on Linux, using the deepest effective mount.
   */
  public static function requireRam(string $path): void {
    $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
    $best = '';
    $type = '';
    foreach ($mounts ?: [] as $mount) {
      [$left, $right] = explode(' - ', $mount, 2);
      $point = stripcslashes(explode(' ', $left)[4]);
      if (($path === $point || str_starts_with($path, rtrim($point, '/') . '/')) && strlen($point) >= strlen($best)) {
        $best = $point;
        $type = explode(' ', $right, 2)[0];
      }
    }
    if (!in_array($type, ['tmpfs', 'ramfs'], TRUE)) {
      throw new PrivateFileException('Private file scratch is not backed by a verified RAM mount.');
    }
  }

  /**
   * Returns a restricted child directory on the same RAM mount.
   */
  public static function directory(bool $create = TRUE): string {
    $path = self::base() . '/beantragt-private-files';
    if ($create || file_exists($path) || is_link($path)) {
      Paths::directory($path, $create, TRUE);
      self::requireRam($path);
    }
    return $path;
  }

  /**
   * Counts or removes recognizable inactive scratch files after one hour.
   */
  public static function recover(int $now, bool $remove): int {
    $directory = self::directory(FALSE);
    if (!is_dir($directory)) {
      return 0;
    }
    $count = 0;
    foreach (new \FilesystemIterator($directory) as $entry) {
      if (!preg_match('/^btf-[a-f0-9]{32}$/D', $entry->getFilename())) {
        continue;
      }
      $path = $entry->getPathname();
      $stat = Paths::statFile($path);
      if ($stat['mtime'] >= $now - 3600) {
        continue;
      }
      $lease = @fopen($path, 'rb');
      if ($lease === FALSE) {
        throw new PrivateFileException('Could not open an inactive scratch candidate.');
      }
      try {
        if (flock($lease, LOCK_EX | LOCK_NB)) {
          $current = Paths::statFile($path, TRUE);
          if ($current !== NULL && $stat['ino'] === $current['ino'] && $stat['dev'] === $current['dev']) {
            $count++;
            if ($remove && !@unlink($path)) {
              throw new PrivateFileException('Could not remove stale private scratch.');
            }
          }
        }
      }
      finally {
        fclose($lease);
      }
    }
    return $count;
  }

}
