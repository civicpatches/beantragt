<?php

/**
 * @file
 * Post-update hooks for beantragt_application.
 */

declare(strict_types=1);

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_private_files\Volume;
use Drupal\Core\Utility\UpdateException;

/**
 * Activates private file protection and opens the legacy-read transition once.
 */
function beantragt_application_post_update_enable_private_file_store(): string {
  $state = \Drupal::state();
  // The target module may not yet be installed on this site.
  $path = \Drupal::service('extension.list.module')->getPath('beantragt_private_files');
  \Drupal::service('class_loader')->addPsr4('Drupal\\beantragt_private_files\\', DRUPAL_ROOT . '/' . $path . '/src');
  try {
    $verifier = PrivateFileStore::keyVerifier();
    $expected = $state->get(PrivateFileStore::KEY_CHECK_STATE);
    $verified = _beantragt_application_verify_private_file_master();
    if ($expected !== NULL && (!is_string($expected) || !hash_equals($expected, $verifier))) {
      throw new \RuntimeException('Key mismatch.');
    }
  }
  catch (\Throwable) {
    throw new UpdateException('The established application encryption key is missing, invalid or mismatched.');
  }
  if (!$verified) {
    throw new UpdateException('No authenticated historical application key proof. Stop the upgrade and recover authentic encrypted application data and its matching key from established custody.');
  }
  try {
    Volume::requireBinding(Paths::root(), $state);
  }
  catch (PrivateFileException $e) {
    throw new UpdateException($e->getMessage());
  }
  $legacy = PrivateFileStore::LEGACY_STATE;
  if ($state->get($legacy) === NULL) {
    $state->set($legacy, TRUE);
  }
  if (!\Drupal::moduleHandler()->moduleExists('beantragt_private_files')) {
    \Drupal::service('module_installer')->install(['beantragt_private_files']);
  }
  \Drupal::service('beantragt_private_files.store')->key();
  if ($expected === NULL) {
    \Drupal::state()->set(PrivateFileStore::KEY_CHECK_STATE, $verifier);
  }
  return 'Private file protection is active. Verify and migrate the private volume in the closed maintenance window.';
}

/**
 * Authenticates a historical application envelope without exposing its value.
 */
function _beantragt_application_verify_private_file_master(): bool {
  $storage = \Drupal::entityTypeManager()->getStorage('application');
  $data_protection = \Drupal::service('beantragt_application.data_protection');
  $last = 0;
  do {
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('id', $last, '>')->condition('field_data', ApplicationDataProtectionService::ENCRYPTED_MARKER, 'CONTAINS')->sort('id')->range(0, 100)->execute();
    foreach ($storage->loadMultiple($ids) as $entity) {
      if (!$entity instanceof ApplicationInterface) {
        continue;
      }
      $data = json_decode((string) $entity->get('field_data')->value, TRUE);
      foreach (is_array($data) ? $data : [] as $value) {
        if ($data_protection->isEncryptedValue($value)) {
          $data_protection->revealData(['key_check' => $value]);
          return TRUE;
        }
      }
    }
    $storage->resetCache($ids);
    if ($ids) {
      $last = (int) end($ids);
    }
  } while (count($ids) === 100);
  return FALSE;
}
