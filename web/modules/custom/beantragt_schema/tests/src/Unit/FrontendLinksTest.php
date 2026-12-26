<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_schema\Unit;

use Drupal\beantragt_schema\Service\FrontendLinks;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests public paths and mail links for both address modes.
 */
#[CoversClass(FrontendLinks::class)]
#[Group('beantragt_schema')]
final class FrontendLinksTest extends UnitTestCase {

  /**
   * Keeps public workspace paths independent of their canonical IDs.
   */
  public function testFrontendLinks(): void {
    $links = new FrontendLinks('');
    self::assertSame('/region/office/form/abc', $links->formPath('abc', 'region', 'office'));
    self::assertSame('/region', $links->workspacePath('region'));
    self::assertSame('/form/abc', $links->formPath('abc', NULL, 'office'));

    $links = new FrontendLinks('region');
    self::assertSame('/', $links->workspacePath('region'));
    self::assertSame('/office', $links->workspacePath('region', 'office'));
    self::assertSame('/form/abc', $links->formPath('abc', 'region'));
    self::assertSame('/other/office/form/abc', $links->formPath('abc', 'other', 'office'));
    self::assertSame('/tenant-reserved', $links->workspacePath('tenant-reserved'));
    $status = $links->formPath('abc', 'region', 'office', 'token');
    self::assertSame('https://portal.example.org/office/form/abc/status/token', $links->absoluteUrl('https://portal.example.org/', $status));
    self::assertNull($links->absoluteUrl('', $status));
  }

}
