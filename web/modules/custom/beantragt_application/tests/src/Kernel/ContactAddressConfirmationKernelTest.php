<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_applicant\Service\ApplicantManager;
use Drupal\beantragt_application\Controller\PublicApplicationApiController;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\EmailConfirmationTokenService;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A signed-in person confirms a contact address that is not the account's own.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class ContactAddressConfirmationKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'beantragt_applicant', 'beantragt_passwordless', 'key', 'encrypt', 'real_aes', 'field_encrypt',
  ];

  /**
   * The published form of the fixture.
   */
  private FormSchemaInterface $form;

  /**
   * Confirmation links in the order they were requested.
   *
   * @var list<string>
   */
  private array $urls = [];

  /**
   * Original service password environment value.
   */
  private string|false $originalServicePassword;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalServicePassword = getenv('NUXT_DRUPAL_SERVICE_PASSWORD');
    putenv('NUXT_DRUPAL_SERVICE_PASSWORD=test-secret');
    $this->installEntitySchema('applicant');
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    $this->installSchema('beantragt_passwordless', ['beantragt_verified_account_mail']);
    $this->installConfig(['beantragt_applicant']);
    $this->config('field_encrypt.settings')->set('encryption_profile', 'beantragt_applicant')->save(TRUE);
    $this->config('beantragt_group.settings')->set('frontend_base_url', 'https://portal.example')->save();
    $this->container->set('beantragt_applicant.manager', $this->createMock(ApplicantManager::class));
    [$case] = $this->createWorkflowCase();
    $form = $case->get('field_schema')->entity;
    assert($form instanceof FormSchemaInterface);
    $form->set('field_publication_scope', 'internet')->save();
    $this->form = $form;
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv($this->originalServicePassword === FALSE
      ? 'NUXT_DRUPAL_SERVICE_PASSWORD'
      : 'NUXT_DRUPAL_SERVICE_PASSWORD=' . $this->originalServicePassword);
    parent::tearDown();
  }

  /**
   * The case waits for the link, then belongs to the signed-in person only.
   */
  public function testForeignAddressWaitsForItsLink(): void {
    $owner = $this->citizen('ada@example.org');
    $holder = $this->citizen('grace@example.org');
    $tokens = $this->recordConfirmationUrls();

    [$application, $confirmation] = $this->submit($owner, 'Grace@Example.org');

    $this->assertTrue($confirmation);
    $this->assertFalse($application->isEmailConfirmed());
    $this->assertSame($owner->id(), $application->getOwnerId());
    $this->assertFalse($application->access('view', $owner));
    $this->assertCount(1, $this->urls);
    $this->assertStringStartsWith('https://portal.example/confirm/', $this->urls[0]);

    $claim = $tokens->claim(basename($this->urls[0]));
    $this->assertSame(EmailConfirmationTokenService::STATUS_CONFIRMED, $claim['status']);
    // The click arrives in a later request, with fresh access results.
    $this->entityTypeManager()->getAccessControlHandler('application')->resetCache();
    $confirmed = $this->entityTypeManager()->getStorage('application')->loadUnchanged($application->id());
    $this->assertInstanceOf(ApplicationInterface::class, $confirmed);
    $this->assertTrue($confirmed->isEmailConfirmed());
    $this->assertSame($owner->id(), $confirmed->getOwnerId());
    $this->assertTrue($confirmed->access('view', $owner));

    // The link proves the mailbox. It does not hand the case to its holder.
    $mailbox = $this->container->get('beantragt_application.confirmed_mailbox');
    $this->assertSame([(int) $confirmed->id()], $mailbox->matchingApplicationIds($holder));
    $this->assertFalse($mailbox->allowsRead($confirmed, $holder));
    $this->assertFalse($confirmed->access('view', $holder));
  }

  /**
   * The verified address of the account needs no link.
   */
  public function testOwnAddressNeedsNoLink(): void {
    $owner = $this->citizen('ada@example.org');
    $this->recordConfirmationUrls();

    [$application, $confirmation] = $this->submit($owner, 'Ada@Example.org');

    $this->assertFalse($confirmation);
    $this->assertTrue($application->isEmailConfirmed());
    $this->assertTrue($application->access('view', $owner));
    $this->assertSame([], $this->urls);
  }

  /**
   * Creates a citizen account with a proven mailbox.
   */
  private function citizen(string $mail): UserInterface {
    $user = $this->createUser(['view own application entities'], NULL, FALSE, ['mail' => $mail]);
    $this->container->get('beantragt_passwordless.verified_mail')->verify($user, $mail, 'test');
    return $user;
  }

  /**
   * Keeps the links the token service would mail.
   */
  private function recordConfirmationUrls(): EmailConfirmationTokenService {
    $tokens = $this->getMockBuilder(EmailConfirmationTokenService::class)
      ->setConstructorArgs([
        $this->entityTypeManager(),
        $this->container->get('database'),
        $this->container->get('config.factory'),
        $this->container->get('datetime.time'),
        $this->container->get('logger.channel.beantragt_application'),
        $this->container->get('beantragt_application.data_protection'),
        $this->container->get('module_handler'),
        $this->container->get('beantragt_passwordless.verified_mail'),
      ])
      ->onlyMethods(['dispatchConfirmationRequest'])
      ->getMock();
    $tokens->method('dispatchConfirmationRequest')->willReturnCallback(function (ApplicationInterface $application, string $url): void {
      $this->urls[] = $url;
    });
    $this->container->set('beantragt_application.email_confirmation_tokens', $tokens);
    return $tokens;
  }

  /**
   * Submits the form for a signed-in person.
   *
   * @return array{\Drupal\beantragt_application\Entity\ApplicationInterface, bool}
   *   The stored case and whether the response asks for a confirmation.
   */
  private function submit(UserInterface $owner, string $email): array {
    $this->setCurrentUser($owner);
    $response = PublicApplicationApiController::create($this->container)->createApplication(Request::create('/api/v1/applications', 'POST', server: [
      'HTTP_X_BEANTRAGT_SERVICE_AUTHORIZATION' => 'Basic ' . base64_encode((getenv('NUXT_DRUPAL_SERVICE_USER') ?: 'nuxt_service') . ':test-secret'),
      'CONTENT_TYPE' => 'application/json',
    ], content: json_encode([
      'data' => [
        'type' => 'application',
        'attributes' => [
          'formId' => $this->form->uuid(),
          'ownerUuid' => $owner->uuid(),
          'consentAccepted' => TRUE,
          'locale' => 'de',
          'data' => ['message' => 'Fiktiver Antrag'],
          'identity' => ['fullName' => 'Fictional Applicant', 'email' => $email],
        ],
      ],
    ], JSON_THROW_ON_ERROR)));
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $payload = json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
    $application = $this->container->get('entity.repository')->loadEntityByUuid('application', $payload['data']['id']);
    $this->assertInstanceOf(ApplicationInterface::class, $application);
    return [$application, $payload['confirmation']['required']];
  }

}
