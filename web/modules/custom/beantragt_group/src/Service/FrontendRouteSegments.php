<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

/**
 * Frontend reservations from scripts/sync-frontend-route-segments.mjs.
 */
final class FrontendRouteSegments {

  /**
   * Static top-level segments reserved by the UI router.
   */
  public const VALUES = [
    '@vite',
    '__nuxt',
    '__vite_ping',
    '_nuxt',
    '_nuxt_icon',
    'accessibility',
    'admin',
    'api',
    'auth',
    'barrierefreiheit',
    'confirm',
    'datenschutz',
    'demo',
    'demo-access',
    'easy-language',
    'form',
    'gebaerdensprache',
    'impressum',
    'legal-notice',
    'leichte-sprache',
    'maintenance',
    'meine-antraege',
    'meine-daten',
    'pages',
    'privacy',
    'sign-language',
    'start',
    'status',
    'workspace',
  ];

}
