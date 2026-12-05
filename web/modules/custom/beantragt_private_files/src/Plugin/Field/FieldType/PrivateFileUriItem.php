<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files\Plugin\Field\FieldType;

use Drupal\beantragt_private_files\PrivateFileUrl;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\file\Plugin\Field\FieldType\FileUriItem;

/**
 * Supplies a scope-aware computed URL for the existing file_uri field type.
 */
final class PrivateFileUriItem extends FileUriItem {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties = parent::propertyDefinitions($field_definition);
    if ($properties['url'] instanceof DataDefinition) {
      $properties['url']->setClass(PrivateFileUrl::class);
    }
    return $properties;
  }

}
