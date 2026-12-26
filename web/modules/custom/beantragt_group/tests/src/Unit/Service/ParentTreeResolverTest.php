<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_group\Unit\Service;

use Drupal\beantragt_group\Service\ParentTreeResolver;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Select;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the generic ParentTreeResolver service.
 */
#[Group('beantragt_group')]
#[CoversMethod(ParentTreeResolver::class, 'getRootId')]
#[CoversMethod(ParentTreeResolver::class, 'getAllRootIds')]
#[CoversMethod(ParentTreeResolver::class, 'getDescendantIds')]
final class ParentTreeResolverTest extends UnitTestCase {

  /**
   * The mocked entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $entityTypeManager;

  /**
   * The mocked group storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $groupStorage;

  /**
   * The mocked database connection.
   *
   * @var \Drupal\Core\Database\Connection|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $database;

  /**
   * The mocked logger.
   *
   * @var \Psr\Log\LoggerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->groupStorage = $this->createMock(EntityStorageInterface::class);
    $this->database = $this->createMock(Connection::class);
    $this->logger = $this->createMock(LoggerInterface::class);

    $this->entityTypeManager->method('getStorage')
      ->with('group')
      ->willReturn($this->groupStorage);
  }

  /**
   * Creates the resolver under test.
   *
   * @param string $rootFailMode
   *   The root fail mode.
   * @param bool $warnMissingGroups
   *   TRUE to log missing input groups.
   *
   * @return \Drupal\beantragt_group\Service\ParentTreeResolver
   *   The resolver under test.
   */
  protected function createResolver(
    string $rootFailMode = ParentTreeResolver::ROOT_FAIL_CLOSED,
    bool $warnMissingGroups = TRUE,
  ): ParentTreeResolver {
    return new ParentTreeResolver(
      $this->entityTypeManager,
      $this->database,
      $this->logger,
      'field_parent_custom',
      static fn(mixed $group): bool => TRUE,
      'custom',
      $rootFailMode,
      $warnMissingGroups,
    );
  }

  /**
   * Legacy mode returns the supplied ID when the group is missing.
   */
  public function testLegacySelfFailModeReturnsInputForMissingGroup(): void {
    $this->groupStorage->method('load')
      ->with(99)
      ->willReturn(NULL);
    $this->logger->expects($this->never())
      ->method('warning');

    $resolver = $this->createResolver(
      ParentTreeResolver::ROOT_FAIL_LEGACY_SELF,
      FALSE,
    );

    $this->assertSame(99, $resolver->getRootId(
      99,
      'resolve root custom',
      'resolve parent custom',
    ));
  }

  /**
   * Root lookup uses the parent table derived from the field name.
   */
  public function testAllRootIdsUsesDerivedParentTable(): void {
    $seenTables = [];

    $subSelect = $this->createMock(Select::class);
    $subSelect->method('fields')->willReturnSelf();
    $subSelect->method('where')->willReturnSelf();
    $subSelect->method('condition')->willReturnSelf();

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn(['3', '7']);

    $select = $this->createMock(Select::class);
    $select->expects($this->once())->method('distinct')->willReturnSelf();
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('notExists')->willReturnSelf();
    $select->method('orderBy')->willReturnSelf();
    $select->method('execute')->willReturn($statement);

    $this->database->method('select')
      ->willReturnCallback(function (string $table, string $alias) use ($select, $subSelect, &$seenTables): Select {
        $seenTables[] = [$table, $alias];
        return $table === 'groups_field_data' ? $select : $subSelect;
      });

    $this->assertSame([3, 7], $this->createResolver()->getAllRootIds('custom'));
    $this->assertSame([
      ['groups_field_data', 'g'],
      ['group__field_parent_custom', 'p'],
    ], $seenTables);
  }

  /**
   * Repeated lookups reuse the child IDs for each parent.
   */
  public function testChildIdsAreMemoizedPerParent(): void {
    $root = new \stdClass();
    $this->groupStorage->method('load')
      ->with(10)
      ->willReturn($root);

    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchCol')->willReturn([]);
    $select = $this->createMock(Select::class);
    $select->method('fields')->willReturnSelf();
    $select->method('condition')->willReturnSelf();
    $select->method('execute')->willReturn($statement);
    $this->database->expects($this->once())
      ->method('select')
      ->with('group__field_parent_custom', 'p')
      ->willReturn($select);

    $resolver = $this->createResolver();
    $this->assertSame([10], $resolver->getDescendantIds(10, 'root', 'child'));
    $this->assertSame([10], $resolver->getDescendantIds(10, 'root', 'child'));
  }

}
