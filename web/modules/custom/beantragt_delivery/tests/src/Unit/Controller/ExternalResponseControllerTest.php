<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_delivery\Unit\Controller;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\group\Entity\GroupInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\beantragt_private_files\DeferredFileDelete;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\AttachmentScanServiceInterface;
use Drupal\beantragt_delivery\Controller\DeliveryController;
use Drupal\beantragt_delivery\Controller\ExternalResponseController;
use Drupal\beantragt_delivery\Service\DeliveryDispatcher;
use Drupal\beantragt_delivery\Service\DeliveryLogRepository;
use Drupal\beantragt_delivery\Service\ExternalResponseRepository;
use Drupal\beantragt_delivery\Service\ExternalResponseService;
use Drupal\beantragt_delivery\Service\ScopeAccess;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Enforces actual user identity and separate release authorization.
 */
#[Group('beantragt_delivery')]
final class ExternalResponseControllerTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $cache = $this->createMock(CacheContextsManager::class);
    $cache->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cache);
    \Drupal::setContainer($container);
  }

  /**
   * Keeps viewing and releasing responses separate across caller identities.
   */
  #[DataProvider('accessCases')]
  public function testAccess(bool $authenticated, array $roles, bool $view, bool $update, bool $admin, bool $expected_view, bool $expected_release): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn($authenticated);
    $account->method('getRoles')->willReturn($roles);
    $account->method('hasPermission')->willReturnCallback(static fn(string $permission): bool => $admin && $permission === 'administer application entities');
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('getCacheContexts')->willReturn([]);
    $application->method('getCacheTags')->willReturn([]);
    $application->method('getCacheMaxAge')->willReturn(0);
    $application->method('access')->willReturnCallback(static function (string $operation, mixed $account, bool $result = FALSE) use ($view, $update): mixed {
      $allowed = $operation === 'view' ? $view : $update;
      return $result ? AccessResult::allowedIf($allowed) : $allowed;
    });
    $responses = (new \ReflectionClass(ExternalResponseService::class))->newInstanceWithoutConstructor();
    $deliveries = new DeliveryController(
      (new \ReflectionClass(DeliveryLogRepository::class))->newInstanceWithoutConstructor(),
      (new \ReflectionClass(DeliveryDispatcher::class))->newInstanceWithoutConstructor(),
      new ScopeAccess($this->createMock(EntityTypeManagerInterface::class)),
    );
    $controller = new ExternalResponseController($responses, $account, $deliveries);
    self::assertSame($expected_view, $controller->access($application, $account)->isAllowed());
    self::assertSame($expected_release, $controller->releaseAccess($application, $account)->isAllowed());
    if (!$expected_view) {
      foreach (['listResponses' => [], 'download' => ['response-id', 'document-id'], 'release' => ['response-id']] as $method => $arguments) {
        try {
          $controller->{$method}($application, ...$arguments);
          self::fail('Foreign application existence leaked through ' . $method);
        }
        catch (NotFoundHttpException $exception) {
          self::assertSame(404, $exception->getStatusCode());
        }
      }
    }
    elseif (!$expected_release) {
      try {
        $controller->release($application, 'response-id');
        self::fail('Viewing an application conferred release permission.');
      }
      catch (AccessDeniedHttpException $exception) {
        self::assertSame(403, $exception->getStatusCode());
      }
    }

  }

  /**
   * Supplies applicant, staff, anonymous and foreign access cases.
   */
  public static function accessCases(): array {
    return [
      'anonymous' => [FALSE, [], TRUE, TRUE, FALSE, FALSE, FALSE],
      'service identity' => [TRUE, ['service_account'], TRUE, TRUE, TRUE, FALSE, FALSE],
      'other citizen or tenant' => [TRUE, ['authenticated'], FALSE, FALSE, FALSE, FALSE, FALSE],
      'applicant' => [TRUE, ['authenticated'], TRUE, TRUE, FALSE, TRUE, FALSE],
      'admin release' => [TRUE, ['administrator'], TRUE, TRUE, TRUE, TRUE, TRUE],
      'no update access' => [TRUE, ['administrator'], TRUE, FALSE, TRUE, TRUE, FALSE],
    ];
  }

  /**
   * The same jurisdiction check applies to staff and applicant responses.
   */
  public function testSharedResponseScopeHonorsAuthorizedActors(): void {
    $slug = $this->createMock(FieldItemListInterface::class);
    $slug->method('__get')->with('value')->willReturn('region');
    $jurisdiction = $this->createMock(GroupInterface::class);
    $jurisdiction->method('bundle')->willReturn('jur');
    $jurisdiction->method('hasField')->with('field_slug')->willReturn(TRUE);
    $jurisdiction->method('get')->with('field_slug')->willReturn($slug);
    $scope = $this->createMock(FieldItemListInterface::class);
    $scope->method('__get')->with('entity')->willReturn($jurisdiction);
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('getCacheContexts')->willReturn([]);
    $application->method('getCacheTags')->willReturn([]);
    $application->method('getCacheMaxAge')->willReturn(0);
    $application->method('access')->with('view')->willReturn(TRUE);
    $application->method('hasField')->with('field_jurisdiction')->willReturn(TRUE);
    $application->method('get')->with('field_jurisdiction')->willReturn($scope);

    $responses = (new \ReflectionClass(ExternalResponseService::class))->newInstanceWithoutConstructor();
    $deliveries = (new \ReflectionClass(DeliveryController::class))->newInstanceWithoutConstructor();
    $verify = new \ReflectionMethod(ExternalResponseController::class, 'assertView');
    foreach ([['authenticated'], ['authenticated', 'case_worker']] as $roles) {
      $account = $this->createMock(AccountInterface::class);
      $account->method('isAuthenticated')->willReturn(TRUE);
      $account->method('getRoles')->willReturn($roles);
      $controller = new ExternalResponseController($responses, $account, $deliveries);

      self::assertNull($verify->invoke($controller, $application, new Request(['jurisdiction' => 'region'])));
      try {
        $controller->listResponses($application, new Request(['jurisdiction' => 'other']));
        self::fail('A response from a different jurisdiction is accessible.');
      }
      catch (NotFoundHttpException $exception) {
        self::assertSame(404, $exception->getStatusCode());
      }
    }
  }

  /**
   * Release maps missing rows to 404 and domain or integrity failures to 409.
   */
  public function testReleaseMapsDomainAndIntegrityFailuresTo409(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('getRoles')->willReturn(['administrator']);
    $account->method('hasPermission')->willReturn(TRUE);

    $application = $this->createMock(ApplicationInterface::class);
    $application->method('id')->willReturn(1);
    $application->method('getCacheContexts')->willReturn([]);
    $application->method('getCacheTags')->willReturn([]);
    $application->method('getCacheMaxAge')->willReturn(0);
    $application->method('access')->willReturnCallback(
      static fn(string $op, mixed $user, bool $as_object = FALSE): mixed => $as_object ? AccessResult::allowed() : TRUE,
    );

    $stored_row = NULL;
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturnCallback(function (string $table) use (&$stored_row): SelectInterface {
      $select = $this->createMock(SelectInterface::class);
      $select->method('fields')->willReturnSelf();
      $select->method('condition')->willReturnSelf();
      $select->method('orderBy')->willReturnSelf();
      $statement = $this->createMock(StatementInterface::class);
      if ($table === 'beantragt_external_response') {
        $statement->method('fetchAssoc')->willReturn($stored_row ?? FALSE);
      }
      else {
        $statement->method('fetchAll')->willReturn([]);
      }
      $select->method('execute')->willReturn($statement);
      return $select;
    });

    $app_storage = $this->createMock(EntityStorageInterface::class);
    $app_storage->method('load')->with(1)->willReturn($application);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturn($app_storage);
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);

    $responses = new ExternalResponseService(
      new ExternalResponseRepository($database),
      $manager,
      $this->createMock(DeferredFileDelete::class),
      NULL,
      $this->createMock(AttachmentScanServiceInterface::class),
      new ApplicationDependentMutationLock($manager, $lock),
      $this->createMock(UuidInterface::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(NotificationMailer::class),
    );
    $deliveries = new DeliveryController(
      (new \ReflectionClass(DeliveryLogRepository::class))->newInstanceWithoutConstructor(),
      (new \ReflectionClass(DeliveryDispatcher::class))->newInstanceWithoutConstructor(),
      new ScopeAccess($this->createMock(EntityTypeManagerInterface::class)),
    );
    $controller = new ExternalResponseController($responses, $account, $deliveries);

    try {
      $controller->release($application, 'missing-id');
      self::fail('Missing response should return 404.');
    }
    catch (NotFoundHttpException $exception) {
      self::assertSame(404, $exception->getStatusCode());
    }

    $stored_row = [
      'uuid' => 'receipt-id',
      'application_id' => 1,
      'kind' => ExternalResponseService::KIND_FILING_RECEIPT,
    ];
    $not_releasable = $controller->release($application, 'receipt-id');
    self::assertSame(409, $not_releasable->getStatusCode());
    self::assertSame(
      ['error' => ['code' => 'response.not_releasable', 'details' => []]],
      json_decode((string) $not_releasable->getContent(), TRUE, flags: JSON_THROW_ON_ERROR),
    );

    $stored_row = [
      'uuid' => 'broken-id',
      'application_id' => 1,
      'kind' => ExternalResponseService::KIND_DECISION,
      'source' => 'fit_connect',
    ];
    $integrity_failed = $controller->release($application, 'broken-id');
    self::assertSame(409, $integrity_failed->getStatusCode());
    self::assertSame('no-store, private', $integrity_failed->headers->get('Cache-Control'));
    self::assertSame('nosniff', $integrity_failed->headers->get('X-Content-Type-Options'));
    self::assertSame(
      ['error' => ['code' => 'response.document_integrity_failed', 'details' => []]],
      json_decode((string) $integrity_failed->getContent(), TRUE, flags: JSON_THROW_ON_ERROR),
    );
  }

}
