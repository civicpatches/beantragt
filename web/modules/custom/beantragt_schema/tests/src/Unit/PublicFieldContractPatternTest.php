<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_schema\Unit;

use Drupal\beantragt_schema\Service\PublicFieldContract;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how stored validation patterns compile and match.
 */
#[CoversClass(PublicFieldContract::class)]
#[Group('beantragt_schema')]
final class PublicFieldContractPatternTest extends UnitTestCase {

  /**
   * Matches like an unanchored delimiterless PCRE in UTF-8 mode.
   */
  #[DataProvider('matchCases')]
  public function testMatchValidationPattern(string $pattern, string $value, ?bool $expected): void {
    $this->assertSame($expected, PublicFieldContract::matchValidationPattern($pattern, $value));
  }

  /**
   * Pattern, value and expected result; NULL means the pattern cannot run.
   */
  public static function matchCases(): array {
    return [
      'escaped slash' => ['^\d{2}\/\d{2}$', '03/26', TRUE],
      'escaped slash, other separator' => ['^\d{2}\/\d{2}$', '03-26', FALSE],
      'unescaped slash' => ['^\d{2}/\d{2}$', '03/26', TRUE],
      'slash in a class' => ['^[/]$', '/', TRUE],
      'slash inside a literal quote' => ['^\Q/\E$', '/', TRUE],
      'escaped backslash before a slash' => ['^\\\\/$', '\\/', TRUE],
      'literal delimiter byte' => ["^a\x01b$", "a\x01b", TRUE],
      'anchored' => ['^[A-Z]{2}$', 'ABC', FALSE],
      'unanchored' => ['[0-9]', 'ab1', TRUE],
      'unicode word characters' => ['^\w+$', 'Jürgen', TRUE],
      'does not compile' => ['([a-z]', 'abc', NULL],
      'trailing backslash does not compile' => ['abc\\', 'abc', NULL],
      'match limit exhausted' => ['^(a+)+$', str_repeat('a', 40) . 'b', NULL],
    ];
  }

  /**
   * The compiled regex keeps the PCRE limits and the UTF-8 modifier.
   */
  public function testValidationRegexKeepsLimitsAndUtf8(): void {
    $this->assertSame(
      "\x01(*LIMIT_MATCH=10000)(*LIMIT_RECURSION=1000)^\\d{2}\\/\\d{2}$\x01u",
      PublicFieldContract::validationRegex('^\d{2}\/\d{2}$'),
    );
  }

}
