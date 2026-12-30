<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_applicant\Service\ApplicantManager;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\Core\Session\SessionManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\TypedData\TypedDataInternalPropertiesHelper;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Verifies audit metadata across actual sign-in and case-writing routes.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffRevisionSignInKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'beantragt_applicant', 'beantragt_passwordless',
    'beantragt_sso', 'beantragt_workflow', 'key', 'encrypt', 'real_aes', 'field_encrypt',
  ];

  private const WORKSPACE = '?jurisdiction=staff-api-city&organisation=staff-api-office';

  /**
   * The same simulated browser session used by core login finalization.
   */
  private Session $browserSession;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('applicant');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    $this->installSchema('beantragt_passwordless', ['beantragt_passwordless_codes', 'beantragt_verified_account_mail']);
    $this->installSchema('beantragt_sso', ['beantragt_sso_identities']);
    $this->installConfig(['beantragt_applicant', 'beantragt_passwordless', 'beantragt_sso']);
    $this->config('field_encrypt.settings')->set('encryption_profile', 'beantragt_applicant')->save(TRUE);
    $this->container->set('beantragt_applicant.manager', $this->createMock(ApplicantManager::class));
    $this->browserSession = new Session(new MockArraySessionStorage());
    $this->browserSession->start();
    $this->container->set('session', $this->browserSession);
    $session_manager = $this->createMock(SessionManagerInterface::class);
    $session_manager->method('destroy')->willReturnCallback(fn() => $this->browserSession->invalidate());
    $this->container->set('session_manager', $session_manager);
  }

  /**
   * A citizen's SSO session is absent from the generated label revision.
   */
  public function testCitizenSsoSubmissionDoesNotAttributeSystemRevision(): void {
    [$case] = $this->createWorkflowCase();
    $form = $case->get('field_schema')->entity;
    $form->set('field_publication_scope', 'internet')->save();
    $this->config('beantragt_group.settings')->set('frontend_base_url', 'https://portal.example')->save();
    $citizen = $this->createUser();
    $this->signInWithSso($citizen, 'bundid_mock');
    $this->assertSame('sso', $this->browserSession->get('beantragt_sso.last_login')['method']);

    $password = getenv('NUXT_DRUPAL_SERVICE_PASSWORD');
    putenv('NUXT_DRUPAL_SERVICE_PASSWORD=test-secret');
    try {
      $response = $this->browserRequest(Request::create('/api/v1/applications', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BEANTRAGT_SERVICE_AUTHORIZATION' => 'Basic ' . base64_encode((getenv('NUXT_DRUPAL_SERVICE_USER') ?: 'nuxt_service') . ':test-secret'),
      ], content: json_encode([
        'data' => [
          'type' => 'application',
          'attributes' => [
            'formId' => $form->uuid(),
            'ownerUuid' => $citizen->uuid(),
            'consentAccepted' => TRUE,
            'locale' => 'de',
            'data' => ['message' => 'Fiktiver Antrag'],
            'identity' => ['fullName' => 'Fictional Applicant', 'email' => $citizen->getEmail()],
          ],
        ],
      ], JSON_THROW_ON_ERROR)));
    }
    finally {
      putenv($password === FALSE ? 'NUXT_DRUPAL_SERVICE_PASSWORD' : "NUXT_DRUPAL_SERVICE_PASSWORD=$password");
    }

    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $payload = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    // The mock provider does not verify the mailbox it releases.
    $this->assertSame(['required' => TRUE], $payload['confirmation']);
    $uuid = $payload['data']['id'];
    $saved = $this->container->get('entity.repository')->loadEntityByUuid('application', $uuid);
    $this->assertInstanceOf(ApplicationInterface::class, $saved);
    $this->assertSame($citizen->id(), $saved->getOwnerId());
    $this->assertSame(0, (int) $saved->getRevisionUserId());
    $log = RevisionLog::decode((string) $saved->getRevisionLogMessage());
    $this->assertContains('label_generated', $log['events']);
    $this->assertSame('unknown', $log['authenticationMethod']);
    $this->assertArrayNotHasKey('signInProviderLabel', $log);
    $this->assertTrue($saved->get('revision_sso_context')->isEmpty());
  }

  /**
   * Older sessions, code, SSO, re-login and logout keep their own provenance.
   */
  public function testAuditFollowsSuccessfulSignIn(): void {
    [$case] = $this->createWorkflowCase();
    $staff = $this->createStaffAccount(permissions: [
      'view published application entities', 'edit any application entities',
      'edit application data entities', 'view protected application data',
      'view workflow assignments',
    ]);
    $this->browserSession->set('uid', $staff->id());
    $this->browserSession->set('beantragt_passwordless.last_login', ['uid' => $staff->id(), 'time' => time()]);

    $spoof = $this->correction($case, 'Musterstadt', ['signInMethod' => 'sso']);
    $this->assertSame(400, $spoof->getStatusCode(), (string) $spoof->getContent());
    $this->assertSame('request.invalid', json_decode((string) $spoof->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['error']['code']);
    $case = $this->correctAndReload($case, 'Musterstadt', 'unknown');

    $this->signInWithCode($staff);
    $case = $this->correctAndReload($case, 'Beispielort', 'code');
    $this->signInWithSso($staff);
    $this->assertFalse($this->browserSession->has('beantragt_passwordless.last_login'));
    $case = $this->correctAndReload($case, 'Fiktivhausen', 'sso');
    $this->assertSame([
      'providerId' => 'staff_mock',
      'assuranceLevel' => 'high',
    ], json_decode($case->get('revision_sso_context')->value, TRUE, flags: JSON_THROW_ON_ERROR));
    $internal = $case->get('revision_sso_context');
    $this->assertFalse($internal->access('view', $staff));
    $this->assertFalse($internal->access('edit', $staff));
    $this->assertArrayNotHasKey('revision_sso_context', TypedDataInternalPropertiesHelper::getNonInternalProperties($case->getTypedData()));

    $this->signInWithCode($staff);
    $this->assertFalse($this->browserSession->has('beantragt_sso.last_login'));
    $case = $this->correctAndReload($case, 'Musterstadt', 'code');
    $this->assertTrue($case->get('revision_sso_context')->isEmpty());

    $history = $this->browserRequest(Request::create($this->caseUrl($case, 'data-corrections')));
    $this->assertSame(200, $history->getStatusCode(), (string) $history->getContent());
    $entries = json_decode((string) $history->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertSame(['code', 'sso', 'code', 'unknown'], array_column($entries, 'signInMethod'));
    $this->assertSame(['Musterstadt SSO'], array_column($entries, 'signInProviderLabel'));
    $this->assertSame($staff->uuid(), $entries[1]['author']['id']);
    $this->assertStringNotContainsString('staff_mock', (string) $history->getContent());
    $this->assertStringNotContainsString('assurance', (string) $history->getContent());

    $logout = $this->browserRequest(Request::create('/auth/logout', 'POST'), TRUE);
    $this->assertSame(200, $logout->getStatusCode(), (string) $logout->getContent());
    $this->assertFalse($this->browserSession->has('beantragt_passwordless.last_login'));
    $this->assertSame(401, $this->correction($case, 'Beispielort')->getStatusCode());
  }

  /**
   * Completes the real OTP verifier using a pending test code and challenge.
   */
  private function signInWithCode(UserInterface $staff): void {
    $code = '123456';
    $challenge = bin2hex(random_bytes(32));
    $this->browserSession->set('beantragt_passwordless.v1_challenge', [
      'id' => hash('sha256', $challenge),
      'email' => hash('sha256', $staff->getEmail()),
      'created' => time(),
    ]);
    $this->container->get('database')->insert('beantragt_passwordless_codes')->fields([
      'email' => $staff->getEmail(),
      'code' => password_hash($code, PASSWORD_BCRYPT, ['cost' => 4]),
      'created' => time(),
      'expires' => time() + 600,
    ])->execute();
    $before = $this->browserSession->getId();
    $request = Request::create('/auth/verify-code', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
      'email' => $staff->getEmail(),
      'code' => $code,
      'challengeId' => $challenge,
      'signInMethod' => 'sso',
    ], JSON_THROW_ON_ERROR));
    $response = $this->browserRequest($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNotSame($before, $this->browserSession->getId());
  }

  /**
   * Completes the development callback with an explicitly linked user.
   */
  private function signInWithSso(UserInterface $account, string $provider = 'staff_mock'): void {
    $subject = 'musterstadt-test-subject';
    $this->config('beantragt_sso.settings')
      ->set("providers.$provider.enabled", TRUE)
      ->set("providers.$provider.label", 'Musterstadt SSO')
      ->set("providers.$provider.mock_claims.subject", $subject)
      ->save();
    $this->container->get('database')->insert('beantragt_sso_identities')->fields([
      'provider' => $provider,
      'subject_hash' => hash_hmac('sha256', "$provider\n$subject", Settings::getHashSalt()),
      'uid' => $account->id(),
      'link_method' => 'manual',
      'created' => time(),
      'changed' => time(),
    ])->execute();
    $env = [];
    foreach (['BEANTRAGT_SSO_MOCK' => 'true', 'BEANTRAGT_DEMO_MODE' => 'true', 'BEANTRAGT_ENV' => 'dev'] as $name => $value) {
      $env[$name] = getenv($name);
      putenv("$name=$value");
    }
    try {
      $state = bin2hex(random_bytes(16));
      $this->browserSession->set("beantragt_sso.$provider.mock_state", $state);
      $before = $this->browserSession->getId();
      $response = $this->browserRequest(Request::create("/auth/sso/$provider/mock-login?mockState=$state"));
      $this->assertSame(302, $response->getStatusCode());
      $this->assertNotSame($before, $this->browserSession->getId(), (string) $response->headers->get('Location'));
    }
    finally {
      foreach ($env as $name => $value) {
        putenv($value === FALSE ? $name : "$name=$value");
      }
    }
  }

  /**
   * Writes through the actual v1 route and checks the new revision.
   */
  private function correctAndReload(ApplicationInterface $case, string $value, string $expected_method): ApplicationInterface {
    $response = $this->correction($case, $value);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $saved = $this->entityTypeManager()->getStorage('application')->loadUnchanged($case->id());
    $this->assertInstanceOf(ApplicationInterface::class, $saved);
    $this->assertGreaterThan((int) $case->getRevisionId(), (int) $saved->getRevisionId());
    $log = RevisionLog::decode((string) $saved->getRevisionLogMessage());
    $this->assertSame($expected_method, $log['authenticationMethod']);
    $this->assertContains('data_edited', $log['events']);
    return $saved;
  }

  /**
   * Sends a versioned correction with untrusted sign-in and provider headers.
   */
  private function correction(ApplicationInterface $case, string $value, array $extra = []): Response {
    return $this->browserRequest(Request::create($this->caseUrl($case, 'data'), 'PATCH', server: [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_SIGN_IN_METHOD' => 'sso',
      'HTTP_X_SSO_PROVIDER' => 'untrusted',
    ], content: json_encode([
      'data' => ['message' => $value],
      'reason' => 'Fiktive Berichtigung',
      'expectedVersion' => $this->container->get('beantragt_application.staff_application_version')->issue($case),
    ] + $extra, JSON_THROW_ON_ERROR)), TRUE);
  }

  /**
   * Uses the session ID issued by the most recent login.
   */
  private function browserRequest(Request $request, bool $csrf = FALSE): Response {
    $cookie = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($cookie, $this->browserSession->getId());
    $request->setSession($this->browserSession);
    return $this->request($request, NULL, $csrf);
  }

  /**
   * Builds a staff route in the fictional case's workspace.
   */
  private function caseUrl(ApplicationInterface $case, string $resource): string {
    return '/api/v1/staff/applications/' . $case->uuid() . "/$resource" . self::WORKSPACE;
  }

}
