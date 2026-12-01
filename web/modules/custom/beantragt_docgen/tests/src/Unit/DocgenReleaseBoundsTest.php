<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_docgen\Unit;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_docgen\Controller\DocgenCaseController;
use Drupal\beantragt_docgen\Service\DocgenScopeAccess;
use Drupal\beantragt_docgen\Service\DocumentService;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Flood\MemoryBackend;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Document writes validate and throttle proxy-shaped requests.
 */
#[Group('beantragt_docgen')]
final class DocgenReleaseBoundsTest extends UnitTestCase {

  private const DOCUMENT = 'abcdef00-0000-4000-8000-000000000000';

  /**
   * Rejects invalid raw lists before any document projection.
   */
  public function testInvalidReleaseDoesNotProjectDocuments(): void {
    $documents = $this->createMock(DocumentService::class);
    $documents->expects(self::never())->method('get');
    $documents->expects(self::never())->method('release');
    $documents->expects(self::never())->method('resumeRelease');
    $controller = $this->controller($documents);
    $application = $this->createMock(ApplicationInterface::class);
    $invalid = [
      [],
      array_fill(0, 11, self::DOCUMENT),
      [self::DOCUMENT, 123],
      [self::DOCUMENT . "\n"],
      [self::DOCUMENT, 'invalid'],
    ];
    foreach ($invalid as $ids) {
      $response = $controller->release($this->request($ids), $application);
      self::assertSame(422, $response->getStatusCode());
      self::assertSame('docgen.release_count_invalid', json_decode($response->getContent(), TRUE)['error']['code']);
    }
    $response = $controller->release($this->writeRequest('POST', ['documents' => (object) [self::DOCUMENT]]), $application);
    self::assertSame(422, $response->getStatusCode());
  }

  /**
   * Repeated UUIDs are normalized once before inspecting state.
   */
  public function testDuplicatesProjectOnce(): void {
    $id = self::DOCUMENT;
    $documents = $this->createMock(DocumentService::class);
    $documents->expects(self::once())->method('get')->with(self::anything(), $id, self::anything())->willReturn(['state' => 'draft']);
    $documents->expects(self::once())->method('release')->with(self::anything(), [$id], self::anything())->willReturn([]);
    $documents->expects(self::never())->method('resumeRelease');
    $response = $this->controller($documents)->release($this->request([$id, strtoupper($id), $id]), $this->createMock(ApplicationInterface::class));
    self::assertSame(200, $response->getStatusCode());
  }

  /**
   * Titles containing controls are refused before creating a document.
   */
  public function testCreateRejectsTitleControls(): void {
    $application = $this->createMock(ApplicationInterface::class);
    $documents = $this->createMock(DocumentService::class);
    $documents->expects(self::once())->method('create')->with($application, self::DOCUMENT, 'Bescheid für Musterstadt', self::anything())->willReturn([]);
    $controller = $this->controller($documents);
    $data = ['templateId' => self::DOCUMENT, 'title' => "\tBescheid"];
    $response = $controller->createDocument($this->writeRequest('POST', $data), $application);
    self::assertSame(422, $response->getStatusCode());
    self::assertSame('title', json_decode($response->getContent(), TRUE)['error']['details']['field']);
    $data['title'] = 'Bescheid für Musterstadt';
    self::assertSame(201, $controller->createDocument($this->writeRequest('POST', $data), $application)->getStatusCode());
  }

  /**
   * Discard only accepts no body or an explicit empty JSON object.
   */
  public function testDiscardRequiresEmptyBody(): void {
    $application = $this->createMock(ApplicationInterface::class);
    $documents = $this->createMock(DocumentService::class);
    $documents->expects(self::exactly(2))->method('discard')->with($application, self::DOCUMENT);
    $controller = $this->controller($documents);
    foreach (['{"data":{}}', '[]', '{"reason":"test"}'] as $body) {
      $response = $controller->document($this->writeRequest('DELETE', $body), $application, self::DOCUMENT);
      self::assertSame(400, $response->getStatusCode());
      self::assertSame('docgen.input_invalid', json_decode($response->getContent(), TRUE)['error']['code']);
    }
    foreach (['', '{}'] as $body) {
      $response = $controller->document($this->writeRequest('DELETE', $body), $application, self::DOCUMENT);
      self::assertSame(200, $response->getStatusCode());
    }
  }

  /**
   * Each write accepts its configured budget before returning 429.
   */
  #[DataProvider('writeLimits')]
  public function testWriteFlood(string $action, string $service_method, string $origin, int $limit): void {
    $documents = $this->createMock(DocumentService::class);
    $documents->method('get')->willReturn(['state' => 'draft']);
    $expectation = $documents->expects(self::exactly($limit))->method($service_method);
    if ($service_method !== 'discard') {
      $expectation->willReturn([]);
    }
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('getOrigin')->willReturn($origin);
    $controller = $this->controller($documents);
    $call = fn () => match ($action) {
      'release' => $controller->release($this->request([self::DOCUMENT]), $application),
      'viewed' => $controller->viewed($this->writeRequest('POST', ['pdfSha256' => str_repeat('a', 64)]), $application, self::DOCUMENT),
      'discard' => $controller->document($this->writeRequest('DELETE', ''), $application, self::DOCUMENT),
    };
    for ($i = 0; $i < $limit; $i++) {
      self::assertSame(200, $call()->getStatusCode());
    }
    $response = $call();
    self::assertSame(429, $response->getStatusCode());
    self::assertSame('60', $response->headers->get('Retry-After'));
    self::assertSame('docgen.rate_limited', json_decode($response->getContent(), TRUE)['error']['code']);
  }

  /**
   * Provides document actions and the account budgets they must preserve.
   */
  public static function writeLimits(): array {
    return [
      'release' => ['release', 'release', 'webform', 60],
      'viewed' => ['viewed', 'confirmViewed', 'webform', 60],
      'bulk viewed' => ['viewed', 'confirmViewed', 'bulk', 600],
      'discard' => ['discard', 'discard', 'webform', 60],
    ];
  }

  /**
   * Builds the real controller around a projection spy.
   */
  private function controller(DocumentService $documents): DocgenCaseController {
    $scope = $this->createMock(DocgenScopeAccess::class);
    $scope->method('canWorkOnCase')->willReturn(TRUE);
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('id')->willReturn(42);
    $csrf = $this->createMock(CsrfTokenGenerator::class);
    $csrf->method('validate')->willReturn(TRUE);
    return new DocgenCaseController($scope, $account, $csrf, new NullLogger(), $documents, new MemoryBackend(new RequestStack()));
  }

  /**
   * Builds an authenticated JSON release request.
   */
  private function request(array $documents): Request {
    return $this->writeRequest('POST', ['documents' => $documents]);
  }

  /**
   * Sends the JSON envelope used by the casework proxy, or a raw body.
   */
  private function writeRequest(string $method, array|string $body): Request {
    return Request::create('/api/admin/applications/1/docgen', $method, [], [], [],
      ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'synthetic'],
      is_string($body) ? $body : json_encode(['data' => $body], JSON_THROW_ON_ERROR),
    );
  }

}
