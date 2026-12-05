<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

use Drupal\Core\Field\FieldItemInterface;
use Drupal\file\ComputedFileUrl;
use Drupal\file\FileInterface;

/**
 * Suppresses generated private URLs in generic entity representations.
 */
final class PrivateFileUrl extends ComputedFileUrl {

  /**
   * {@inheritdoc}
   */
  public function getValue() {
    $item = $this->getParent();
    $entity = $item instanceof FieldItemInterface ? $item->getEntity() : NULL;
    if ($entity instanceof FileInterface && Paths::protected($entity->getFileUri())) {
      return NULL;
    }
    return parent::getValue();
  }

}
