<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Commands;

use Drupal\beantragt_group\Service\BrandingFontValidator;
use Drupal\beantragt_group\Service\JurisdictionFontStorage;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\group\Entity\GroupInterface;
use Drush\Commands\DrushCommands;

/**
 * Seeds a font face for an existing jurisdiction.
 */
final class JurisdictionFontCommands extends DrushCommands {

  public function __construct(
    private readonly JurisdictionFontStorage $fontStorage,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Validates, stores and assigns one WOFF2 file from a seed package.
   *
   * @param string $slug
   *   The jurisdiction slug, including unpublished jurisdictions.
   * @param string $role
   *   The typography role: heading or body.
   * @param string $family
   *   The name of the font family.
   * @param string $weight
   *   The font weight from 100 to 900 in steps of 100.
   * @param string $style
   *   The font style: normal or italic.
   * @param string $path
   *   The path to a local WOFF2 file.
   *
   * @command beantragt:branding:font
   * @usage drush beantragt:branding:font example heading 'Example Sans' 400 normal /seed/heading.woff2
   *   Assigns the regular heading font from a seed package.
   */
  public function assign(string $slug, string $role, string $family, string $weight, string $style, string $path): int {
    try {
      $groups = $this->entityTypeManager->getStorage('group')->loadByProperties([
        'type' => 'jur',
        'field_slug' => $slug,
      ]);
      $group = reset($groups);
      if (count($groups) !== 1 || !$group instanceof GroupInterface) {
        throw new \InvalidArgumentException('notFound');
      }
      $parsedWeight = BrandingFontValidator::parseWeight($weight);
      if ($parsedWeight === NULL) {
        throw new \InvalidArgumentException('invalidWeight');
      }
      $localPath = realpath($path);
      $bytes = $localPath !== FALSE && is_file($localPath)
        ? @file_get_contents($localPath, FALSE, NULL, 0, BrandingFontValidator::MAX_BYTES + 1)
        : FALSE;
      if ($bytes === FALSE) {
        throw new \InvalidArgumentException('uploadFailed');
      }
      $this->fontStorage->assign($group, basename($path), $bytes, $role, $family, $parsedWeight, $style);
    }
    catch (\InvalidArgumentException $exception) {
      $this->logger()?->error(BrandingFontValidator::errorKey($exception->getMessage()));
      return self::EXIT_FAILURE;
    }
    $this->logger()?->notice('Jurisdiction font assigned.');
    return self::EXIT_SUCCESS;
  }

}
