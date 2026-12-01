<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Unit\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\TenantScopedEntityQuery;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests staff case binding before any controller reads the case.
 */
#[CoversClass(StaffApplicationAccess::class)]
#[Group('beantragt_application')]
final class StaffApplicationAccessTest extends UnitTestCase {

  private const VISIBLE_UUID = '10000000-0000-4000-8000-000000000001';
  private const OUTSIDE_UUID = '10000000-0000-4000-8000-000000000002';
  private const UNKNOWN_UUID = '10000000-0000-4000-8000-000000000003';

  /**
   * Tests selection, scoped lookup and the case's own access check.
   */
  #[DataProvider('accessCases')]
  public function testBindApplication(string $uuid, bool $workspace_allowed, array $access, string $operation, ?int $status, ?string $code): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(21);
    $account->method('getRoles')->willReturn(['authenticated', 'case_worker']);
    $account->method('hasPermission')->willReturnCallback(
      static fn(string $permission): bool => $permission === 'view published application entities'
        || ($permission === 'bypass beantragt group scope' && $workspace_allowed),
    );

    $jurisdiction = $this->createMock(GroupInterface::class);
    $jurisdiction->method('id')->willReturn(3);
    $organisation = $this->createMock(GroupInterface::class);
    $groups = $this->createMock(EntityStorageInterface::class);
    $groups->method('getQuery')->willReturn($this->groupQuery(3), $this->groupQuery(4));
    $groups->method('load')->willReturnMap([[3, $jurisdiction], [4, $organisation]]);

    $application = $this->createMock(ApplicationInterface::class);
    $visible = $workspace_allowed && $uuid === self::VISIBLE_UUID;
    $application->expects($this->exactly(count($access)))->method('access')
      ->with($this->callback(static fn(string $op): bool => array_key_exists($op, $access)), $account)
      ->willReturnCallback(static fn(string $op): bool => $access[$op]);
    $applications = $this->createMock(EntityStorageInterface::class);
    $applications->expects($visible ? $this->once() : $this->never())->method('load')->with(10)->willReturn($application);

    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([['group', $groups], ['application', $applications]]);

    // Model two cases in different offices. Only the query that applies the
    // selected workspace can hide the second case.
    $ids_by_uuid = [self::VISIBLE_UUID => 10, self::OUTSIDE_UUID => 20];
    $selected_office_ids = [10];
    $query = $this->createMock(QueryInterface::class);
    $query->expects($workspace_allowed ? $this->once() : $this->never())->method('condition')
      ->with('uuid', $uuid)->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn(array_intersect(
      isset($ids_by_uuid[$uuid]) ? [$ids_by_uuid[$uuid]] : [],
      $selected_office_ids,
    ));
    $scoping = $this->createMock(TenantScopedEntityQuery::class);
    $scoping->expects($workspace_allowed ? $this->once() : $this->never())->method('getQuery')
      ->with('application', $account)->willReturn($query);
    $scoping->expects($workspace_allowed ? $this->once() : $this->never())->method('applyWorkspaceScope')
      ->with($query, 'application', $jurisdiction, $organisation);

    $access = new StaffApplicationAccess($manager, $account, $scoping);
    $result = $access->bindApplication(new Request(['jurisdiction' => 'stadt', 'organisation' => 'amt']), $uuid, $operation);
    if ($status !== NULL) {
      $this->assertSame($status, $result->getStatusCode());
      $this->assertSame($code, json_decode($result->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error']['code']);
    }
    else {
      $this->assertSame([
        'scope' => ['jurisdiction' => $jurisdiction, 'organisation' => $organisation],
        'application' => $application,
      ], $result);
    }
  }

  /**
   * Provides cases in and out of the selected workspace.
   */
  public static function accessCases(): array {
    return [
      'allowed' => [self::VISIBLE_UUID, TRUE, ['view' => TRUE], 'view', NULL, NULL],
      'forbidden workspace' => [self::VISIBLE_UUID, FALSE, [], 'view', 403, 'workspace.forbidden'],
      'outside workspace' => [self::OUTSIDE_UUID, TRUE, [], 'view', 404, 'application.not_found'],
      'unknown case' => [self::UNKNOWN_UUID, TRUE, [], 'view', 404, 'application.not_found'],
      'case hidden' => [self::VISIBLE_UUID, TRUE, ['view' => FALSE], 'update', 404, 'application.not_found'],
      'case operation denied' => [
        self::VISIBLE_UUID,
        TRUE,
        ['view' => TRUE, 'update' => FALSE],
        'update',
        403,
        'application.forbidden',
      ],
    ];
  }

  /**
   * Rejects non-string workspace parameters before querying entity storage.
   */
  #[DataProvider('invalidWorkspaceParameters')]
  public function testInvalidWorkspaceParameter(string $query): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(21);
    $account->method('getRoles')->willReturn(['authenticated', 'case_worker']);
    $account->method('hasPermission')->with('administer application entities')->willReturn(TRUE);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->expects($this->never())->method('getStorage');
    $access = new StaffApplicationAccess($manager, $account, $this->createMock(TenantScopedEntityQuery::class));

    $response = $access->resolveWorkspace(Request::create('/?' . $query));

    $this->assertInstanceOf(JsonResponse::class, $response);
    $this->assertSame(400, $response->getStatusCode());
    $payload = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('request.invalid', $payload['error']['code']);
    $this->assertSame(['apiVersion' => '1.0'], $payload['meta']);
  }

  /**
   * Provides array-valued workspace parameters as parsed from the URL.
   */
  public static function invalidWorkspaceParameters(): array {
    return [
      'jurisdiction' => ['jurisdiction[]=stadt&organisation=amt'],
      'organisation' => ['jurisdiction=stadt&organisation[]=amt'],
      'organization alias' => ['jurisdiction=stadt&organization[]=amt'],
      'org alias' => ['jurisdiction=stadt&org[]=amt'],
    ];
  }

  /**
   * Creates a slug query for one group.
   */
  private function groupQuery(int $id): QueryInterface {
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn([$id]);
    return $query;
  }

}
