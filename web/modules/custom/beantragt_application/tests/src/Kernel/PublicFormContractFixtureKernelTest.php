<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Controller\PublicApplicationApiController;
use Drupal\beantragt_application\Entity\ApplicationAttachmentInterface;
use Drupal\beantragt_application\Service\ApplicationEventReadState;
use Drupal\beantragt_application\Service\ApplicationMessageReadState;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_schema\Controller\PublicFormApiController;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\beantragt_schema\Service\PublicFieldContract;
use Drupal\Core\File\FileExists;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

/**
 * Checks the public form API against the published v1 OpenAPI contract.
 *
 * Forms are content, the contract is about shapes. The test therefore builds
 * its own synthetic form that uses every public field type and rule instead
 * of relying on demo forms, reads it through the real controllers and
 * validates the responses with the prepared public contract that the docs
 * publish (tests/fixtures/openapi, see the README there).
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class PublicFormContractFixtureKernelTest extends GroupKernelTestBase {

  use NativePrivateFilesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth', 'datetime', 'file', 'jsonapi', 'json_form_widget',
    'serialization', 'beantragt_schema', 'beantragt_workflow',
    'beantragt_workflow_status', 'beantragt_application', 'beantragt_group',
    'beantragt_roles_api', 'beantragt_private_files', 'beantragt_compute',
  ];

  /**
   * Base URI under which the contract document is registered.
   */
  private const CONTRACT_ID = 'https://contract.beantragt.invalid/openapi/beantragt-backend-v1.json';

  /**
   * Claim token shared by the fixture attachments.
   */
  private const CLAIM_TOKEN = 'ContractFixtureClaimTokenAbcdefghijklmnopqrstuv';

  /**
   * Original environment settings.
   *
   * @var array<string, string|false>
   */
  private array $originalEnv = [];

  /**
   * Parsed contract document.
   */
  private object $contract;

  /**
   * Validator with the contract document registered.
   */
  private CompliantValidator $validator;

  /**
   * The synthetic public form.
   */
  private FormSchemaInterface $form;

  /**
   * Counter that keeps flood identifiers and file names unique.
   */
  private int $requestCount = 0;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    foreach ([
      'NUXT_DRUPAL_SERVICE_USER' => 'nuxt_service',
      'NUXT_DRUPAL_SERVICE_PASSWORD' => 'test-secret',
    ] as $name => $value) {
      $this->originalEnv[$name] = getenv($name);
      putenv($name . '=' . $value);
    }
    parent::setUp();
    $this->prepareNativePrivateFiles();
    $this->container->get('stream_wrapper_manager')->register();
    $this->installConfig(['user', 'beantragt_group', 'beantragt_application']);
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

    $contract = Yaml::parseFile(
      dirname(__DIR__, 2) . '/fixtures/openapi/beantragt-backend-v1.public.yaml',
      Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE,
    );
    $this->assertInstanceOf(\stdClass::class, $contract);
    $this->assertSame('3.1.0', $contract->openapi);
    $this->contract = $contract;
    $this->validator = new CompliantValidator(NULL, 20, FALSE);
    // OpenAPI 3.1 schemas are JSON Schema 2020-12 without a $schema keyword.
    $this->validator->parser()->setDefaultDraftVersion('2020-12');
    $this->validator->resolver()->registerRaw($contract, self::CONTRACT_ID);

    $this->container->get('module_handler')->loadInclude('beantragt_group', 'install');
    _beantragt_group_ensure_slug_field($this->entityTypeManager());
    // Anonymous v1 submissions are owned by the service account until the
    // applicant confirms the email address.
    $this->createRole([], 'service_account');
    $this->createUser([], 'nuxt_service')->addRole('service_account')->save();
    // The confirmation link mailed to an anonymous applicant needs the UI.
    $this->config('beantragt_group.settings')->set('frontend_base_url', 'https://forms.example.org')->save();

    $this->setCurrentUser($this->createUser(['bypass beantragt group scope', 'administer application entities']));
    $jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Contract fixture jurisdiction',
      'field_slug' => 'contract-fixture',
    ]);
    $office = $this->createGroup([
      'type' => 'org',
      'label' => 'Contract fixture office',
      'field_slug' => 'contract-fixture-office',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $this->entityTypeManager()->getStorage('workflow_status')->create([
      'label' => 'Received',
      'field_group' => ['target_id' => $office->id()],
      'field_machine_name' => 'received',
      'field_is_default' => TRUE,
      'field_semantic_flags' => [['value' => 'received']],
    ])->save();
    $this->form = $this->createFixtureForm($jurisdiction, $office);
    $this->setCurrentUser(new AnonymousUserSession());
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->cleanNativePrivateFiles();
    foreach ($this->originalEnv as $name => $value) {
      putenv($value === FALSE ? $name : $name . '=' . $value);
    }
    parent::tearDown();
  }

  /**
   * The list and detail responses match the published response schemas.
   */
  public function testProjectionMatchesPublishedContract(): void {
    $field_types = [];
    foreach ($this->storedSchema()['sections'] as $section) {
      foreach ($section['fields'] as $field) {
        $field_types[$field['type']] = TRUE;
      }
    }
    $published_types = $this->contract->components->schemas->PublicFormFieldV1->properties->type->enum;
    $this->assertEqualsCanonicalizing(PublicFieldContract::FIELD_TYPES, $published_types, 'The contract lists exactly the public field types.');
    $this->assertEqualsCanonicalizing(PublicFieldContract::FIELD_TYPES, array_keys($field_types), 'The fixture form uses every public field type.');

    $forms = PublicFormApiController::create($this->container);
    $list = $forms->listJurisdictionForms(Request::create('/api/v1/jurisdictions/contract-fixture/forms'), 'contract-fixture');
    $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
    $this->assertMatchesContract($list, '/api/v1/jurisdictions/{slug}/forms', 'get');
    $summaries = $this->body($list)['data'];
    $this->assertSame([(string) $this->form->uuid()], array_column($summaries, 'id'));
    $this->assertSame([
      'de' => ['title' => 'Vertragsformular', 'description' => 'Deckt jeden öffentlichen Feldtyp ab.'],
      'en' => ['title' => 'Contract form'],
    ], $summaries[0]['i18n']);

    $detail = $forms->getForm(Request::create('/api/v1/forms/' . $this->form->uuid()), (string) $this->form->uuid());
    $this->assertSame(200, $detail->getStatusCode(), (string) $detail->getContent());
    $this->assertMatchesContract($detail, '/api/v1/forms/{form_schema_uuid}', 'get');

    $fields = [];
    $sections = [];
    foreach ($this->body($detail)['data']['schema']['sections'] as $section) {
      $sections[$section['id']] = $section;
      foreach ($section['fields'] as $field) {
        $fields[$field['id']] = $field;
      }
    }
    $this->assertSame(['applicant', 'details', 'location', 'household', 'evidence'], array_keys($sections));
    $this->assertSame('Covers every public field type and rule.', $this->body($detail)['data']['schema']['description']);
    $this->assertSame('Who applies.', $sections['applicant']['description']);
    $this->assertSame([
      'de' => ['title' => 'Antragsteller', 'description' => 'Wer beantragt.'],
      'en' => ['title' => 'Applicant'],
    ], $sections['applicant']['i18n']);
    $this->assertTrue($sections['household']['repeatable']);
    $this->assertSame(3, $sections['household']['maxInstances']);
    $this->assertSame([
      [
        'id' => 'site',
        'fields' => [
          'street' => 'site_street',
          'houseNumber' => 'site_number',
          'postcode' => 'site_postcode',
          'city' => 'site_city',
        ],
        'autocomplete' => TRUE,
        'map' => FALSE,
        'boundary' => 'off',
        'label' => 'Site address',
      ],
    ], $sections['location']['addressGroups']);

    $this->assertSame('person.full_name', $fields['full_name']['crm_key']);
    $this->assertSame(['kind' => 'identity'], $fields['full_name']['privacy']);
    $this->assertSame(['de' => ['label' => 'Vollständiger Name'], 'en' => ['label' => 'Full name']], $fields['full_name']['i18n']);
    $this->assertSame('person.email', $fields['email']['crm_key']);
    $this->assertSame('person.phone', $fields['phone']['crm_key']);
    $this->assertTrue($fields['tax_number']['sensitive']);
    $this->assertSame(['kind' => 'financial'], $fields['tax_number']['privacy']);
    $this->assertSame(['pattern' => '^[A-Z]{2}-[0-9]{4}$'], $fields['code']['validation']);
    $this->assertSame(['pattern' => '^\d{2}\/\d{2}$'], $fields['period']['validation'], 'An escaped slash is published unchanged.');
    $this->assertSame(['pattern' => '^5'], $fields['postal']['validation']);
    $this->assertSame(['minLength' => 5, 'maxLength' => 50], $fields['note']['validation']);
    $this->assertSame(['min' => 1, 'max' => 10, 'step' => 1], $fields['count']['validation']);
    $this->assertArrayNotHasKey('computed', $fields['count']);
    $this->assertTrue($fields['count']['required']);
    $this->assertSame([
      'id' => 'internal_tier',
      'type' => 'text',
      'label' => 'Tier',
      'required' => FALSE,
      'privacy' => ['kind' => 'other_personal'],
      'computed' => TRUE,
      'conditionalOn' => ['fieldId' => 'consent', 'value' => FALSE],
    ], $fields['internal_tier']);
    $this->assertSame(['de' => ['label' => 'Art', 'options' => ['A' => 'Art A', 'B' => 'Art B']]], $fields['kind']['i18n']);
    $this->assertArrayNotHasKey('options', $fields['legacy_choice']);
    $this->assertSame(['autocomplete' => TRUE, 'map' => TRUE, 'boundary' => 'advisory'], $fields['address']['widget']);
    $this->assertSame(['fieldId' => 'kind', 'value' => 'B'], $fields['kind_b_reason']['conditionalOn']);
    $this->assertSame(['fieldId' => 'consent', 'value' => TRUE], $fields['consent_detail']['conditionalOn']);
    $this->assertSame(['fieldId' => 'channel', 'value' => 'mail'], $fields['site_note']['conditionalOn']);
    $this->assertArrayNotHasKey('conditionalOn', $fields['callback_time'], 'A dangling dependency is not published.');
    $this->assertSame(['maxFiles' => 1, 'maxSizeBytes' => 64], $fields['proof']['validation']);
    $this->assertSame(['maxFiles' => 2, 'maxSizeBytes' => 2048], $fields['extra_docs']['validation']);
    $this->assertSame(['maxFiles' => 5, 'maxSizeBytes' => 10485760], $fields['photo']['validation']);

    // Negative controls: the contract must reject shapes it does not
    // declare, or a passing validation above proves nothing.
    $schema_pointer = $this->responseSchemaPointer('/api/v1/forms/{form_schema_uuid}', 'get', '200');
    $mutations = [
      'unknown form key' => static function (object $body): void {
        $body->data->unexpected = TRUE;
      },
      'unknown section key' => static function (object $body): void {
        $body->data->schema->sections[0]->unexpected = TRUE;
      },
      'unknown field key' => static function (object $body): void {
        $body->data->schema->sections[0]->fields[0]->unexpected = TRUE;
      },
      'unknown field type' => static function (object $body): void {
        $body->data->schema->sections[0]->fields[0]->type = 'signature';
      },
      'exposed computation' => static function (object $body): void {
        $field = $body->data->schema->sections[0]->fields[0];
        $field->computed = (object) ['fn' => 'approvalTier', 'args' => ['count']];
        $field->required = FALSE;
      },
      'required computed answer' => static function (object $body): void {
        $field = $body->data->schema->sections[0]->fields[0];
        $field->computed = TRUE;
        $field->required = TRUE;
      },
      'non-numeric file limit' => static function (object $body): void {
        $body->data->schema->sections[0]->fields[0]->validation = (object) ['maxFileSizeBytes' => 'large'];
      },
    ];
    foreach ($mutations as $label => $mutate) {
      $body = json_decode((string) $detail->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
      $mutate($body);
      $this->assertFalse($this->validator->validate($body, $this->schemaUri($schema_pointer))->isValid(), 'The contract rejects: ' . $label . '.');
    }
  }

  /**
   * Each public field rule returns its documented 422 issue code.
   */
  public function testSubmissionRulesReturnDocumentedIssues(): void {
    $submit = PublicApplicationApiController::create($this->container);

    $request = $this->submission($this->baselineAnswers(), 'baseline@example.org');
    $this->assertRequestMatchesContract($request);
    $accepted = $submit->createApplication($request);
    $this->assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    $this->assertMatchesContract($accepted, '/api/v1/applications', 'post');
    $applications = $this->entityTypeManager()->getStorage('application')->loadMultiple();
    $saved = reset($applications);
    $this->assertSame('team_lead', json_decode($saved->getData(), TRUE)['internal_tier']);

    $cases = [
      'unchecked required checkbox' => [['consent' => FALSE], 'consent', 'required'],
      'missing required checkbox' => [['consent' => NULL], 'consent', 'required'],
      'hidden calculation controls a required answer' => [['tier_reason' => NULL], 'tier_reason', 'required'],
      'missing required date' => [['start_date' => NULL], 'start_date', 'required'],
      'required field behind a dangling dependency' => [['callback_time' => NULL], 'callback_time', 'required'],
      'shown by a condition in the same section' => [['kind' => 'B'], 'kind_b_reason', 'required'],
      'shown by a condition in another section' => [['channel' => 'mail'], 'site_note', 'required'],
      'invalid email' => [['email' => 'not-an-email'], 'email', 'format'],
      'custom pattern on a field with a built-in format' => [['postal' => '12345'], 'postal', 'format'],
      'value outside the options' => [['kind' => 'C'], 'kind', 'option'],
      'choice field without options' => [['legacy_choice' => 'anything'], 'legacy_choice', 'options_missing'],
      'text too short' => [['note' => 'abc'], 'note', 'minLength'],
      'text too long' => [['note' => str_repeat('x', 51)], 'note', 'maxLength'],
      'custom pattern' => [['code' => 'ab-12'], 'code', 'pattern'],
      'custom pattern with an escaped slash' => [['period' => '03-26'], 'period', 'pattern'],
      'number below min' => [['count' => 0], 'count', 'min'],
      'number above max' => [['count' => 11], 'count', 'max'],
      'number off step' => [['count' => '2.5'], 'count', 'step'],
      'not a number' => [['count' => '3sdsdsds'], 'count', 'number_format'],
      'ambiguous decimal separator' => [['count' => '1.234'], 'count', 'number_ambiguous'],
      'invalid calendar date' => [['start_date' => '2026-02-30'], 'start_date', 'date'],
    ];
    $issues = [];
    foreach ($cases as $label => [$changes, $field, $issue]) {
      $answers = $this->baselineAnswers();
      foreach ($changes as $key => $value) {
        if ($value === NULL) {
          unset($answers[$key]);
        }
        else {
          $answers[$key] = $value;
        }
      }
      $response = $submit->createApplication($this->submission($answers, 'rejected@example.org'));
      $this->assertSame(422, $response->getStatusCode(), $label . ': ' . $response->getContent());
      $this->assertMatchesContract($response, '/api/v1/applications', 'post');
      $error = $this->body($response)['error'];
      $this->assertSame('application.validation_failed', $error['code'], $label);
      $this->assertSame(['field' => $field, 'issue' => $issue], $error['details'], $label);
      $issues[$issue] = TRUE;
    }

    // Negative control: an undocumented issue code fails the 422 schema.
    $body = json_decode((string) $response->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
    $body->error->details->issue = 'undocumented';
    $pointer = $this->responseSchemaPointer('/api/v1/applications', 'post', '422');
    $this->assertFalse($this->validator->validate($body, $this->schemaUri($pointer))->isValid(), 'The contract rejects an undocumented issue code.');

    $documented = $this->contract->components->responses->PublicUnprocessableNoStore->content->{'application/json'}
      ->schema->allOf[1]->properties->error->properties->details->properties->issue->enum;
    $this->assertEqualsCanonicalizing($documented, array_keys($issues), 'Every documented issue code is produced, and no other.');
  }

  /**
   * File limits from validation and from the field return documented errors.
   */
  public function testFileLimitsReturnDocumentedErrors(): void {
    $submit = PublicApplicationApiController::create($this->container);
    $cases = [
      'validation.maxFiles' => ['proof', [8, 8], 'attachment.too_many_for_field'],
      'validation.maxSizeBytes' => ['proof', [65], 'attachment.file_too_large'],
      'field-level maxFiles' => ['extra_docs', [8, 8, 8], 'attachment.too_many_for_field'],
      'field-level maxFileSizeBytes' => ['extra_docs', [2049], 'attachment.file_too_large'],
    ];
    foreach ($cases as $label => [$field, $sizes, $code]) {
      $claims = [];
      foreach ($sizes as $size) {
        $claims[] = $this->claim($this->attachment($field, $size));
      }
      $response = $submit->createApplication($this->submission($this->baselineAnswers(), 'rejected@example.org', $claims));
      $this->assertSame(413, $response->getStatusCode(), $label . ': ' . $response->getContent());
      $this->assertMatchesContract($response, '/api/v1/applications', 'post');
      $error = $this->body($response)['error'];
      $this->assertSame($code, $error['code'], $label);
      $this->assertSame($field, $error['details']['field'], $label);
    }

    $request = $this->submission($this->baselineAnswers(), 'files@example.org', [
      $this->claim($this->attachment('proof', 64)),
      $this->claim($this->attachment('extra_docs', 2048)),
      $this->claim($this->attachment('extra_docs', 16)),
    ]);
    $this->assertRequestMatchesContract($request);
    $accepted = $submit->createApplication($request);
    $this->assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    $this->assertMatchesContract($accepted, '/api/v1/applications', 'post');
  }

  /**
   * Creates the synthetic form that covers every public field type and rule.
   */
  private function createFixtureForm(GroupInterface $jurisdiction, GroupInterface $office): FormSchemaInterface {
    $form = $this->entityTypeManager()->getStorage('form_schema')->create([
      'label' => 'Contract form',
      'status' => TRUE,
      'field_workflow_status' => 'published',
      'field_publication_scope' => 'internet',
      'field_jurisdiction' => $jurisdiction->id(),
      'field_organisation' => $office->id(),
      'field_group' => $office->id(),
      'field_schema' => json_encode($this->fixtureSchema(), JSON_THROW_ON_ERROR),
    ]);
    $form->save();
    $this->assertInstanceOf(FormSchemaInterface::class, $form);
    return $form;
  }

  /**
   * Returns the stored definition of the synthetic form.
   *
   * @return array<string, mixed>
   *   Form schema definition.
   */
  private function fixtureSchema(): array {
    $schema = [
      'title' => 'Contract form',
      'description' => 'Covers every public field type and rule.',
      'i18n' => [
        'de' => ['title' => 'Vertragsformular', 'description' => 'Deckt jeden öffentlichen Feldtyp ab.'],
        'en' => ['title' => 'Contract form'],
      ],
      'sections' => [
        [
          'id' => 'applicant',
          'title' => 'Applicant',
          'description' => 'Who applies.',
          'i18n' => [
            'de' => ['title' => 'Antragsteller', 'description' => 'Wer beantragt.'],
            'en' => ['title' => 'Applicant'],
          ],
          'fields' => [
            [
              'id' => 'full_name',
              'type' => 'text',
              'label' => 'Full name',
              'required' => TRUE,
              'crm_key' => 'person.full_name',
              'privacy' => ['kind' => 'identity'],
              'i18n' => ['de' => ['label' => 'Vollständiger Name'], 'en' => ['label' => 'Full name']],
            ],
            [
              'id' => 'email',
              'type' => 'email',
              'label' => 'Email',
              'required' => TRUE,
              'crm_key' => 'person.email',
              'privacy' => ['kind' => 'contact'],
            ],
            [
              'id' => 'phone',
              'type' => 'tel',
              'label' => 'Phone',
              'crm_key' => 'person.phone',
              'privacy' => ['kind' => 'contact'],
            ],
            [
              'id' => 'tax_number',
              'type' => 'text',
              'label' => 'Tax number',
              'format' => 'tax_id',
              'sensitive' => TRUE,
              'privacy' => ['kind' => 'financial'],
            ],
            [
              'id' => 'code',
              'type' => 'text',
              'label' => 'Case code',
              'required' => TRUE,
              'validation' => ['pattern' => '^[A-Z]{2}-[0-9]{4}$'],
            ],
            [
              'id' => 'period',
              'type' => 'text',
              'label' => 'Period (MM/YY)',
              'validation' => ['pattern' => '^\d{2}\/\d{2}$'],
            ],
            [
              'id' => 'postal',
              'type' => 'text',
              'label' => 'Postal code',
              'format' => 'postal_code',
              'validation' => ['pattern' => '^5'],
            ],
            [
              'id' => 'note',
              'type' => 'textarea',
              'label' => 'Note',
              'placeholder' => 'A short note',
              'validation' => ['minLength' => 5, 'maxLength' => 50],
              'i18n' => ['de' => ['label' => 'Notiz', 'placeholder' => 'Eine kurze Notiz']],
            ],
          ],
        ],
        [
          'id' => 'details',
          'title' => 'Details',
          'fields' => [
            [
              'id' => 'count',
              'type' => 'number',
              'label' => 'Count',
              'required' => TRUE,
              'validation' => ['min' => 1, 'max' => 10, 'step' => 1],
            ],
            ['id' => 'start_date', 'type' => 'date', 'label' => 'Start date', 'required' => TRUE],
            [
              'id' => 'kind',
              'type' => 'select',
              'label' => 'Kind',
              'required' => TRUE,
              'options' => ['A', 'B'],
              'i18n' => ['de' => ['label' => 'Art', 'options' => ['A' => 'Art A', 'B' => 'Art B']]],
            ],
            [
              'id' => 'kind_b_reason',
              'type' => 'textarea',
              'label' => 'Reason for B',
              'required' => TRUE,
              'conditionalOn' => ['fieldId' => 'kind', 'value' => 'B'],
            ],
            ['id' => 'legacy_choice', 'type' => 'select', 'label' => 'Legacy choice'],
            ['id' => 'channel', 'type' => 'radio', 'label' => 'Channel', 'options' => ['mail', 'phone']],
            ['id' => 'consent', 'type' => 'checkbox', 'required' => TRUE, 'label' => 'I agree to be contacted'],
            [
              'id' => 'internal_tier',
              'type' => 'text',
              'label' => 'Tier',
              'required' => TRUE,
              'computed' => ['fn' => 'approvalTier', 'args' => ['count']],
              'conditionalOn' => ['fieldId' => 'consent', 'value' => FALSE],
            ],
            [
              'id' => 'tier_reason',
              'type' => 'text',
              'label' => 'Reason',
              'required' => TRUE,
              'conditionalOn' => ['fieldId' => 'internal_tier', 'value' => 'team_lead'],
            ],
            [
              'id' => 'consent_detail',
              'type' => 'text',
              'label' => 'Preferred contact hours',
              'conditionalOn' => ['fieldId' => 'consent', 'value' => TRUE],
            ],
            ['id' => 'topics', 'type' => 'checkbox', 'label' => 'Topics', 'options' => ['noise', 'waste']],
            [
              'id' => 'address',
              'type' => 'address',
              'label' => 'Postal address',
              'crm_key' => 'person.address',
              'privacy' => ['kind' => 'contact'],
              'widget' => ['autocomplete' => TRUE, 'map' => TRUE, 'boundary' => 'advisory'],
            ],
          ],
        ],
        [
          'id' => 'location',
          'title' => 'Location',
          'addressGroups' => [
            [
              'id' => 'site',
              'label' => 'Site address',
              'fields' => [
                'street' => 'site_street',
                'houseNumber' => 'site_number',
                'postcode' => 'site_postcode',
                'city' => 'site_city',
              ],
              'autocomplete' => TRUE,
              'map' => FALSE,
              'boundary' => 'off',
            ],
          ],
          'fields' => [
            ['id' => 'site_street', 'type' => 'text', 'label' => 'Street'],
            ['id' => 'site_number', 'type' => 'text', 'label' => 'Number'],
            ['id' => 'site_postcode', 'type' => 'text', 'label' => 'Postcode'],
            ['id' => 'site_city', 'type' => 'text', 'label' => 'City'],
            [
              'id' => 'site_note',
              'type' => 'textarea',
              'label' => 'How to reach the site by mail',
              'required' => TRUE,
              'conditionalOn' => ['fieldId' => 'channel', 'value' => 'mail'],
            ],
            [
              'id' => 'callback_time',
              'type' => 'text',
              'label' => 'Callback time',
              'required' => TRUE,
              // The editor removed the question this field depended on.
              'conditionalOn' => ['fieldId' => 'removed_question', 'value' => 'callback'],
            ],
          ],
        ],
        [
          'id' => 'household',
          'title' => 'Household members',
          'repeatable' => TRUE,
          'maxInstances' => 3,
          'fields' => [
            ['id' => 'member_name', 'type' => 'text', 'label' => 'Member name'],
          ],
        ],
        [
          'id' => 'evidence',
          'title' => 'Evidence',
          'fields' => [
            [
              'id' => 'proof',
              'type' => 'file',
              'label' => 'Proof',
              'sensitive' => TRUE,
              'privacy' => ['kind' => 'other_personal'],
              'validation' => ['maxFiles' => 1, 'maxSizeBytes' => 64],
            ],
            [
              'id' => 'extra_docs',
              'type' => 'file',
              'label' => 'Further documents',
              'maxFiles' => '2',
              'maxFileSizeBytes' => 2048,
            ],
            ['id' => 'photo', 'type' => 'file', 'label' => 'Photo'],
          ],
        ],
      ],
    ];
    // Publishing requires a privacy class on every field that may hold
    // personal data; the fixture classifies the remaining fields alike.
    foreach ($schema['sections'] as &$section) {
      foreach ($section['fields'] as &$field) {
        $field['privacy'] ??= ['kind' => 'other_personal'];
      }
      unset($field);
    }
    unset($section);
    return $schema;
  }

  /**
   * Returns answers that pass every rule of the synthetic form.
   *
   * @return array<string, mixed>
   *   Submission data.
   */
  private function baselineAnswers(): array {
    return [
      'full_name' => 'Fictional Applicant',
      'email' => 'applicant@example.org',
      'phone' => '+49 30 23125 123',
      'tax_number' => '12345678901',
      'code' => 'AB-1234',
      'period' => '03/26',
      'postal' => '50667',
      'note' => 'A short note',
      'count' => 3,
      'start_date' => '2026-03-01',
      'kind' => 'A',
      'channel' => 'phone',
      'consent' => TRUE,
      'tier_reason' => 'Example',
      'consent_detail' => 'Mornings',
      'topics' => ['noise'],
      'address' => ['street' => 'Musterweg', 'houseNumber' => '1', 'postcode' => '12345', 'city' => 'Musterstadt'],
      'site_street' => 'Musterweg',
      'site_number' => '2',
      'site_postcode' => '12345',
      'site_city' => 'Musterstadt',
      'callback_time' => 'Afternoons',
      'member_name' => 'Fictional Member',
    ];
  }

  /**
   * Builds an anonymous third-party submission request.
   *
   * @param array<string, mixed> $answers
   *   Submitted answers.
   * @param string $email
   *   Identity email; the target flood limit counts per form and email.
   * @param array<int, array<string, string>> $attachments
   *   Attachment claims.
   */
  private function submission(array $answers, string $email, array $attachments = []): Request {
    $attributes = [
      'formId' => $this->form->uuid(),
      'consentAccepted' => TRUE,
      'locale' => 'en',
      'data' => $answers,
      'identity' => ['fullName' => 'Fictional Applicant', 'email' => $email],
    ];
    if ($attachments !== []) {
      $attributes['attachments'] = $attachments;
    }
    // A fresh client address per request keeps the per-client flood limit
    // out of the way; it is not what this test is about.
    $this->requestCount++;
    return Request::create('/api/v1/applications', 'POST', server: [
      'CONTENT_TYPE' => 'application/json',
      'REMOTE_ADDR' => '192.0.2.' . $this->requestCount,
    ], content: json_encode(['data' => ['type' => 'application', 'attributes' => $attributes]], JSON_THROW_ON_ERROR));
  }

  /**
   * Creates an unclaimed, clean upload of the given size for a file field.
   */
  private function attachment(string $field_id, int $size): ApplicationAttachmentInterface {
    $directory = 'private://application_attachments';
    $this->requestCount++;
    $filename = 'fixture-' . $this->requestCount . '.txt';
    $uri = $directory . '/' . $filename;
    $file = $this->container->get('beantragt_private_files.store')->write(str_repeat('x', $size), $uri, FileExists::Error);
    $file->setTemporary();
    $file->save();
    $attachment = $this->entityTypeManager()->getStorage('application_attachment')->create([
      'field_file' => $file->id(),
      'field_schema' => $this->form->id(),
      'field_field_id' => $field_id,
      'field_upload_status' => 'uploaded',
      'field_claim_token_hash' => hash('sha256', self::CLAIM_TOKEN),
      'field_claim_expires' => $this->container->get('datetime.time')->getRequestTime() + 3600,
      'field_scan_status' => 'clean',
      'field_mime_type' => 'text/plain',
      'field_original_filename' => $filename,
      'field_size' => $size,
    ]);
    $attachment->save();
    $this->assertInstanceOf(ApplicationAttachmentInterface::class, $attachment);
    return $attachment;
  }

  /**
   * Builds the claim a client sends for an upload.
   *
   * @return array<string, string>
   *   Attachment claim.
   */
  private function claim(ApplicationAttachmentInterface $attachment): array {
    return [
      'fieldId' => (string) $attachment->get('field_field_id')->value,
      'attachmentId' => (string) $attachment->uuid(),
      'claimToken' => self::CLAIM_TOKEN,
    ];
  }

  /**
   * Returns the stored definition as saved.
   *
   * @return array<string, mixed>
   *   Decoded form schema.
   */
  private function storedSchema(): array {
    return json_decode($this->form->getSchema(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Asserts that a response matches the schema of its documented status.
   */
  private function assertMatchesContract(JsonResponse $response, string $path, string $method): void {
    $status = (string) $response->getStatusCode();
    $pointer = $this->responseSchemaPointer($path, $method, $status);
    $body = json_decode((string) $response->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
    $result = $this->validator->validate($body, $this->schemaUri($pointer));
    $this->assertTrue($result->isValid(), sprintf(
      "%s %s %s does not match %s:\n%s",
      strtoupper($method),
      $path,
      $status,
      $pointer,
      json_encode($result->hasError() ? (new ErrorFormatter())->format($result->error()) : [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    ));
  }

  /**
   * Asserts that a submission body matches the documented request schema.
   */
  private function assertRequestMatchesContract(Request $request): void {
    $pointer = '/paths/' . $this->pointerToken('/api/v1/applications') . '/post/requestBody/content/application~1json/schema';
    $body = json_decode((string) $request->getContent(), FALSE, 512, JSON_THROW_ON_ERROR);
    $result = $this->validator->validate($body, $this->schemaUri($pointer));
    $this->assertTrue($result->isValid(), json_encode($result->hasError() ? (new ErrorFormatter())->format($result->error()) : [], JSON_PRETTY_PRINT));
  }

  /**
   * Returns the JSON pointer to the response schema of an operation.
   *
   * A response given as a reference to components/responses is followed, so
   * the pointer always names the schema the published document declares.
   */
  private function responseSchemaPointer(string $path, string $method, string $status): string {
    $operation = $this->contract->paths->{$path}->{$method} ?? NULL;
    $this->assertIsObject($operation, sprintf('The contract documents %s %s.', strtoupper($method), $path));
    $response = $operation->responses->{$status} ?? NULL;
    $this->assertIsObject($response, sprintf('The contract documents status %s for %s %s.', $status, strtoupper($method), $path));
    $pointer = '/paths/' . $this->pointerToken($path) . '/' . $method . '/responses/' . $status;
    if (isset($response->{'$ref'})) {
      $this->assertStringStartsWith('#/components/responses/', $response->{'$ref'});
      $pointer = substr($response->{'$ref'}, 1);
      $response = $this->contract->components->responses->{substr($response->{'$ref'}, strlen('#/components/responses/'))};
    }
    $this->assertIsObject($response->content->{'application/json'}->schema ?? NULL, $pointer . ' declares a JSON schema.');
    return $pointer . '/content/application~1json/schema';
  }

  /**
   * Returns the URI of a schema inside the contract document.
   *
   * Path templates contain braces, which a URI fragment must percent-encode.
   */
  private function schemaUri(string $pointer): string {
    return self::CONTRACT_ID . '#' . implode('/', array_map('rawurlencode', explode('/', $pointer)));
  }

  /**
   * Escapes one JSON pointer token.
   */
  private function pointerToken(string $token): string {
    return str_replace(['~', '/'], ['~0', '~1'], $token);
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
