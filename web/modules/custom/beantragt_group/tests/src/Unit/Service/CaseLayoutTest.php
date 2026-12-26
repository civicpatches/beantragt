<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_group\Unit\Service;

use Drupal\beantragt_group\Service\CaseLayout;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the complete, portable case layout and internal route contracts.
 */
#[CoversClass(CaseLayout::class)]
#[Group('beantragt_group')]
final class CaseLayoutTest extends UnitTestCase {

  /**
   * Complete layouts include optional pro sections even in an open build.
   */
  public function testStrictCompletePartition(): void {
    $layout = ['version' => 1, 'left' => CaseLayout::SECTIONS, 'right' => []];
    $this->assertTrue(CaseLayout::valid($layout));
    $moved = $layout;
    $moved['right'][] = array_shift($moved['left']);
    $this->assertTrue(CaseLayout::valid($moved));
    foreach ([
      NULL,
      [],
      $layout + ['extra' => TRUE],
      array_replace($layout, ['version' => '1']),
      array_replace($layout, ['version' => 2]),
      array_replace($layout, ['left' => array_slice(CaseLayout::SECTIONS, 1)]),
      array_replace($layout, ['right' => ['attachments']]),
      array_replace($layout, ['left' => ['data', ...array_slice(CaseLayout::SECTIONS, 1)]]),
      array_replace($layout, ['left' => ['unknown', ...array_slice(CaseLayout::SECTIONS, 1)]]),
      array_replace($layout, ['left' => [FALSE, ...array_slice(CaseLayout::SECTIONS, 1)]]),
      array_replace($layout, ['left' => ['key' => 'attachments', ...array_slice(CaseLayout::SECTIONS, 1)]]),
    ] as $invalid) {
      $this->assertFalse(CaseLayout::valid($invalid));
    }
  }

  /**
   * Legacy 12-section layouts remain valid and normalize by inserting agent.
   */
  public function testLegacyLayoutNormalizationInsertsAgentAfterAttachments(): void {
    $legacy_sections = array_values(array_filter(
      CaseLayout::SECTIONS,
      static fn(string $section): bool => $section !== 'agent',
    ));
    $this->assertCount(12, $legacy_sections);
    $this->assertCount(13, CaseLayout::SECTIONS);

    $left_legacy = ['version' => 1, 'left' => $legacy_sections, 'right' => []];
    $this->assertTrue(CaseLayout::valid($left_legacy));
    $normalized_left = CaseLayout::normalize($left_legacy);
    $this->assertSame(
      array_search('attachments', $normalized_left['left'], TRUE) + 1,
      array_search('agent', $normalized_left['left'], TRUE),
    );
    $this->assertSame([], $normalized_left['right']);

    $right_legacy = [
      'version' => 1,
      'left' => array_values(array_filter($legacy_sections, static fn(string $s): bool => $s !== 'attachments')),
      'right' => ['attachments'],
    ];
    $this->assertTrue(CaseLayout::valid($right_legacy));
    $normalized_right = CaseLayout::normalize($right_legacy);
    $this->assertSame(['attachments', 'agent'], $normalized_right['right']);

    // Missing any other section remains invalid.
    $missing_data = array_values(array_filter(
      CaseLayout::SECTIONS,
      static fn(string $section): bool => $section !== 'data',
    ));
    $this->assertFalse(CaseLayout::valid(['version' => 1, 'left' => $missing_data, 'right' => []]));
  }

  /**
   * Native jurisdiction editing shares the same staff settings validator.
   */
  public function testWorkspaceStorageValidation(): void {
    $validator = new CaseLayout();
    $layout = ['version' => 1, 'left' => CaseLayout::SECTIONS, 'right' => []];
    $this->assertSame('staffForms', $validator->sectionName());
    $this->assertSame([], $validator->validateSection(['caseLayouts' => [12 => $layout]]));
    $this->assertSame([], $validator->validateSection(['caseLayouts' => []]));
    $this->assertSame([], $validator->validateSection(['eventRailMode' => 'dynamic']));
    $this->assertSame([], $validator->validateSection(['caseLayouts' => [], 'eventRailMode' => 'off']));
    foreach ([
      [],
      ['eventRailMode' => NULL],
      ['eventRailMode' => 'other'],
      ['unknown' => []],
      ['caseLayouts' => ['bad' => $layout]],
      ['caseLayouts' => [12 => []]],
    ] as $invalid) {
      $this->assertNotEmpty($validator->validateSection($invalid));
    }
  }

  /**
   * Both mutation paths use session authentication and Drupal's CSRF gate.
   */
  public function testInternalRoutesRequireCookiesAndCsrf(): void {
    $routes = Yaml::parseFile(__DIR__ . '/../../../../beantragt_group.routing.yml');
    foreach (['case_layout_get', 'case_layout_patch', 'case_layout_workspace_patch'] as $id) {
      $route = $routes['beantragt_group.' . $id];
      $this->assertSame(['cookie'], $route['options']['_auth']);
      $this->assertSame('TRUE', $route['requirements']['_user_is_logged_in']);
      $this->assertTrue($route['options']['no_cache']);
      if ($route['methods'] === ['PATCH']) {
        $this->assertSame('TRUE', $route['requirements']['_csrf_request_header_token']);
      }
    }
  }

}
