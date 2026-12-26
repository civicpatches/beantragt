<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Functional;

use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\Core\Installer\InstallerKernel;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module installation phase used by self-host and public demo.
 */
#[Group('beantragt_private_files')]
#[RunTestsInSeparateProcesses]
final class PrivateFileFreshInstallTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $profile = 'standard';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Installs the product module and its dependencies after site installation.
   */
  public function testPostSiteInstallModuleBatchKeepsStrictMode(): void {
    self::assertFalse(InstallerKernel::installationAttempted());
    self::assertFalse($this->container->get('database')->schema()->tableExists('application'));

    // Like a separate pm:enable invocation, use Drupal's module installer
    // with beantragt_application and its not-yet-installed dependencies.
    self::assertTrue($this->container->get('module_installer')->install(['beantragt_application']));

    self::assertTrue(\Drupal::database()->schema()->tableExists('application'));
    self::assertFalse(\Drupal::state()->get(PrivateFileStore::LEGACY_STATE));
    self::assertSame(PrivateFileStore::keyVerifier(), \Drupal::state()->get(PrivateFileStore::KEY_CHECK_STATE));
  }

}
