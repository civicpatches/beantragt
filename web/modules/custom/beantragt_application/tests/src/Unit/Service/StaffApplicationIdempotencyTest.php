<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Unit\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationIdempotency;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\StaffApplicationIdempotency;
use Drupal\beantragt_application\Service\StaffCreationResult;
use Drupal\beantragt_application\Service\TenantScopedEntityQuery;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests access, expiry and safe replay for staff creation requests.
 */
#[CoversClass(StaffApplicationIdempotency::class)]
#[CoversClass(StaffCreationResult::class)]
#[Group('beantragt_application')]
final class StaffApplicationIdempotencyTest extends UnitTestCase {

  private const KEY = '01000000-0000-4000-8000-000000000000';
  private const ROUTE = 'beantragt_application.staff.messages.create';
  private const APPLICATION = '10000000-0000-4000-8000-000000000001';
  private const OTHER_APPLICATION = '10000000-0000-4000-8000-000000000002';
  private const CREATED_ID = '20000000-0000-4000-8000-000000000001';
  private const STATUS_ID = '30000000-0000-4000-8000-000000000001';
  private const MESSAGE = 'Private staff message';

  /**
   * The simulated request time.
   */
  private int $now = 1781431200;

  /**
   * The account ID for the current request.
   */
  private int $accountId = 21;

  /**
   * Whether the account can currently view the case.
   */
  private bool $canView = TRUE;

  /**
   * Whether the account can currently update the case.
   */
  private bool $canUpdate = TRUE;

  /**
   * The number of resources created.
   */
  private int $creates = 0;

  /**
   * The records written to the expirable store.
   */
  private array $records = [];

  /**
   * The locks held by in-flight requests.
   */
  private array $locks = [];

  /**
   * The test request stack.
   */
  private RequestStack $requestStack;

  /**
   * The staff account for the active request.
   */
  private AccountInterface $account;

  /**
   * The service under test.
   */
  private StaffApplicationIdempotency $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->requestStack = new RequestStack();
    $this->account = $this->createMock(AccountInterface::class);
    $this->account->method('id')->willReturnCallback(fn(): int => $this->accountId);
    $this->account->method('getRoles')->willReturn(['authenticated', 'case_worker']);
    $this->account->method('hasPermission')->with('administer application entities')->willReturn(TRUE);

    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn([1]);
    $group = $this->createMock(GroupInterface::class);
    $groups = $this->createMock(EntityStorageInterface::class);
    $groups->method('getQuery')->willReturn($query);
    $groups->method('load')->willReturn($group);
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('access')->willReturnCallback(fn(string $operation): bool => match ($operation) {
      'view' => $this->canView,
      'update' => $this->canUpdate,
      default => FALSE,
    });
    $applications = $this->createMock(EntityStorageInterface::class);
    $applications->method('load')->willReturn($application);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([['group', $groups], ['application', $applications]]);
    $scoping = $this->createMock(TenantScopedEntityQuery::class);
    $scoping->method('getQuery')->willReturn($query);
    $access = new StaffApplicationAccess($manager, $this->account, $scoping);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn(): int => $this->now);
    $store = $this->createMock(KeyValueStoreExpirableInterface::class);
    $store->method('setWithExpire')->willReturnCallback(function (string $key, array $record, int $ttl) use ($time): void {
      $this->assertStringNotContainsString(self::MESSAGE, serialize($record));
      $this->records[$key] = ['value' => $record, 'expires' => $time->getRequestTime() + $ttl];
    });
    $store->method('get')->willReturnCallback(function (string $key) use ($time): ?array {
      $record = $this->records[$key] ?? NULL;
      return $record !== NULL && $record['expires'] > $time->getRequestTime() ? $record['value'] : NULL;
    });
    $store->method('delete')->willReturnCallback(function (string $key): void {
      unset($this->records[$key]);
    });
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(function (string $name): bool {
      if (isset($this->locks[$name])) {
        return FALSE;
      }
      $this->locks[$name] = TRUE;
      return TRUE;
    });
    $lock->method('release')->willReturnCallback(function (string $name): void {
      unset($this->locks[$name]);
    });
    $this->service = new StaffApplicationIdempotency($store, $lock, $access, $this->requestStack, $this->account);
  }

  /**
   * A missing header cannot reserve a key or create a resource.
   */
  public function testRequiresIdempotencyKey(): void {
    $this->assertError(400, 'request.idempotency_key_required', $this->runRequest(key: NULL));
    $this->assertSame(0, $this->creates);
    $this->assertSame([], $this->records);
  }

  /**
   * Only citizen-format keys are accepted for creation and replay.
   */
  public function testRequiresCitizenKeyFormat(): void {
    foreach (['', '  ', str_repeat('a', 31), str_repeat('a', 129), self::KEY . '/', self::KEY . "\n"] as $key) {
      $this->assertError(400, 'request.invalid', $this->runRequest(key: $key));
    }
    $this->assertSame(0, $this->creates);
    $this->assertSame([], $this->records);
    $this->assertSame(202, $this->runRequest(key: str_repeat('a', 28) . '._:-')->getStatusCode());
    $this->assertSame(202, $this->runRequest(key: str_repeat('Z', 128))->getStatusCode());
  }

  /**
   * Replays the same status and body and stores only replay fields.
   */
  public function testReplayAndStoredFields(): void {
    $first = $this->runRequest();
    $replayed = $this->runRequest();
    $this->assertSame(1, $this->creates);
    $this->assertSame(202, $first->getStatusCode());
    $this->assertSame($first->getStatusCode(), $replayed->getStatusCode());
    $this->assertSame($first->getContent(), $replayed->getContent());
    $this->assertTrue($replayed->headers->hasCacheControlDirective('no-store'));
    $this->assertSame([
      'data' => ['id' => self::CREATED_ID, 'statusId' => self::STATUS_ID],
      'meta' => ['apiVersion' => '1.0'],
    ], json_decode($replayed->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
    $this->assertCount(1, $this->records);
    $this->assertSame([
      'value' => [
        'payloadHash' => ApplicationIdempotency::hashBody(['message' => self::MESSAGE]),
        'id' => self::CREATED_ID,
        'httpStatus' => 202,
        'statusId' => self::STATUS_ID,
      ],
      'expires' => $this->now + 900,
    ], reset($this->records));
    $this->assertStringNotContainsString(self::MESSAGE, serialize($this->records));
  }

  /**
   * A route can reconstruct a full response from the retained result ID.
   */
  public function testRebuildsResponseWithoutStoringContent(): void {
    $messages = [self::CREATED_ID => self::MESSAGE];
    $render = static fn(StaffCreationResult $result): Response => StaffApiResponse::success([
      'id' => $result->id,
      'message' => $messages[$result->id],
    ]);
    $first = $this->runRequest(render: $render);
    $replayed = $this->runRequest(render: $render);
    $this->assertSame(202, $replayed->getStatusCode());
    $this->assertSame($first->getContent(), $replayed->getContent());
    $this->assertStringContainsString(self::MESSAGE, $replayed->getContent());
    $this->assertSame(1, $this->creates);
  }

  /**
   * Revoking case access blocks an otherwise valid replay.
   */
  public function testRechecksAccessBeforeReplay(): void {
    $this->assertSame(202, $this->runRequest()->getStatusCode());
    $this->canView = FALSE;
    $this->assertError(404, 'application.not_found', $this->runRequest());
    $this->assertSame(1, $this->creates);
  }

  /**
   * A route's application update access is checked again before replay.
   */
  public function testRechecksUpdateAccessBeforeReplay(): void {
    $this->assertSame(202, $this->runRequest(operation: 'update')->getStatusCode());
    $this->canUpdate = FALSE;
    $this->assertError(403, 'application.forbidden', $this->runRequest(operation: 'update'));
    $this->assertSame(1, $this->creates);
  }

  /**
   * Reusing a key for a changed body never repeats the operation.
   */
  public function testDifferentBodyConflicts(): void {
    $this->runRequest();
    $this->assertError(409, 'request.idempotency_conflict', $this->runRequest(message: 'Other message'));
    $this->assertSame(1, $this->creates);
  }

  /**
   * Each account, route and case has its own key scope.
   */
  public function testScope(): void {
    $this->runRequest();
    $this->runRequest(route: 'beantragt_docgen.staff.documents.create');
    $this->runRequest(application: self::OTHER_APPLICATION);
    $this->accountId = 22;
    $this->runRequest();
    $this->assertSame(4, $this->creates);
    $this->assertCount(4, $this->records);
  }

  /**
   * Replay does not extend the 15-minute window.
   */
  public function testExpiry(): void {
    $this->runRequest();
    $this->now += 899;
    $this->runRequest();
    $this->assertSame(1, $this->creates);
    $this->now++;
    $this->runRequest();
    $this->assertSame(2, $this->creates);
  }

  /**
   * A duplicate arriving inside the callback cannot run its own callback.
   */
  public function testConcurrentDuplicate(): void {
    $first = $this->runRequest(create: function (): StaffCreationResult {
      $this->assertError(409, 'request.idempotency_conflict', $this->runRequest());
      $this->assertSame(0, $this->creates);
      return $this->createResult();
    });
    $this->assertSame($first->getContent(), $this->runRequest()->getContent());
    $this->assertSame(1, $this->creates);
  }

  /**
   * A failed response leaves an expiring reservation against duplicate writes.
   */
  public function testInterruptedCreateKeepsReservation(): void {
    try {
      $this->runRequest(create: function (): StaffCreationResult {
        $this->createResult();
        throw new \RuntimeException('Simulated failure after creating the resource.');
      });
      $this->fail('The creation exception should propagate.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('Simulated failure after creating the resource.', $exception->getMessage());
    }
    $this->assertSame([], $this->locks);
    $this->assertError(409, 'request.idempotency_conflict', $this->runRequest());
    $this->assertSame(1, $this->creates);
  }

  /**
   * A rejection before mutation can be retried immediately with the same key.
   */
  public function testRejectedCreateClearsReservation(): void {
    $rejected = $this->runRequest(create: static fn() => StaffApiResponse::error('request.invalid', 'Invalid input.', 400));
    $this->assertError(400, 'request.invalid', $rejected);
    $this->assertSame([], $this->records);
    $this->assertSame(202, $this->runRequest()->getStatusCode());
    $this->assertSame(1, $this->creates);
  }

  /**
   * Calls the helper on behalf of a staff route.
   */
  private function runRequest(?string $key = self::KEY, string $route = self::ROUTE, string $application = self::APPLICATION, string $message = self::MESSAGE, ?callable $create = NULL, string $operation = 'view', ?callable $render = NULL): Response {
    $request = new Request(['jurisdiction' => 'city']);
    if ($key !== NULL) {
      $request->headers->set('Idempotency-Key', $key);
    }
    $this->requestStack->push($request);
    try {
      return $this->service->run(
        $request->headers->get('Idempotency-Key'),
        $this->account,
        $route,
        $application,
        ApplicationIdempotency::hashBody(['message' => $message]),
        $create ?? $this->createResult(...),
        $operation,
        $render,
      );
    }
    finally {
      $this->requestStack->pop();
    }
  }

  /**
   * Simulates creating one resource.
   */
  private function createResult(): StaffCreationResult {
    $this->creates++;
    return new StaffCreationResult(self::CREATED_ID, Response::HTTP_ACCEPTED, self::STATUS_ID);
  }

  /**
   * Asserts the status and machine-readable staff error code.
   */
  private function assertError(int $status, string $code, Response $response): void {
    $this->assertSame($status, $response->getStatusCode());
    $this->assertSame($code, json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['error']['code']);
  }

}
