<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Shares routes, workspace, staff accounts and session requests for API tests.
 */
abstract class StaffApiKernelTestBase extends GroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth',
    'datetime',
    'file',
    'json_form_widget',
    'beantragt_application',
    'beantragt_private_files',
    'beantragt_group',
    'beantragt_roles_api',
    'beantragt_schema',
    'beantragt_workflow_status',
  ];

  /**
   * The organisation used to scope staff requests.
   */
  protected GroupInterface $organisation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'user', 'beantragt_group', 'beantragt_application']);
    $this->installEntitySchema('workflow_status');
    $this->installEntitySchema('application');
    $this->container->get('module_handler')->loadInclude('beantragt_group', 'install');
    _beantragt_group_ensure_slug_field($this->entityTypeManager());
    $jurisdiction = $this->createGroup([
      'type' => 'jur',
      'label' => 'Staff API City',
      'field_slug' => 'staff-api-city',
    ]);
    $this->organisation = $this->createGroup([
      'type' => 'org',
      'label' => 'Staff API Office',
      'field_slug' => 'staff-api-office',
      'field_jurisdiction' => $jurisdiction->id(),
    ]);

    $this->createRole([], 'case_worker');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Creates a staff account in the selected workspace.
   *
   * @param \Drupal\group\Entity\GroupInterface|null $workspace
   *   The workspace, defaulting to the requested organisation.
   * @param string[] $permissions
   *   The global permissions granted to the account.
   * @param string[] $group_roles
   *   Explicit roles in the workspace membership.
   */
  protected function createStaffAccount(?GroupInterface $workspace = NULL, array $permissions = ['view published application entities'], array $group_roles = ['org-member']): UserInterface {
    $staff = $this->createUser($permissions);
    $staff->addRole('case_worker')->save();
    ($workspace ?? $this->organisation)->addMember($staff, ['group_roles' => $group_roles]);
    return $staff;
  }

  /**
   * Creates a writable case and catalogue for workflow route tests.
   *
   * @param array<int, array<string, mixed>> $attribute_rules
   *   Attribute rules for the received-to-in-progress transition.
   * @param array<string, mixed> $message_field
   *   Overrides for the message field in the submitted form.
   * @param bool $request_info
   *   Whether to include the request-info status in the governing workflow.
   * @param list<string>|null $message_entries
   *   Stored message values for a bulk case with a repeatable section.
   *
   * @return array{\Drupal\beantragt_application\Entity\ApplicationInterface, array<string, \Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>}
   *   The case and seeded statuses keyed by machine name.
   */
  protected function createWorkflowCase(array $attribute_rules = [], array $message_field = [], bool $request_info = FALSE, ?array $message_entries = NULL): array {
    $this->installEntitySchema('form_schema');
    $this->installSchema('beantragt_application', ['beantragt_ref_sequence']);
    $this->setCurrentUser($this->createUser(['bypass beantragt group scope', 'view published form_schema entities']));
    $statuses = $this->container->get('beantragt_workflow_status.status_seeder')->seedForGroup($this->organisation);
    $workflow_statuses = ['eingegangen', 'in_bearbeitung', 'abgelehnt', 'abgeschlossen'];
    $transitions = [
      ['from' => 'eingegangen', 'to' => 'in_bearbeitung', 'attributes' => $attribute_rules],
      ['from' => 'in_bearbeitung', 'to' => 'abgelehnt'],
    ];
    if ($request_info) {
      $workflow_statuses[] = 'nachforderung_offen';
      $transitions[] = ['from' => 'eingegangen', 'to' => 'nachforderung_offen'];
    }
    $workspace = [
      'field_jurisdiction' => $this->organisation->get('field_jurisdiction')->target_id,
      'field_organisation' => $this->organisation->id(),
      'field_group' => $this->organisation->id(),
    ];
    $form = $this->entityTypeManager()->getStorage('form_schema')->create($workspace + [
      'label' => 'Fiktives Ablaufformular',
      'field_schema' => json_encode([
        'title' => 'Fiktives Ablaufformular',
        'sections' => [
          [
            'id' => 'main',
            'title' => 'Main',
            ...($message_entries === NULL ? [] : ['repeatable' => TRUE]),
            'fields' => [
              $message_field + ['id' => 'message', 'type' => 'text', 'label' => 'Message', 'required' => FALSE],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR),
      'field_workflow_definition' => json_encode([
        'mode' => 'catalog',
        'defaultStatus' => 'eingegangen',
        'statuses' => array_map(
          static fn(string $code): array => ['machineName' => $code],
          $workflow_statuses,
        ),
        'transitions' => $transitions,
      ], JSON_THROW_ON_ERROR),
      'field_workflow_status' => 'published',
      'field_publication_scope' => 'intranet',
      'status' => TRUE,
    ]);
    $form->save();
    $application = $this->entityTypeManager()->getStorage('application')->create($workspace + [
      'field_schema' => $form->id(),
      'field_data' => $message_entries === NULL ? '{}' : json_encode(['message' => $message_entries], JSON_THROW_ON_ERROR),
      ...($message_entries === NULL ? [] : ['field_origin' => 'bulk']),
      'field_workflow_attributes' => '{"submissionLocale":"de"}',
      'field_email_confirmed' => TRUE,
      'status' => TRUE,
    ]);
    $application->save();
    assert($application instanceof ApplicationInterface);
    return [$application, $statuses];
  }

  /**
   * Sets a fixture status through the administrative reset path.
   */
  protected function setWorkflowCaseStatus(ApplicationInterface $application, WorkflowStatusInterface $status): void {
    $application->allowWorkflowStatusReset();
    $application->setWorkflowStatusId((int) $status->id());
    $application->save();
  }

  /**
   * Sends a main request through Drupal with an optional cookie session.
   */
  protected function request(Request $request, ?UserInterface $account, bool $valid_csrf = FALSE, array $session_values = []): Response {
    if ($account !== NULL) {
      $cookie_name = $this->container->get('session_configuration')->getOptions($request)['name'];
      $metadata = $this->container->get('session_manager.metadata_bag');
      $session = new Session(new MockArraySessionStorage($cookie_name, $metadata));
      $session->replace(['uid' => $account->id()] + $session_values);
      $request->cookies->set($cookie_name, $session->getId());
      $request->setSession($session);
    }
    if ($valid_csrf) {
      $token = $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY);
      $request->headers->set('X-CSRF-Token', $token);
    }
    $this->setCurrentUser(new AnonymousUserSession());
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('request_stack')->pop();
    return $response;
  }

}
