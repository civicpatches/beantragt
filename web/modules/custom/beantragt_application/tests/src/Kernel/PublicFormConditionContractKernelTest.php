<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Controller\PublicApplicationApiController;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ApplicationEventReadState;
use Drupal\beantragt_application\Service\ApplicationMessageReadState;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_schema\Controller\PublicFormApiController;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The public form projection and public submission agree on conditions.
 *
 * A client that follows only GET /api/v1/forms/{uuid} shows, hides and
 * requires exactly the fields that POST /api/v1/applications accepts.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class PublicFormConditionContractKernelTest extends GroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth', 'datetime', 'file', 'jsonapi', 'json_form_widget',
    'serialization', 'beantragt_schema', 'beantragt_workflow',
    'beantragt_workflow_status', 'beantragt_application', 'beantragt_group',
    'beantragt_roles_api',
  ];

  /**
   * Original environment settings.
   *
   * @var array<string, string|false>
   */
  private array $originalEnv = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    foreach ([
      'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY' => str_repeat('k', 32),
      'NUXT_DRUPAL_SERVICE_USER' => 'nuxt_service',
      'NUXT_DRUPAL_SERVICE_PASSWORD' => 'test-secret',
    ] as $name => $value) {
      $this->originalEnv[$name] = getenv($name);
      putenv($name . '=' . $value);
    }
    parent::setUp();
    $this->installConfig(['user', 'beantragt_group', 'beantragt_application']);
    // The submitted address is not proven here, so every case gets a link.
    $this->config('beantragt_group.settings')->set('frontend_base_url', 'https://portal.example')->save();
    foreach (['file', 'form_schema', 'workflow_status', 'application', 'application_attachment'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('beantragt_application', [
      'beantragt_ref_sequence',
      ProtectedAccessLog::TABLE,
      ApplicationMessageReadState::TABLE,
      ApplicationEventReadState::RECEIPTS_TABLE,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->originalEnv as $name => $value) {
      putenv($value === FALSE ? $name : $name . '=' . $value);
    }
    parent::tearDown();
  }

  /**
   * Cross-section and unpublished dependencies resolve alike on both sides.
   *
   * A saved definition only holds public field types with labels in titled
   * sections, so an unpublished dependency is one that names no field, for
   * example a question removed after the condition was written.
   */
  public function testProjectionAndSubmissionAgreeOnConditions(): void {
    $setup_account = $this->createUser(['bypass beantragt group scope', 'administer application entities']);
    $citizen = $this->createUser(['view own application entities']);
    $this->setCurrentUser($setup_account);
    $workspace = $this->createGroup(['type' => 'jur', 'label' => 'Test jurisdiction']);
    $office = $this->createGroup(['type' => 'org', 'field_jurisdiction' => $workspace->id()]);
    $this->entityTypeManager()->getStorage('workflow_status')->create([
      'label' => 'Received',
      'field_group' => ['target_id' => $office->id()],
      'field_machine_name' => 'received',
      'field_is_default' => TRUE,
      'field_semantic_flags' => [['value' => 'received']],
    ])->save();
    $form = $this->entityTypeManager()->getStorage('form_schema')->create([
      'label' => 'Synthetic condition form',
      'status' => TRUE,
      'field_workflow_status' => 'published',
      'field_publication_scope' => 'internet',
      'field_jurisdiction' => $workspace->id(),
      'field_organisation' => $office->id(),
      'field_group' => $office->id(),
      'field_schema' => json_encode([
        'title' => 'Synthetic condition form',
        'sections' => [
          [
            'id' => 'start',
            'title' => 'Start',
            'fields' => [
              ['id' => 'kind', 'type' => 'select', 'label' => 'Kind', 'required' => TRUE, 'options' => ['A', 'B']],
            ],
          ],
          [
            'id' => 'details',
            'title' => 'Details',
            'fields' => [
              [
                'id' => 'reason_a',
                'type' => 'textarea',
                'label' => 'Reason for A',
                'required' => TRUE,
                'conditionalOn' => ['fieldId' => 'kind', 'value' => 'A'],
              ],
              [
                'id' => 'contact_time',
                'type' => 'text',
                'label' => 'Contact time',
                'required' => TRUE,
                // The editor removed the question this field depended on.
                'conditionalOn' => ['fieldId' => 'removed_question', 'value' => 'callback'],
              ],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR),
    ]);
    $form->save();
    $this->assertInstanceOf(FormSchemaInterface::class, $form);

    // The projection keeps the cross-section condition and publishes the
    // field gated by an unpublished dependency without a condition.
    $projection = PublicFormApiController::create($this->container)->getForm(
      Request::create('/api/v1/forms/' . $form->uuid()),
      (string) $form->uuid(),
    );
    $this->assertSame(200, $projection->getStatusCode(), (string) $projection->getContent());
    $sections = $this->body($projection)['data']['schema']['sections'];
    $this->assertSame(['kind'], array_column($sections[0]['fields'], 'id'));
    $this->assertSame([
      'id' => 'reason_a',
      'type' => 'textarea',
      'label' => 'Reason for A',
      'required' => TRUE,
      'conditionalOn' => ['fieldId' => 'kind', 'value' => 'A'],
    ], $sections[1]['fields'][0]);
    $this->assertSame([
      'id' => 'contact_time',
      'type' => 'text',
      'label' => 'Contact time',
      'required' => TRUE,
    ], $sections[1]['fields'][1]);

    $this->setCurrentUser($citizen);
    $submit = PublicApplicationApiController::create($this->container);

    // Condition false: the hidden answer is dropped, not required.
    $accepted = $submit->createApplication($this->submission($form, $citizen->uuid(), [
      'kind' => 'B',
      'reason_a' => 'Not asked for B',
      'contact_time' => 'Mornings',
    ]));
    $this->assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    $stored = $this->storedData($this->body($accepted)['data']['id']);
    $this->assertSame('B', $stored['kind']);
    $this->assertSame('Mornings', $stored['contact_time']);
    $this->assertArrayNotHasKey('reason_a', $stored);

    // Condition true across sections: the shown field is required.
    $missing_reason = $submit->createApplication($this->submission($form, $citizen->uuid(), [
      'kind' => 'A',
      'contact_time' => 'Mornings',
    ]));
    $this->assertSame(422, $missing_reason->getStatusCode(), (string) $missing_reason->getContent());
    $this->assertSame(['field' => 'reason_a', 'issue' => 'required'], $this->body($missing_reason)['error']['details']);

    // The unpublished dependency is not enforced: the field the projection
    // shows unconditionally is required and its answer is kept.
    $missing_time = $submit->createApplication($this->submission($form, $citizen->uuid(), [
      'kind' => 'A',
      'reason_a' => 'Asked for A',
    ]));
    $this->assertSame(422, $missing_time->getStatusCode(), (string) $missing_time->getContent());
    $this->assertSame(['field' => 'contact_time', 'issue' => 'required'], $this->body($missing_time)['error']['details']);

    $complete = $submit->createApplication($this->submission($form, $citizen->uuid(), [
      'kind' => 'A',
      'reason_a' => 'Asked for A',
      'contact_time' => 'Evenings',
    ]));
    $this->assertSame(201, $complete->getStatusCode(), (string) $complete->getContent());
    $stored = $this->storedData($this->body($complete)['data']['id']);
    $this->assertSame('Asked for A', $stored['reason_a']);
    $this->assertSame('Evenings', $stored['contact_time']);
  }

  /**
   * Builds a trusted first-party submission request.
   *
   * @param \Drupal\beantragt_schema\Entity\FormSchemaInterface $form
   *   Public form.
   * @param string $owner_uuid
   *   Citizen account UUID.
   * @param array<string, mixed> $answers
   *   Submitted answers.
   */
  private function submission(FormSchemaInterface $form, string $owner_uuid, array $answers): Request {
    return Request::create('/api/v1/applications', 'POST', server: [
      'HTTP_X_BEANTRAGT_SERVICE_AUTHORIZATION' => 'Basic ' . base64_encode('nuxt_service:test-secret'),
      'CONTENT_TYPE' => 'application/json',
    ], content: json_encode([
      'data' => [
        'type' => 'application',
        'attributes' => [
          'formId' => $form->uuid(),
          'ownerUuid' => $owner_uuid,
          'consentAccepted' => TRUE,
          'locale' => 'de',
          'data' => $answers,
          'identity' => ['fullName' => 'Fictional Applicant', 'email' => 'applicant@example.org'],
        ],
      ],
    ], JSON_THROW_ON_ERROR));
  }

  /**
   * Returns the stored answers of a submitted application.
   *
   * @return array<string, mixed>
   *   Revealed application data.
   */
  private function storedData(string $uuid): array {
    $applications = $this->entityTypeManager()->getStorage('application')->loadByProperties(['uuid' => $uuid]);
    $application = reset($applications);
    $this->assertInstanceOf(ApplicationInterface::class, $application);
    return $this->container->get('beantragt_application.data_protection')->revealDataJson($application->getData());
  }

  /**
   * Decodes a controller response.
   *
   * @return array<string, mixed>
   *   Decoded body.
   */
  private function body(JsonResponse $response): array {
    return json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
