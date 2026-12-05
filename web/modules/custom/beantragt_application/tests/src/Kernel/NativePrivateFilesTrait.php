<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\Core\KeyValueStore\DatabaseStorage;

/**
 * Supplies an isolated native volume and an ephemeral key for file tests.
 */
trait NativePrivateFilesTrait {

  /**
   * The native private volume owned by this test.
   */
  private ?string $nativePrivateRoot = NULL;

  /**
   * Configures a real directory that supports atomic publication and fsync.
   */
  private function prepareNativePrivateFiles(): void {
    $this->nativePrivateRoot = realpath(sys_get_temp_dir()) . '/beantragt-private-files-' . $this->getDatabasePrefix();
    $this->assertTrue(mkdir($this->nativePrivateRoot, 0700));
    $this->setSetting('file_private_path', $this->nativePrivateRoot);
    // Kernel tests keep state in memory, but publication needs a SQL witness.
    $schema = $this->container->get('database')->schema();
    if (!$schema->tableExists('key_value')) {
      $schema->createTable('key_value', DatabaseStorage::schemaDefinition());
    }
    putenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY=base64:' . base64_encode(random_bytes(32)));
  }

  /**
   * Removes the isolated key and volume.
   */
  private function cleanNativePrivateFiles(): void {
    if ($this->nativePrivateRoot !== NULL) {
      $this->container->get('file_system')->deleteRecursive($this->nativePrivateRoot);
      putenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY');
    }
  }

}
