<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_nachreichung\Unit;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_nachreichung\Controller\NachreichungController;
use Drupal\beantragt_nachreichung\Service\CoverPrintService;
use Drupal\beantragt_nachreichung\Service\NachreichungActivation;
use Drupal\beantragt_nachreichung\Service\NachreichungCard;
use Drupal\beantragt_nachreichung\Service\NachreichungEntries;
use Drupal\Core\Flood\MemoryBackend;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Covers the input and account budget of legacy staff writes.
 */
#[Group('beantragt_nachreichung')]
final class NachreichungControllerTest extends UnitTestCase {

  private const SUBJECT = '10000000-0000-4000-8000-000000000001';
  private const DEADLINE = '{"data":{"deadline":"2026-12-31","reason":"other"}}';
  private const REVOKE = '{"data":{"reason":"other"}}';

  /**
   * Neither entry action may silently ignore supplied fields.
   */
  #[DataProvider('entryActions')]
  public function testEntryActionsRequireEmptyBody(string $action): void {
    $application = $this->application();
    $entries = $this->createMock(NachreichungEntries::class);
    $entries->expects($this->exactly(2))->method('revert')->with($application, self::SUBJECT, $action, $this->anything());
    $controller = $this->controller($entries, $this->createMock(CoverPrintService::class));
    foreach (['{"data":{"reason":"other"}}', '[]', '{"data":{}}', ' '] as $body) {
      $response = $controller->{$action}($this->request($body), $application, self::SUBJECT);
      $this->assertSame(400, $response->getStatusCode());
      $this->assertSame('nachreichung.input_invalid', json_decode((string) $response->getContent(), TRUE)['error']['code']);
    }
    foreach (['', '{}'] as $body) {
      $response = $controller->{$action}($this->request($body), $application, self::SUBJECT);
      $this->assertSame(200, $response->getStatusCode());
    }
  }

  /**
   * Provides the entry actions without a payload.
   */
  public static function entryActions(): array {
    return [['remove'], ['reassign']];
  }

  /**
   * Non-empty bodies must declare JSON before any mutation.
   */
  public function testNonEmptyBodyRequiresJsonContentType(): void {
    $application = $this->application();
    $entries = $this->createMock(NachreichungEntries::class);
    $expected = ['deadline' => '2026-12-31', 'reason' => 'other'];
    $entries->expects($this->once())->method('extendDeadline')->with($application, self::SUBJECT, $expected, $this->anything());
    $controller = $this->controller($entries, $this->createMock(CoverPrintService::class));
    foreach (['', 'text/plain'] as $content_type) {
      $response = $controller->extendDeadline($this->request(self::DEADLINE, $content_type), $application, self::SUBJECT);
      $this->assertSame(400, $response->getStatusCode());
      $this->assertSame('nachreichung.input_invalid', json_decode((string) $response->getContent(), TRUE)['error']['code']);
    }
    $response = $controller->extendDeadline($this->request(self::DEADLINE, 'application/json; charset=UTF-8'), $application, self::SUBJECT);
    $this->assertSame(200, $response->getStatusCode());
  }

  /**
   * Revoke, deadline, remove and reassign share the account write budget.
   */
  public function testWriteFloodAcrossActions(): void {
    $entries = $this->createMock(NachreichungEntries::class);
    $entries->expects($this->exactly(15))->method('extendDeadline');
    $entries->expects($this->exactly(30))->method('revert');
    $print = $this->createMock(CoverPrintService::class);
    $print->expects($this->exactly(15))->method('revoke');
    $controller = $this->controller($entries, $print);
    $application = $this->application();
    $actions = ['revoke' => self::REVOKE, 'extendDeadline' => self::DEADLINE, 'remove' => '', 'reassign' => ''];
    for ($i = 0; $i < 15; $i++) {
      foreach ($actions as $action => $body) {
        $response = $controller->{$action}($this->request($body), $application, self::SUBJECT);
        $this->assertSame(200, $response->getStatusCode());
      }
    }
    foreach ($actions as $action => $body) {
      $response = $controller->{$action}($this->request($body), $application, self::SUBJECT);
      $this->assertSame(429, $response->getStatusCode());
      $this->assertSame('60', $response->headers->get('Retry-After'));
      $this->assertSame('nachreichung.rate_limited', json_decode((string) $response->getContent(), TRUE)['error']['code']);
    }
  }

  /**
   * Creates a case the account may update.
   */
  private function application(): ApplicationInterface {
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('access')->willReturn(TRUE);
    return $application;
  }

  /**
   * Creates a bounded request matching the proxy's Drupal envelope.
   */
  private function request(string $body, string $content_type = 'application/json'): Request {
    return Request::create('/api/admin/applications/42/nachreichung', 'POST', server: ['CONTENT_TYPE' => $content_type], content: $body);
  }

  /**
   * Tests real request checks and flood storage without case mutations.
   */
  private function controller(NachreichungEntries $entries, CoverPrintService $print): NachreichungController {
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('id')->willReturn(42);
    return new NachreichungController(
      $account,
      $this->createMock(NachreichungCard::class),
      $this->createMock(NachreichungActivation::class),
      $print,
      $this->createMock(ProtectedAccessLog::class),
      new MemoryBackend(new RequestStack()),
      new NullLogger(),
      $entries,
    );
  }

}
