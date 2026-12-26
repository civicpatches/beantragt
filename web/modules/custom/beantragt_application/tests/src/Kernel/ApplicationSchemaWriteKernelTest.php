<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\jsonapi\Exception\UnprocessableHttpEntityException;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises the JSON:API application collection through the real HTTP kernel.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class ApplicationSchemaWriteKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['jsonapi', 'serialization', 'language', 'beantragt_compute'];

  /**
   * Enables the writable collection and prepares a service account.
   */
  private function prepareCollection(): string {
    [$case] = $this->createWorkflowCase(message_field: [
      'id' => 'count',
      'type' => 'number',
      'validation' => ['min' => 0, 'step' => 1],
    ]);
    $this->container->get('config.factory')->getEditable('jsonapi.settings')
      ->set('read_only', FALSE)->save();
    $this->container->get('router.builder')->rebuild();
    if (Role::load('service_account') === NULL) {
      $this->createRole([], 'service_account');
    }
    $service = $this->createUser([
      'create application entities',
      'view published form_schema entities',
      'bypass beantragt group scope',
    ], 'schema-write-service');
    $service->addRole('service_account')->setPassword('synthetic-write-test')->save();
    return $case->get('field_schema')->entity->uuid();
  }

  /**
   * A malformed integer must never reach storage.
   */
  public function testMalformedInteger(): void {
    $response = $this->submit($this->prepareCollection(), '{"count":"3sdsdsds"}');
    $storage = $this->entityTypeManager()->getStorage('application');
    $storage->resetCache();
    $rows = $storage->getQuery()->accessCheck(FALSE)->condition('field_data', '{"count":"3sdsdsds"}')->execute();
    $this->assertSame(422, $response->getStatusCode(), 'Stored IDs ' . json_encode($rows));
    $this->assertSame([], $rows);
    $this->assertIssue($response, 'count', 'number_format');
    $this->assertStringNotContainsString('3sdsdsds', (string) $response->getContent());
  }

  /**
   * Valid answers, including zero, and one refusal for each field rule.
   */
  public function testCreateRules(): void {
    $uuid = $this->prepareCollection();
    $forms = $this->entityTypeManager()->getStorage('form_schema');
    $form = current($forms->loadByProperties(['uuid' => $uuid]));
    $form->set('field_workflow_status', 'draft')->set('status', FALSE)->save();
    $schema = json_decode($form->getSchema(), TRUE, 512, JSON_THROW_ON_ERROR);
    $schema['sections'][0]['fields'] = [
      [
        'id' => 'count',
        'label' => 'Count',
        'type' => 'number',
        'required' => TRUE,
        'validation' => ['min' => 0, 'max' => 10, 'step' => 2],
      ],
      [
        'id' => 'note',
        'label' => 'Note',
        'type' => 'text',
        'validation' => ['minLength' => 2, 'maxLength' => 4, 'pattern' => '^[A-Z]+$'],
      ],
      ['id' => 'zip', 'label' => 'Zip', 'type' => 'text', 'format' => 'postal_code'],
      ['id' => 'choice', 'label' => 'Choice', 'type' => 'select', 'options' => ['A', 'B']],
      ['id' => 'day', 'label' => 'Day', 'type' => 'date'],
      ['id' => 'proof', 'label' => 'Proof', 'type' => 'file'],
      [
        'id' => 'agree',
        'label' => 'Agree',
        'type' => 'checkbox',
        'required' => TRUE,
        'conditionalOn' => ['fieldId' => 'count', 'value' => '0'],
      ],
      ['id' => 'flag', 'label' => 'Flag', 'type' => 'checkbox'],
      ['id' => 'amount', 'label' => 'Amount', 'type' => 'number', 'sensitive' => TRUE],
      [
        'id' => 'details',
        'label' => 'Details',
        'type' => 'text',
        'required' => TRUE,
        'conditionalOn' => ['fieldId' => 'amount', 'value' => '1.5'],
      ],
    ];
    $schema['sections'][0]['fields'][] = [
      'id' => 'tier',
      'conditionalOn' => ['fieldId' => 'flag', 'value' => TRUE],
      'label' => 'Tier',
      'type' => 'text',
      'required' => TRUE,
      'computed' => ['fn' => 'approvalTier', 'args' => ['amount']],
    ];
    $schema['sections'][0]['fields'][] = [
      'id' => 'reason',
      'label' => 'Reason',
      'type' => 'text',
      'required' => TRUE,
      'conditionalOn' => ['fieldId' => 'tier', 'value' => 'team_lead'],
    ];
    foreach ($schema['sections'][0]['fields'] as &$field) {
      $field['privacy'] = ['kind' => 'other_personal'];
    }
    unset($field);
    $form->setSchema(json_encode($schema, JSON_THROW_ON_ERROR))->save();
    $form->set('field_workflow_status', 'published')->set('status', TRUE)->save();
    $this->assertIssue($this->submit($uuid, '{"count":0,"agree":true,"tier":"management"}'), 'reason', 'required');
    $this->assertIssue($this->submit($uuid, '{"count":0,"agree":true,"amount":"1,5","reason":"Example"}'), 'details', 'required');
    $valid = [
      'count' => 0,
      'reason' => 'Example',
      'note' => 'AB',
      'zip' => '53111',
      'choice' => 'B',
      'day' => '2024-02-29',
      'flag' => FALSE,
      'agree' => TRUE,
    ];
    foreach ([
      ['count', NULL, 'required'],
      ['agree', FALSE, 'required'],
      ['agree', NULL, 'required'],
      ['proof', [['attachmentId' => 'synthetic', 'filename' => 'private.pdf']], 'read_only'],
      ['count', -2, 'min'],
      ['count', 12, 'max'],
      ['count', 3, 'step'],
      ['count', '1,234', 'number_ambiguous'],
      ['note', 5, 'format'],
      ['note', 'X', 'minLength'],
      ['note', 'ABCDE', 'maxLength'],
      ['note', 'ab', 'pattern'],
      ['zip', '123', 'format'],
      ['choice', 'C', 'option'],
      ['day', '2026-02-29', 'date'],
      ['flag', 'true', 'format'],
      ['other.a/b~c', 'X', 'unknown'],
      ['applicant_email', 'synthetic@example.test', 'unknown'],
      ['applicant_full_name', 'Synthetic', 'unknown'],
    ] as [$id, $value, $code]) {
      $data = [$id => $value] + $valid;
      if ($value === NULL) {
        unset($data[$id]);
      }
      $response = $this->submit($uuid, json_encode($data, JSON_THROW_ON_ERROR));
      $this->assertIssue($response, $id === 'other.a/b~c' ? 'other.a~1b~0c' : $id, $code);
    }
    foreach (['[]', 'not-json'] as $json) {
      $this->assertIssue($this->submit($uuid, $json), '', 'object');
    }
    $storage = $this->entityTypeManager()->getStorage('application');
    $this->assertCount(1, $storage->loadMultiple());
    $accepted = $this->submit($uuid, json_encode($valid, JSON_THROW_ON_ERROR));
    $this->assertSame(201, $accepted->getStatusCode(), (string) $accepted->getContent());
    $before = $storage->loadMultiple();
    $this->assertCount(2, $before);

    // The automatic label revision must not compute on an encrypted input.
    $response = $this->submit($uuid, '{"count":2,"amount":" 9000,00 ","tier":"team_lead"}');
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $storage->resetCache();
    $created = array_diff_key($storage->loadMultiple(), $before);
    $this->assertCount(1, $created);
    $saved = reset($created);
    $protection = $this->container->get('beantragt_application.data_protection');
    $this->assertTrue($protection->isEncryptedValue(json_decode($saved->getData(), TRUE)['amount']));
    $this->assertSame('management', $protection->revealDataJson($saved->getData())['tier']);
    $response = $this->submit($uuid, '{"count":2,"amount":" 1,5 ","details":"OK","reason":"OK"}');
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $all = $storage->loadMultiple();
    $this->assertSame('1.5', $protection->revealDataJson(end($all)->getData())['amount']);
  }

  /**
   * Origin alone cannot authorize a fabricated attachment on a direct save.
   */
  public function testDirectFileRequiresClaim(): void {
    [$case] = $this->createWorkflowCase(message_field: ['type' => 'file']);
    $application = $case->createDuplicate();
    $application->set('field_origin', 'bulk');
    $application->setData('{"message":[{"attachmentId":"synthetic","filename":"private.pdf"}]}');
    $this->assertSame('read_only', $application->validate()->getByField('field_data')[0]->getCode());
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('read_only');
    $application->save();
  }

  /**
   * The version supplied at creation selects the rules and persisted pin.
   */
  public function testCreateUsesSubmittedVersion(): void {
    [$case] = $this->createWorkflowCase(message_field: ['validation' => ['maxLength' => 3]]);
    $form = $case->get('field_schema')->entity;
    $version = $form->getVersion();
    $schema = json_decode($form->getSchema(), TRUE, 512, JSON_THROW_ON_ERROR);
    $schema['sections'][0]['fields'][0]['validation']['maxLength'] = 20;
    $form->set('field_workflow_status', 'draft')->set('status', FALSE)->save();
    $form->setSchema(json_encode($schema, JSON_THROW_ON_ERROR))->save();
    $this->assertGreaterThan($version, $form->getVersion());
    $application = $this->entityTypeManager()->getStorage('application')->create([
      'field_schema' => $form->id(),
      'field_schema_version' => $version,
      'field_data' => '{"message":"long"}',
      'field_workflow_status' => $case->getWorkflowStatusId(),
    ]);
    $this->assertSame('maxLength', $application->validate()->getByField('field_data')[0]->getCode());
    $application->setData('{"message":"ok"}')->save();
    $this->assertSame($version, $application->getSchemaVersion());
    $this->assertGreaterThan(0, (int) $application->get('field_schema_revision_id')->value);
    $this->assertNotSame((int) $form->getRevisionId(), (int) $application->get('field_schema_revision_id')->value);
  }

  /**
   * JSON:API points at the exact rejected element, including index zero.
   */
  public function testEntryPointer(): void {
    [$case] = $this->createWorkflowCase(message_field: ['type' => 'number'], message_entries: [1, 2]);
    $case->setData('{"message":["bad",2]}');
    $exception = new UnprocessableHttpEntityException();
    $exception->setViolations($case->validate());
    $event = new ExceptionEvent($this->container->get('http_kernel'), Request::create('/jsonapi/application/application'), HttpKernelInterface::MAIN_REQUEST, $exception);
    $this->container->get('beantragt_application.data_violation_subscriber')->onException($event);
    $this->assertIssue($event->getResponse(), 'message/0', 'number_format');
  }

  /**
   * Unchanged legacy answers survive, but direct saves cannot write new ones.
   */
  public function testDirectSaveAndLegacyData(): void {
    [$case] = $this->createWorkflowCase(message_field: ['type' => 'number', 'validation' => ['step' => 1]]);
    $form = $case->get('field_schema')->entity;
    $storage = $this->entityTypeManager()->getStorage('application');
    $legacy = '{"message":"bad","old":"retired"}';
    // Simulate an existing row written before the constraint was installed.
    foreach (['application', 'application_revision'] as $table) {
      $this->container->get('database')->update($table)->fields(['field_data' => $legacy])
        ->condition('id', $case->id())->execute();
    }
    $case = $storage->loadUnchanged($case->id());
    $case->save();
    $this->assertSame($legacy, $case->getData());
    $corrected = '{"message":3,"old":"retired"}';
    $case->setData($corrected)->refreshCrmDataFromSchema($corrected, $form)->save();
    $invalid = '{"message":"3sdsdsds","old":"retired"}';
    $case->setData($invalid)->refreshCrmDataFromSchema($invalid, $form);
    $this->assertSame('number_format', $case->validate()->getByField('field_data')[0]->getCode());
    try {
      $case->save();
      $this->fail('A direct save accepted a malformed number.');
    }
    catch (EntityStorageException $exception) {
      $this->assertStringContainsString('number_format', $exception->getMessage());
    }
    $this->assertSame($corrected, $storage->loadUnchanged($case->id())->getData());
  }

  /**
   * Asserts the machine-readable bridge contract.
   */
  private function assertIssue(Response $response, string $field, string $code): void {
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $error = json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['errors'][0];
    $this->assertSame('422', $error['status']);
    $this->assertSame($code, $error['code']);
    $this->assertSame('/data/attributes/field_data' . ($field === '' ? '' : '/' . $field), $error['source']['pointer']);
  }

  /**
   * Posts the same string attribute and schema relationship as the bridge.
   */
  private function submit(string $uuid, string $json): Response {
    $data = [
      'type' => 'application--application',
      'attributes' => ['field_data' => $json],
      'relationships' => [
        'field_schema' => ['data' => ['type' => 'form_schema--form_schema', 'id' => $uuid]],
      ],
    ];
    $request = Request::create('/jsonapi/application/application', 'POST', server: [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('schema-write-service:synthetic-write-test'),
      'PHP_AUTH_USER' => 'schema-write-service',
      'PHP_AUTH_PW' => 'synthetic-write-test',
    ], content: json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    return $this->request($request, NULL);
  }

}
