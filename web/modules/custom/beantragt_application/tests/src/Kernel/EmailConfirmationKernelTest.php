<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Controller\EmailConfirmationController;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\EmailConfirmationTokenService;
use Drupal\beantragt_application\Service\RetentionCleanupService;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Database\Event\StatementExecutionStartEvent;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Exercises the confirmation response against real token and scope storage.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class EmailConfirmationKernelTest extends GroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth', 'datetime', 'file', 'jsonapi', 'json_form_widget',
    'serialization', 'beantragt_schema', 'beantragt_workflow_status',
    'beantragt_application', 'beantragt_group', 'beantragt_roles_api',
    'beantragt_form_schema_group',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['user', 'beantragt_group', 'beantragt_application']);
    $this->installEntitySchema('form_schema');
    $this->installEntitySchema('form_schema_group');
    $this->installEntitySchema('workflow_status');
    $this->installEntitySchema('application');
    $this->installSchema('beantragt_application', ['beantragt_ref_sequence']);
    $this->container->get('module_handler')->loadInclude('beantragt_group', 'install');
    _beantragt_group_ensure_slug_field($this->entityTypeManager());
    $this->setCurrentUser($this->createUser(['bypass beantragt group scope']));
  }

  /**
   * A claim committed after selection survives alongside a purged candidate.
   */
  public function testPurgeLosesRaceOnlyForConfirmedApplication(): void {
    $this->installEntitySchema('application_attachment');
    $this->installSchema('file', ['file_usage']);
    $scope = ['field_jurisdiction' => $this->createGroup(['type' => 'jur', 'label' => 'Office'])->id()];
    $now = strtotime('2026-11-21T13:24:05Z') + 168 * 3600 + 1;
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn($now);
    $winner = str_repeat('W', 64);
    $loser = str_repeat('L', 64);
    $keep = $this->createApplication($winner, $now + 60, 'APP-2026-00001', $scope);
    $remove = $this->createApplication($loser, $now + 60, 'APP-2026-00002', $scope);
    $database = $this->container->get('database');
    $config = $this->container->get('config.factory');
    $logger = $this->container->get('logger.channel.beantragt_application');
    $cleanup = new RetentionCleanupService($this->entityTypeManager(), $config, $clock, $logger, $this->container->get('lock'), database: $database);
    Database::addConnectionInfo('claim', 'default', Database::getConnectionInfo()['default']);
    $claim = new EmailConfirmationTokenService($this->entityTypeManager(), Database::getConnection('default', 'claim'), $config, $clock, $logger);
    $late = new EmailConfirmationTokenService($this->entityTypeManager(), $database, $config, $clock, $logger);
    $outcomes = [];
    $listener = static function (StatementExecutionEndEvent $event) use (&$outcomes, $claim, $late, $winner, $loser): void {
      $sql = $event->queryString;
      if ($outcomes === [] && str_starts_with($sql, 'SELECT') && str_contains($sql, 'field_email_confirmed') && str_contains($sql, 'created')) {
        // The entity query already has both IDs in its result set.
        $outcomes['first'] = 'claiming';
        $outcomes['first'] = $claim->claim($winner)['status'];
      }
      elseif (($outcomes['first'] ?? NULL) === 'confirmed' && !isset($outcomes['second'])
        && str_starts_with($sql, 'UPDATE') && str_contains($sql, 'field_email_confirmation_expires')) {
        // Read inside the purge transaction before the entity disappears.
        $outcomes['second'] = 'claiming';
        $outcomes['second'] = $late->claim($loser)['status'];
      }
    };
    $database->enableEvents([StatementExecutionStartEvent::class, StatementExecutionEndEvent::class]);
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(StatementExecutionEndEvent::class, $listener);
    try {
      $report = $cleanup->run();
    }
    finally {
      $dispatcher->removeListener(StatementExecutionEndEvent::class, $listener);
      Database::removeConnection('claim');
    }
    self::assertSame(['first' => 'confirmed', 'second' => 'invalid'], $outcomes);
    self::assertSame(['matched' => 1, 'deleted' => 1], $report['counts']['unconfirmedApplications']);
    $storage = $this->entityTypeManager()->getStorage('application');
    self::assertTrue($storage->loadUnchanged($keep->id())->isEmailConfirmed());
    self::assertNull($storage->loadUnchanged($remove->id()));
  }

  /**
   * Tests first claim, replay at expiry, and generic token rejection.
   */
  public function testConfirmationResponseUsesOnlyTheTokenApplication(): void {
    $jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Musterstadt',
      'field_slug' => 'musterstadt',
    ]);
    $organisation = $this->createGroup([
      'type' => 'org',
      'label' => 'Musteramt',
      'field_slug' => 'musteramt',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $other_jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Beispielstadt',
      'field_slug' => 'beispielstadt',
    ]);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $token = str_repeat('A', 64);
    $other_token = str_repeat('B', 64);
    $application = $this->createApplication($token, $now, 'MST-2026-00001', [
      'field_jurisdiction' => $jurisdiction->id(),
      'field_organisation' => $organisation->id(),
    ]);
    $this->createApplication($other_token, $now, 'BST-2026-00002', [
      'field_jurisdiction' => $other_jurisdiction->id(),
    ]);
    $controller = EmailConfirmationController::create($this->container);
    $context = [
      'referenceNumber' => 'MST-2026-00001',
      'jurisdictionSlug' => 'musterstadt',
      'organisationSlug' => 'musteramt',
      'receipt' => [
        'referenceNumber' => 'MST-2026-00001',
        'formTitle' => 'Bestätigungsformular',
        'submittedAt' => '2026-11-21T13:24:05Z',
        'jurisdictionName' => 'Musterstadt',
        'organisationName' => 'Musteramt',
      ],
    ];
    $this->assertSame(['status' => 'confirmed'] + $context, $this->confirm($controller, $token, 200));
    $this->assertSame(['status' => 'already_confirmed'] + $context, $this->confirm($controller, $token, 200));

    // A valid token for another application resolves only that application,
    // even with the first application's reference and an unrelated URL hint.
    $this->assertSame([
      'status' => 'confirmed',
      'referenceNumber' => 'BST-2026-00002',
      'jurisdictionSlug' => 'beispielstadt',
      'receipt' => [
        'referenceNumber' => 'BST-2026-00002',
        'formTitle' => 'Bestätigungsformular',
        'submittedAt' => '2026-11-21T13:24:05Z',
        'jurisdictionName' => 'Beispielstadt',
        'organisationName' => NULL,
      ],
    ], $this->confirm($controller, $other_token, 200));

    $legacy_token = str_repeat('D', 64);
    $legacy = $this->createApplication($legacy_token, $now, 'BST-2026-00003', [
      'field_jurisdiction' => $other_jurisdiction->id(),
    ]);
    $this->container->get('database')->update('application')
      ->fields(['field_receipt_form_title' => NULL])
      ->condition('id', $legacy->id())
      ->execute();
    $this->assertSame([
      'status' => 'confirmed',
      'referenceNumber' => 'BST-2026-00003',
      'jurisdictionSlug' => 'beispielstadt',
      'receipt' => NULL,
    ], $this->confirm($controller, $legacy_token, 200));

    $invalid = ['error' => ['code' => 'confirmation.invalid']];
    $this->assertSame($invalid, $this->confirm($controller, str_repeat('C', 64), 404));
    $this->assertSame($invalid, $this->confirm($controller, 'malformed', 404));
    $this->container->get('database')->update('application')
      ->fields(['field_email_confirmation_expires' => $now - 1])
      ->condition('id', $application->id())
      ->execute();
    $this->assertSame($invalid, $this->confirm($controller, $token, 404));
  }

  /**
   * Stores a pending application with an exact expiry timestamp.
   */
  private function createApplication(string $token, int $expiry, string $reference, array $scope): ApplicationInterface {
    $form = $this->entityTypeManager()->getStorage('form_schema')->create($scope + [
      'label' => 'Bestätigungsformular',
      'field_schema' => json_encode([
        'title' => 'Bestätigungsformular',
        'sections' => [
          [
            'id' => 'main',
            'title' => 'Angaben',
            'fields' => [
              [
                'id' => 'message',
                'type' => 'text',
                'label' => 'Nachricht',
                'privacy' => ['kind' => 'not_personal'],
              ],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR),
      'field_publication_scope' => 'internet',
      'field_workflow_status' => 'published',
      'status' => TRUE,
    ]);
    assert($form instanceof FormSchemaInterface);
    $form->save();
    $application = $this->entityTypeManager()->getStorage('application')->create($scope + [
      'field_schema' => $form->id(),
      'field_reference_number' => $reference,
      'field_data' => '{"message":"fixture-only"}',
      'field_applicant_email' => 'antrag@example.org',
      'field_email_confirmed' => FALSE,
      'field_email_confirmation_token_hash' => hash('sha256', $token),
      'field_email_confirmation_expires' => $expiry,
      'created' => strtotime('2026-11-21T13:24:05Z'),
      'status' => TRUE,
    ]);
    $application->save();
    $form->set('label', 'Späterer Titel')->save();
    assert($application instanceof ApplicationInterface);
    return $application;
  }

  /**
   * Calls the controller with untrusted scope hints and checks cache headers.
   */
  private function confirm(EmailConfirmationController $controller, string $token, int $expectedStatus): array {
    $request = Request::create(
      '/api/v1/public/applications/confirm',
      'POST',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: json_encode([
        'token' => $token,
        'referenceNumber' => 'MST-2026-00001',
        'jurisdictionSlug' => 'unzugehoerig',
        'organisationSlug' => 'unzugehoerig',
      ], JSON_THROW_ON_ERROR),
    );
    $response = $controller->confirm($request);
    $this->assertSame($expectedStatus, $response->getStatusCode());
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    return json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
  }

}
