<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Core\Site\Settings;

/**
 * Classifies private URIs and resolves a trusted, local directory tree.
 */
final class Paths {

  public const MIB = 1048576;

  public const ROOTS = [
    'application_attachments',
    'application_comments',
    'staff_message_attachments',
    'bulk',
    'external_responses',
    'docgen/cases',
  ];

  private const EXCLUDED = [
    'public_documents',
    'docgen/templates',
    'product-smoke/fixtures',
    // Self-host template handout with synthetic letterhead and no case data.
    'showcase',
  ];

  /**
   * Classifies complete private directory segments.
   */
  public static function scope(string $uri): ?string {
    foreach (array_merge(self::ROOTS, self::EXCLUDED) as $root) {
      if (str_starts_with($uri, 'private://' . $root . '/')) {
        return $root;
      }
    }
    return NULL;
  }

  /**
   * Determines whether the private URI is subject to encryption.
   */
  public static function protected(string $uri): bool {
    return in_array(self::scope($uri), self::ROOTS, TRUE);
  }

  /**
   * Returns the historical upper bound for the payload class.
   */
  public static function limit(string $uri): int {
    $scope = self::scope($uri);
    return match ($scope) {
      'bulk' => str_starts_with($uri, 'private://bulk/incoming/') ? 60 * self::MIB : 10 * self::MIB,
      'docgen/cases' => str_ends_with(strtolower($uri), '.docx') ? 5 * self::MIB : 20 * self::MIB,
      'external_responses' => 20 * self::MIB,
      default => 10 * self::MIB,
    };
  }

  /**
   * Resolves the local root without following any symlink.
   */
  public static function root(): string {
    $configured = Settings::get('file_private_path');
    if (!is_string($configured) || $configured === '') {
      throw new PrivateFileException('The local private root is not configured.');
    }
    if (!str_starts_with($configured, '/')) {
      $configured = DRUPAL_ROOT . '/' . $configured;
    }
    $path = '';
    foreach (explode('/', substr($configured, 1)) as $segment) {
      // A configured relative root may be a sibling of the web root.
      // Payload segments never get this treatment.
      if ($segment === '..' && $path !== '') {
        $path = rtrim(dirname($path), '/');
      }
      else {
        self::segment($segment);
        $path .= '/' . $segment;
        self::directory($path);
      }
    }
    if ($path === '') {
      throw new PrivateFileException('The filesystem root cannot be the site private directory.');
    }
    self::directory($path, trusted: TRUE);
    return $path;
  }

  /**
   * Checks for a native payload while allowing never-created directories.
   */
  public static function exists(string $uri): bool {
    try {
      return self::payload($uri, FALSE, TRUE) !== '';
    }
    catch (MissingPrivatePathException) {
      return FALSE;
    }
  }

  /**
   * Resolves a payload beneath the trusted root.
   */
  public static function payload(string $uri, bool $createParents = FALSE, bool $requireLeaf = FALSE): string {
    if (self::scope($uri) === NULL) {
      throw new PrivateFileException('Unclassified private payload.');
    }
    $parts = explode('/', substr($uri, strlen('private://')));
    foreach ($parts as $part) {
      self::segment($part);
      if (str_starts_with($part, '.btf-stage-')) {
        throw new PrivateFileException('Reserved private storage name.');
      }
    }
    $leaf = array_pop($parts);
    $path = self::root();
    foreach ($parts as $part) {
      $path .= '/' . $part;
      clearstatcache(TRUE, $path);
      if (!$createParents && @lstat($path) === FALSE) {
        throw new MissingPrivatePathException('Private payload directory is missing.');
      }
      self::directory($path, $createParents, TRUE);
    }
    $path .= '/' . $leaf;
    if (self::statFile($path, TRUE) === NULL && $requireLeaf) {
      throw new MissingPrivatePathException('Private payload is missing.');
    }
    return $path;
  }

  /**
   * Rejects aliases and invalid native path segments.
   */
  public static function segment(string $segment): void {
    if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, '\\') || preg_match('/[\x00-\x1f\x7f]/', $segment)) {
      throw new PrivateFileException('Invalid private storage path segment.');
    }
  }

  /**
   * Checks a directory with lstat before use.
   */
  public static function directory(string $path, bool $create = FALSE, bool $trusted = FALSE): void {
    clearstatcache(TRUE, $path);
    $stat = @lstat($path);
    if ($stat === FALSE && $create) {
      @mkdir($path, 0700);
      clearstatcache(TRUE, $path);
      $stat = @lstat($path);
    }
    if ($stat === FALSE || ($stat['mode'] & 0170000) !== 0040000
      || ($trusted && ($stat['mode'] & 0002) !== 0)
      || !is_readable($path) || !is_executable($path)) {
      throw new PrivateFileException('Unsafe or unreadable private directory.');
    }
  }

  /**
   * Checks a native leaf without following links.
   */
  public static function statFile(string $path, bool $allowMissing = FALSE): ?array {
    clearstatcache(TRUE, $path);
    $stat = @lstat($path);
    if ($stat === FALSE && $allowMissing) {
      return NULL;
    }
    if ($stat === FALSE || ($stat['mode'] & 0170000) !== 0100000) {
      throw new PrivateFileException('Missing or nonregular private payload.');
    }
    return $stat;
  }

}
