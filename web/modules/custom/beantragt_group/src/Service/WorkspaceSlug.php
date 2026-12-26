<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

/**
 * Checks organisation slugs against frontend route names.
 */
final class WorkspaceSlug {

  /**
   * Additional names historically reserved by the backend.
   */
  private const RESERVED = [
    'dashboard',
    'documents',
    'forms',
    'login',
    'logout',
    'schema',
    'schemas',
    'tenant-reserved',
  ];

  /**
   * Checks whether a slug collides with a frontend address.
   */
  public static function isReserved(string $slug, string $single_jurisdiction): bool {
    return $slug === $single_jurisdiction
      || in_array($slug, FrontendRouteSegments::VALUES, TRUE)
      || in_array($slug, self::RESERVED, TRUE);
  }

}
