<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the case history over HTTP: metadata only, no values, no applicants.
 */
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class StaffApplicationHistoryKernelTest extends StaffApiKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_workflow'];

  private const PERMISSIONS = ['view published application entities', 'view workflow assignments'];

  /**
   * Original data protection key to restore after the encrypted fixture.
   */
  private string|false $originalDataKey;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $this->originalDataKey = getenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY');
    putenv('BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY=' . str_repeat('k', 32));
    parent::setUp();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    putenv($this->originalDataKey === FALSE
      ? 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY'
      : 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY=' . $this->originalDataKey);
    parent::tearDown();
  }

  /**
   * A protected case shows who changed what kind of thing when, nothing else.
   */
  public function testProtectedCase(): void {
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    [$case, $statuses] = $this->createWorkflowCase(message_field: ['sensitive' => TRUE]);
    $clerk = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $reader = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $applicant = $this->createUser([], 'fiktive.person@example.org');
    $case->setOwner($applicant)->save();

    $this->change($case, $clerk, ['field_workflow_status' => $statuses['in_bearbeitung']->id()], 'Fiktiver Statusgrund');
    $this->change($case, $clerk, ['field_data' => '{"message":"Fiktiver Neuwert"}'], 'Fiktiver Korrekturgrund', 'data_edited');
    // A saved comment or assignment is neither a status change nor a
    // correction.
    $this->change($case, $clerk, [], 'Fiktive Notiz');
    $this->change($case, $applicant, ['field_workflow_status' => $statuses['abgelehnt']->id()]);

    [$body, $history] = $this->history($case, $reader);
    $this->assertSame([
      ['status_changed', 'abgelehnt', ['role' => 'applicant']],
      ['data_edited', NULL, ['role' => 'staff', 'name' => $clerk->getDisplayName()]],
      ['status_changed', 'in_bearbeitung', ['role' => 'staff', 'name' => $clerk->getDisplayName()]],
      ['status_changed', 'eingegangen', NULL],
    ], array_map(static fn(array $entry): array => [$entry['kind'], $entry['status'] ?? NULL, $entry['author']], $history));
    $this->assertSame(['kind', 'timestamp', 'author'], array_keys($history[1]));
    $this->assertSame(['kind', 'status', 'label', 'color', 'icon', 'timestamp', 'author'], array_keys($history[0]));
    $this->assertSame((string) $statuses['in_bearbeitung']->label(), $history[2]['label']);
    foreach (array_column($history, 'timestamp') as $timestamp) {
      $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $timestamp));
    }
    foreach (['Neuwert', 'grund', 'Notiz', 'fiktive.person', '"message"'] as $private) {
      $this->assertStringNotContainsString($private, $body);
    }
    $this->assertSame('0', (string) $this->container->get('database')->select(ProtectedAccessLog::TABLE, 'l')
      ->countQuery()->execute()->fetchField(), 'Reading metadata reveals nothing and is not a protected access.');
  }

  /**
   * Names follow the assignment permission and outlive a staff role.
   */
  public function testAuthorVisibility(): void {
    [$case, $statuses] = $this->createWorkflowCase();
    $clerk = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $this->change($case, $clerk, ['field_workflow_status' => $statuses['in_bearbeitung']->id()]);
    $clerk_revision = $case->getRevisionId();
    $log = RevisionLog::decode((string) $case->getRevisionLogMessage());
    $this->change($case, NULL, ['field_workflow_status' => $statuses['abgelehnt']->id()]);

    $limited = $this->createStaffAccount();
    $this->assertSame([NULL, NULL, NULL], array_column($this->history($case, $limited)[1], 'author'));

    $reader = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $clerk->removeRole('case_worker')->save();
    $this->assertSame([['role' => 'system'], NULL, NULL], array_column($this->history($case, $reader)[1], 'author'), 'Nothing proves that the former account acted as staff.');

    $this->container->get('database')->update('application_revision')
      ->fields(['revision_log_message' => json_encode(['authenticationMethod' => 'code'] + $log, JSON_THROW_ON_ERROR)])
      ->condition('revision_id', $clerk_revision)->execute();
    $this->entityTypeManager()->getStorage('application')->resetCache();
    $this->assertSame(['role' => 'staff', 'name' => $clerk->getDisplayName()], $this->history($case, $reader)[1][1]['author']);
  }

  /**
   * A hand-over swaps the status catalogue, which is not a status change.
   */
  public function testSameStatusOfAnotherCatalogue(): void {
    [$case, $statuses] = $this->createWorkflowCase();
    $clerk = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $other = $this->createGroup([
      'type' => 'org',
      'label' => 'Andere Dienststelle',
      'field_slug' => 'staff-api-other',
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
    ]);
    $other->addMember($clerk, ['group_roles' => ['org-member']]);
    $namesake = $this->container->get('beantragt_workflow_status.status_seeder')->seedForGroup($other)['eingegangen'];
    $this->assertNotSame($statuses['eingegangen']->id(), $namesake->id());
    $received = $case->getRevisionId();
    $this->change($case, $clerk, []);
    $this->container->get('database')->update('application_revision')
      ->fields(['field_workflow_status' => $namesake->id()])
      ->condition('revision_id', $received)->execute();
    $this->entityTypeManager()->getStorage('application')->resetCache();

    $this->assertSame(['eingegangen'], array_column($this->history($case, $clerk)[1], 'status'));
  }

  /**
   * The history is opt-in and keeps the scope of the event route.
   */
  public function testScopeAndOptIn(): void {
    [$case] = $this->createWorkflowCase();
    $reader = $this->createStaffAccount(permissions: self::PERMISSIONS);
    $response = $this->request(Request::create($this->url($case, '')), $reader);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertArrayNotHasKey('history', json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR)['meta']);

    $outsider = $this->createUser(self::PERMISSIONS);
    $outsider->addRole('case_worker')->save();
    $response = $this->request(Request::create($this->url($case)), $outsider);
    $this->assertContains($response->getStatusCode(), [403, 404]);
    $this->assertStringNotContainsString('"history"', (string) $response->getContent());
  }

  /**
   * Saves a new revision as the given author; NULL is an automatic step.
   */
  private function change(ApplicationInterface $case, ?UserInterface $author, array $values, string $message = '', ?string $event = NULL): void {
    $this->setCurrentUser($author ?? User::getAnonymousUser());
    foreach ($values as $field => $value) {
      $case->set($field, $value);
    }
    if (isset($values['field_data'])) {
      $form = $case->get('field_schema')->entity;
      $this->assertInstanceOf(FormSchemaInterface::class, $form);
      $case->refreshCrmDataFromSchema($values['field_data'], $form);
    }
    if ($event !== NULL) {
      RevisionLog::setEvent($case, $event);
    }
    if ($message !== '') {
      RevisionLog::setMessage($case, $message);
    }
    $case->save();
  }

  /**
   * Reads the history as a staff account.
   *
   * @return array{string, list<array<string, mixed>>}
   *   Response body and history entries.
   */
  private function history(ApplicationInterface $case, UserInterface $reader): array {
    $response = $this->request(Request::create($this->url($case)), $reader);
    $body = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode(), $body);
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    return [$body, json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR)['meta']['history']];
  }

  /**
   * Builds the event URL in the workspace of the case.
   */
  private function url(ApplicationInterface $case, string $query = '&includeHistory=1'): string {
    return '/api/internal/staff/applications/' . $case->uuid() . '/events?jurisdiction=staff-api-city&organisation=staff-api-office' . $query;
  }

}
