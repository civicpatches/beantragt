<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Service\AttachmentScanService;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Shares a local private directory and valid PDF upload fixture.
 */
trait StaffMessageFilesTrait {

  use NativePrivateFilesTrait;

  private const MESSAGE_PDF = "%PDF-1.4\n%%EOF\n";

  /**
   * An isolated real directory for uploaded file fixtures.
   */
  private ?string $messageFileDirectory = NULL;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * Prepares attachment storage for tests that exercise the file routes.
   */
  private function prepareMessageFiles(): void {
    $this->installEntitySchema('file');
    $this->installEntitySchema('application_attachment');
    $this->installSchema('file', ['file_usage']);
    $directory = sys_get_temp_dir() . '/staff-message-files-' . $this->getDatabasePrefix();
    $this->assertTrue(mkdir($directory, 0700));
    $this->messageFileDirectory = $directory;
    $this->prepareNativePrivateFiles();
    $this->container->set('beantragt_application.attachment_scanner', new AttachmentScanService());
  }

  /**
   * Creates a request-ready file without relying on the virtual filesystem.
   */
  private function fixtureUpload(string $name = 'nachweis.pdf', string $bytes = self::MESSAGE_PDF): UploadedFile {
    $path = $this->messageFileDirectory . '/upload.pdf';
    $this->assertSame(strlen($bytes), file_put_contents($path, $bytes));
    return new UploadedFile($path, $name, 'application/pdf', test: TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->cleanNativePrivateFiles();
    if ($this->messageFileDirectory !== NULL) {
      $this->container->get('file_system')->deleteRecursive($this->messageFileDirectory);
    }
    parent::tearDown();
  }

}
