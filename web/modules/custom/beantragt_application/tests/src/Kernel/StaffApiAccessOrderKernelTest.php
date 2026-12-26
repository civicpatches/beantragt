<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the ordered error contract through routing and authentication.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffApiAccessOrderKernelTest extends StaffApiKernelTestBase {

  /**
   * Tests Basic staff reads and the authentication errors on the list route.
   */
  public function testListRouteAuthentication(): void {
    $this->createRole([], 'service_account');
    $service = $this->createUser([], values: ['roles' => ['service_account']]);
    $citizen = $this->createUser();
    $staff = $this->createStaffAccount();
    $path = '/api/v1/staff/applications?jurisdiction=staff-api-city&organisation=staff-api-office';

    foreach ([
      [200, NULL, $staff, NULL],
      [403, 'auth.unsupported_profile', $service, NULL],
      [403, 'auth.unsupported_profile', $citizen, NULL],
      [400, 'auth.ambiguous', $staff, $citizen],
      [401, 'auth.required', NULL, NULL],
    ] as [$status, $code, $basic_account, $cookie_account]) {
      $server = ['HTTP_ACCEPT' => 'application/json'];
      if ($basic_account !== NULL) {
        $server['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($basic_account->getAccountName() . ':' . $basic_account->passRaw);
      }
      $response = $this->request(Request::create($path, server: $server), $cookie_account);
      $body = (string) $response->getContent();
      $this->assertSame($status, $response->getStatusCode(), $body);
      $this->assertFalse($response->headers->has('WWW-Authenticate'));
      $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
      if ($code === NULL) {
        $this->assertSame([], $payload['data']);
      }
      else {
        $this->assertSame($code, $payload['error']['code']);
      }
    }
  }

  /**
   * An address without a route stays a JSON 404 for a signed-in staff account.
   */
  public function testUnknownAddressIsNotAnAuthenticationError(): void {
    $path = '/api/v1/staff/applications/10000000-0000-4000-8000-000000000001/not-a-route';
    $response = $this->request(Request::create($path), $this->createStaffAccount());
    $body = (string) $response->getContent();
    $this->assertSame(404, $response->getStatusCode(), $body);
    $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('resource.not_found', $payload['error']['code']);
    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
  }

  /**
   * A method without a route stays a JSON 405 for a signed-in staff account.
   */
  public function testUnknownMethodIsNotAnAuthenticationError(): void {
    $path = '/api/v1/staff/applications/10000000-0000-4000-8000-000000000001/assignment';
    $response = $this->request(Request::create($path), $this->createStaffAccount());
    $body = (string) $response->getContent();
    $this->assertSame(405, $response->getStatusCode(), $body);
    $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('request.method_not_allowed', $payload['error']['code']);
    $this->assertSame('PUT', $response->headers->get('Allow'));
  }

  /**
   * Confirms the case reads fail in order even when later checks would fail.
   */
  public function testCaseReadErrorOrder(): void {
    $citizen = $this->createUser();
    $restricted_staff = $this->createStaffAccount(permissions: []);
    $staff = $this->createStaffAccount();
    $basic = 'Basic ' . base64_encode($staff->getAccountName() . ':' . $staff->passRaw);
    $case_path = '/api/v1/staff/applications/10000000-0000-4000-8000-000000000001';
    $jurisdiction = '?jurisdiction=staff-api-city';
    foreach (['', '/workflow'] as $suffix) {
      foreach ([
        [400, 'auth.ambiguous', $citizen, $basic, ''],
        [401, 'auth.required', NULL, NULL, ''],
        [403, 'auth.unsupported_profile', $citizen, NULL, ''],
        [403, 'permission.denied', $restricted_staff, NULL, ''],
        [400, 'workspace.required', $staff, NULL, ''],
        [403, 'workspace.forbidden', $staff, NULL, $jurisdiction],
        [404, 'application.not_found', $staff, NULL, $jurisdiction . '&organisation=staff-api-office'],
      ] as [$status, $code, $account, $authorization, $query]) {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($authorization !== NULL) {
          $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        $response = $this->request(Request::create($case_path . $suffix . $query, server: $server), $account);
        $body = (string) $response->getContent();
        $this->assertSame($status, $response->getStatusCode(), $body);
        $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($code, $payload['error']['code']);
        $this->assertSame(['apiVersion' => '1.0'], $payload['meta']);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
      }
      $numeric_path = '/api/v1/staff/applications/' . str_repeat('1', 36) . $suffix;
      $request = Request::create($numeric_path . $jurisdiction . '&organisation=staff-api-office');
      $this->assertSame(404, $this->request($request, $staff)->getStatusCode());
    }
  }

  /**
   * Each request clears the preceding failure on the same production route.
   */
  public function testEventSeenRouteErrorOrder(): void {
    $citizen = $this->createUser();
    $restricted_staff = $this->createUser([], values: ['roles' => ['case_worker']]);
    $staff = $this->createStaffAccount();
    $basic = 'Basic ' . base64_encode($staff->getAccountName() . ':' . $staff->passRaw);
    $path = '/api/v1/staff/applications/10000000-0000-4000-8000-000000000001/events/message/seen?jurisdiction=staff-api-city';
    $cases = [
      [400, 'auth.ambiguous', $citizen, $basic, 'text/plain', FALSE, FALSE],
      [401, 'auth.required', NULL, $basic, 'text/plain', FALSE, FALSE],
      [403, 'auth.unsupported_profile', $citizen, NULL, 'text/plain', FALSE, FALSE],
      [415, 'request.unsupported_media_type', $restricted_staff, NULL, 'text/plain', FALSE, FALSE],
      [403, 'csrf.invalid', $restricted_staff, NULL, 'application/json', FALSE, FALSE],
      [403, 'permission.denied', $restricted_staff, NULL, 'application/json', TRUE, FALSE],
      [403, 'workspace.forbidden', $staff, NULL, 'application/json', TRUE, FALSE],
      [404, 'application.not_found', $staff, NULL, 'application/json', TRUE, TRUE],
      [404, 'application.not_found', $staff, NULL, 'application/vnd.api+json', TRUE, TRUE],
    ];
    foreach ($cases as [$status, $code, $account, $authorization, $type, $valid_csrf, $select_organisation]) {
      $query = $select_organisation ? '&organisation=staff-api-office' : '';
      $request = Request::create($path . $query, 'POST', server: [
        'CONTENT_TYPE' => $type,
        'HTTP_ACCEPT' => 'application/json',
        ...($authorization === NULL ? [] : ['HTTP_AUTHORIZATION' => $authorization]),
      ], content: '{"tokens":[]}');
      $response = $this->request($request, $account, $valid_csrf);
      $body = (string) $response->getContent();
      $this->assertSame($status, $response->getStatusCode(), "$code: $body");
      $payload = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame($code, $payload['error']['code']);
      $this->assertNotEmpty($payload['error']['message']);
      $this->assertSame(['apiVersion' => '1.0'], $payload['meta']);
      $this->assertTrue($response->headers->hasCacheControlDirective('private'));
      $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
      $this->assertFalse($response->headers->has('WWW-Authenticate'));
    }
  }

}
