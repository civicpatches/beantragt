<?php

declare(strict_types=1);

namespace Drupal\beantragt_schema\Service;

use Drupal\Core\Site\Settings;

/**
 * Builds frontend links while keeping workspace identifiers independent.
 */
final class FrontendLinks {

  public function __construct(private readonly ?string $singleJurisdiction = NULL) {}

  /**
   * Returns the runtime-only jurisdiction slug, or an empty string.
   */
  public function singleJurisdiction(): string {
    return $this->singleJurisdiction ?? (string) Settings::get('beantragt_single_jurisdiction', '');
  }

  /**
   * Builds the prefix for a page within a workspace.
   */
  public function workspacePrefix(?string $jurisdiction, ?string $organisation = NULL): string {
    if ($jurisdiction === NULL || $jurisdiction === '') {
      return '';
    }
    $prefix = $jurisdiction === $this->singleJurisdiction() ? '' : '/' . rawurlencode($jurisdiction);
    return $organisation !== NULL && $organisation !== '' ? $prefix . '/' . rawurlencode($organisation) : $prefix;
  }

  /**
   * Builds the standalone path of a workspace, including the root.
   */
  public function workspacePath(string $jurisdiction, ?string $organisation = NULL): string {
    return $this->workspacePrefix($jurisdiction, $organisation) ?: '/';
  }

  /**
   * Builds the path of a public form, optionally with its status token.
   */
  public function formPath(string $id, ?string $jurisdiction, ?string $organisation = NULL, ?string $status_token = NULL): string {
    $path = $this->workspacePrefix($jurisdiction, $organisation) . '/form/' . rawurlencode($id);
    return $status_token === NULL ? $path : $path . '/status/' . rawurlencode($status_token);
  }

  /**
   * Builds an absolute frontend URL when a valid HTTP(S) base is configured.
   */
  public function absoluteUrl(string $base, string $path): ?string {
    $base = trim($base);
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
      || !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)) {
      return NULL;
    }

    return rtrim($base, '/') . $path;
  }

}
