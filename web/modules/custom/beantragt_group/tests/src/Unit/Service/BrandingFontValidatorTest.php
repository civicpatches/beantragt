<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_group\Unit\Service;

use Drupal\beantragt_group\Service\BrandingFontValidator;
use Drupal\beantragt_group\Service\JurisdictionConfigBlobValidator;
use Drupal\beantragt_group\Service\JurisdictionConfigValidator;
use Drupal\Component\Utility\EmailValidator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests accepted font files, assignment metadata and favicon Data URLs.
 */
#[Group('beantragt_group')]
#[CoversClass(BrandingFontValidator::class)]
#[CoversClass(JurisdictionConfigBlobValidator::class)]
#[CoversClass(JurisdictionConfigValidator::class)]
final class BrandingFontValidatorTest extends UnitTestCase {

  /**
   * Tests WOFF2 extension, signature and inclusive size limit.
   */
  public function testFileRules(): void {
    $maximum = 'wOF2' . str_repeat('a', BrandingFontValidator::MAX_BYTES - 4);
    self::assertNull(BrandingFontValidator::fileError('font.WOFF2', $maximum));
    self::assertSame('tooLarge', BrandingFontValidator::fileError('font.woff2', $maximum . 'b'));
    self::assertSame('invalidType', BrandingFontValidator::fileError('font.woff', $maximum));
    self::assertSame('invalidType', BrandingFontValidator::fileError('font.woff2.svg', $maximum));
    self::assertSame('invalidHeader', BrandingFontValidator::fileError('font.woff2', 'wOFF'));
    self::assertSame('invalidHeader', BrandingFontValidator::fileError('font.woff2', 'wOF'));
  }

  /**
   * Keeps a safe basename and extension within the character limit.
   */
  public function testOriginalName(): void {
    self::assertSame('Example Sans.WOFF2', BrandingFontValidator::originalName("C:\\folder\\<Example>\n Sans\u{202E}.WOFF2"));
    self::assertSame('font.woff2', BrandingFontValidator::originalName('.woff2'));
    $name = str_repeat('ä', 249) . '.woff2';
    self::assertSame($name, BrandingFontValidator::originalName(str_repeat('ä', 260) . '.woff2'));
    self::assertSame($name, BrandingFontValidator::originalName($name));
  }

  /**
   * Tests assignment shape, role limits and unique style/weight tuples.
   */
  #[DataProvider('assignments')]
  public function testAssignmentRules(mixed $fonts, ?string $error): void {
    self::assertSame($error, BrandingFontValidator::assignmentError($fonts));
  }

  /**
   * Covers permissible assignments and malformed alternatives.
   */
  public static function assignments(): array {
    $hash = hash('sha256', 'wOF2fixture');
    $face = ['weight' => 100, 'style' => 'normal', 'hash' => $hash];
    $four = [
      $face,
      ['style' => 'italic'] + $face,
      ['weight' => 900] + $face,
      ['weight' => 900, 'style' => 'italic'] + $face,
    ];
    $entry = ['family' => str_repeat('A', 64), 'faces' => $four];

    return [
      'two families and four faces each' => [['heading' => $entry, 'body' => $entry], NULL],
      'no assignments' => [[], NULL],
      'third family' => [['heading' => $entry, 'body' => $entry, 'other' => $entry], 'invalidRole'],
      'no faces' => [['body' => ['faces' => []] + $entry], 'faceCount'],
      'fifth face' => [['body' => ['faces' => [...$four, ['weight' => 700] + $face]] + $entry], 'faceCount'],
      'duplicate slot' => [['body' => ['faces' => [$face, $face]] + $entry], 'duplicateFace'],
      'injected family' => [['body' => ['family' => "A\n"] + $entry], 'invalidFamily'],
      'overlong family' => [['body' => ['family' => str_repeat('A', 65)] + $entry], 'invalidFamily'],
      'empty family' => [['body' => ['family' => ''] + $entry], 'invalidFamily'],
      'space-only family' => [['body' => ['family' => ' '] + $entry], 'invalidFamily'],
      'leading space in family' => [['body' => ['family' => ' Example'] + $entry], 'invalidFamily'],
      'trailing space in family' => [['body' => ['family' => 'Example '] + $entry], 'invalidFamily'],
      'single-character family' => [['body' => ['family' => 'A'] + $entry], NULL],
      'invalid family punctuation' => [['body' => ['family' => 'Example-Sans'] + $entry], 'invalidFamily'],
      'below minimum' => [['body' => ['faces' => [['weight' => 0] + $face]] + $entry], 'invalidWeight'],
      'above maximum' => [['body' => ['faces' => [['weight' => 1000] + $face]] + $entry], 'invalidWeight'],
      'wrong increment' => [['body' => ['faces' => [['weight' => 450] + $face]] + $entry], 'invalidWeight'],
      'weight string in JSON' => [['body' => ['faces' => [['weight' => '400'] + $face]] + $entry], 'invalidWeight'],
      'invalid style' => [['body' => ['faces' => [['style' => 'oblique'] + $face]] + $entry], 'invalidStyle'],
      'invalid hash' => [
        ['body' => ['faces' => [['hash' => str_repeat('a', 16)] + $face]] + $entry],
        'invalidAssignment',
      ],
      'injected source' => [['body' => ['faces' => [['url' => '/uploaded.svg'] + $face]] + $entry], 'invalidAssignment'],
    ];
  }

  /**
   * Tests favicon formats and the persisted theme key allowlist.
   */
  public function testFaviconAndBlobValidation(): void {
    $values = new JurisdictionConfigValidator(new EmailValidator());
    $blob = new JurisdictionConfigBlobValidator($values);
    $png = "\x89PNG\r\n\x1A\n";
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0"/></svg>';
    $maximum = $png . str_repeat('a', 100 * 1024 - strlen($png));
    $dataUrl = static fn(string $type, string $data): string => 'data:image/' . $type . ';base64,' . base64_encode($data);
    self::assertNull($values->validateFaviconDataUrl(''));
    self::assertNull($values->validateFaviconDataUrl($dataUrl('png', $maximum)));
    self::assertNull($values->validateFaviconDataUrl($dataUrl('svg+xml', $svg)));

    foreach ([
      $dataUrl('png', $maximum . 'x'),
      $dataUrl('png', 'wrong signature'),
      $dataUrl('x-icon', $png),
      $dataUrl('jpeg', "\xFF\xD8\xFF"),
      $dataUrl('svg+xml', '<svg><script>alert(1)</script></svg>'),
      $dataUrl('svg+xml', '<svg onload="alert(1)"/>'),
      $dataUrl('svg+xml', '<svg><use href="https://example.test/shape.svg"/></svg>'),
      'data:image/png;base64,%%%',
    ] as $invalid) {
      self::assertNotNull($values->validateFaviconDataUrl($invalid));
    }

    $theme = [
      'faviconDataUrl' => $dataUrl('svg+xml', $svg),
      'fonts' => [
        'heading' => [
          'family' => 'Example Serif',
          'faces' => [['weight' => 400, 'style' => 'italic', 'hash' => hash('sha256', 'wOF2fixture')]],
        ],
      ],
    ];
    self::assertSame([], $blob->validateRaw(json_encode(['theme' => $theme], JSON_THROW_ON_ERROR)));
    $invalidTheme = [
      'faviconDataUrl' => $dataUrl('x-icon', $png),
      'fonts' => ['arbitrary' => 'FONT'],
      'fontCss' => 'unknown key',
    ];
    self::assertCount(3, $blob->validateRaw(json_encode(['theme' => $invalidTheme], JSON_THROW_ON_ERROR)));
  }

}
