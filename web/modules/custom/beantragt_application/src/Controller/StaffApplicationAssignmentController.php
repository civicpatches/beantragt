<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Controller;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationAssignment;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Exposes UUID-based assignment and delegation for staff.
 */
final class StaffApplicationAssignmentController implements ContainerInjectionInterface {

  public function __construct(
    private readonly StaffApplicationAccess $staffAccess,
    private readonly StaffApplicationVersion $version,
    private readonly ApplicationAssignment $assignment,
    private readonly AccountInterface $account,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('beantragt_application.staff_access'),
      $container->get('beantragt_application.staff_application_version'),
      $container->get('beantragt_application.assignment'),
      $container->get('current_user'),
      $container->get('logger.channel.beantragt_application'),
    );
  }

  /**
   * Lists assignment and delegation picker data for the bound case.
   */
  public function candidates(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid));
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    if (!$this->assignment->viewAccess($application, $this->account)->isAllowed()) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated staff account cannot view assignees for this application.');
    }

    return StaffApiResponse::success($this->assignment->staffCandidates($application), ['resource' => 'staffApplicationAssignees']);
  }

  /**
   * Changes the assignment or clears both assignment fields.
   */
  public function assign(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid));
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    if (!$this->assignment->assignAccess($application, $this->account)->isAllowed()) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated staff account cannot assign this application.');
    }

    $body = $this->body($request, ['assigneeId', 'teamId']);
    $assignee = $this->targetId($body['assigneeId'], 'assigneeId', nullable: TRUE);
    $team = $this->targetId($body['teamId'], 'teamId', nullable: TRUE);
    try {
      ApplicationAssignment::assertExclusiveTargets($assignee, $team);
    }
    catch (BadRequestHttpException $exception) {
      throw new StaffApiException(400, 'request.invalid', $exception->getMessage(), previous: $exception);
    }
    $notifications = [];
    $saved = $this->write($application, $binding['scope'], $body['expectedVersion'] ?? NULL, 'assignment', function (ApplicationInterface $current) use ($assignee, $team, $body, &$notifications): void {
      $assignment = $this->assignment->prepareAssignment($current, $assignee, $team, $body['note'] ?? '');
      $result = $this->assignment->assign($current, $assignment);
      $notifications = $result['notifications'];
    });
    return $this->response($saved, $notifications);
  }

  /**
   * Delegates a case and returns its UUID, version and notification receipt.
   */
  public function delegate(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid));
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    $this->requireDelegationAccess($application);

    $body = $this->body($request, ['targetOrganisationId']);
    $target = $this->targetId($body['targetOrganisationId'], 'targetOrganisationId');
    $delegation = NULL;
    $notifications = [];
    $saved = $this->write(
      $application,
      $binding['scope'],
      $body['expectedVersion'] ?? NULL,
      'delegation',
      function (ApplicationInterface $current) use ($target, $body, &$delegation): void {
        $prepared = $this->assignment->prepareDelegation($current, $target, $body['note'] ?? NULL);
        $delegation = $this->assignment->delegate($current, $prepared);
      },
      function (ApplicationInterface $saved) use (&$delegation, &$notifications): void {
        /** @var array{source: string, target_org: array{uuid: string, label: string}, note: string} $delegation */
        try {
          $result = $this->assignment->finishDelegation($saved, $delegation);
          $notifications = $result['notifications'];
        }
        catch (\Throwable $exception) {
          // Notification delivery cannot undo the already saved delegation.
          $this->logger->error('Delegation notification failed after saving application {application} ({type}).', [
            'application' => $saved->uuid(),
            'type' => $exception::class,
          ]);
        }
      },
    );

    return $this->response($saved, $notifications);
  }

  /**
   * Requires case-level update access for delegation.
   */
  private function requireDelegationAccess(ApplicationInterface $application): void {
    if (!$this->assignment->delegateAccess($application, $this->account)->isAllowed()) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated staff account cannot delegate this application.');
    }
  }

  /**
   * Parses only the fields accepted by the v1 operation.
   */
  private function body(Request $request, array $required): array {
    try {
      $decoded = json_decode($request->getContent(), FALSE, flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new StaffApiException(400, 'request.invalid', 'The request body must be valid JSON.', previous: $exception);
    }
    if (!$decoded instanceof \stdClass) {
      throw new StaffApiException(400, 'request.invalid', 'The request body must be a JSON object.');
    }
    $body = get_object_vars($decoded);
    if (array_diff(array_keys($body), ['expectedVersion', 'note', ...$required]) !== []
      || array_diff($required, array_keys($body)) !== []) {
      throw new StaffApiException(400, 'request.invalid', 'The request has unknown or missing fields.');
    }
    if (array_key_exists('expectedVersion', $body)
      && (!is_string($body['expectedVersion']) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $body['expectedVersion']) !== 1)) {
      throw new StaffApiException(400, 'request.invalid', 'expectedVersion must be a valid version token.');
    }
    if (array_key_exists('note', $body) && (!is_string($body['note']) || mb_strlen(ApplicationAssignment::normalizeNote($body['note'])) > 2000)) {
      throw new StaffApiException(400, 'request.invalid', 'note must be a string of at most 2000 characters after stripping tags and trimming whitespace.');
    }
    return $body;
  }

  /**
   * Validates a target UUID without accepting numeric IDs or blank strings.
   */
  private function targetId(mixed $id, string $field, bool $nullable = FALSE): ?string {
    if ($nullable && $id === NULL) {
      return NULL;
    }
    if (!is_string($id) || preg_match('/\A' . Uuid::VALID_PATTERN . '\z/i', $id) !== 1) {
      throw new StaffApiException(400, 'request.invalid', "$field must be a valid UUID" . ($nullable ? ' or null.' : '.'));
    }
    return strtolower($id);
  }

  /**
   * Writes after checking locked case visibility, access and version.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The bound case.
   * @param array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface} $scope
   *   The previously authorized workspace.
   * @param string|null $expected_version
   *   The request's version token, if supplied.
   * @param string $operation
   *   The operation used to select public error codes.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void $persist
   *   The mutation and save under the lock.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void|null $after_save
   *   Optional notification after save, while the lock is still held.
   */
  private function write(ApplicationInterface $application, array $scope, ?string $expected_version, string $operation, callable $persist, ?callable $after_save = NULL): ApplicationInterface {
    try {
      return $this->version->save(
        $application,
        $expected_version,
        NULL,
        $persist,
        serialize: TRUE,
        authorize: function (?ApplicationInterface $current, bool $locking_read) use ($scope, $operation): void {
          $current = $this->staffAccess->requireBoundApplicationVisible($scope, $current, $locking_read);
          if ($operation === 'delegation') {
            $this->requireDelegationAccess($current);
          }
          elseif (!$current->isEmailConfirmed()) {
            throw new StaffApiException(403, 'application.forbidden', 'The application email is not confirmed.');
          }
        },
        afterSave: $after_save,
      );
    }
    catch (StaffApiException $exception) {
      if ($exception->errorCode === 'workflow.transition_invalid') {
        throw new StaffApiException(422, "$operation.invalid", 'The requested change is invalid for this application.', previous: $exception);
      }
      throw $exception;
    }
    catch (BadRequestHttpException $exception) {
      throw new StaffApiException(400, 'request.invalid', $exception->getMessage(), previous: $exception);
    }
    catch (NotFoundHttpException | UnprocessableEntityHttpException $exception) {
      throw new StaffApiException(422, "$operation.invalid", 'The requested change is invalid for this application.', previous: $exception);
    }
    catch (ServiceUnavailableHttpException $exception) {
      throw new StaffApiException(503, 'delegation.unavailable', 'Delegation is temporarily unavailable.', previous: $exception);
    }
  }

  /**
   * Projects a write result independently of visibility in the destination.
   */
  private function response(ApplicationInterface $application, array $notifications): JsonResponse {
    return StaffApiResponse::success([
      'id' => $application->uuid(),
      'notifications' => array_map(
        static fn(array $outcome): array => array_intersect_key($outcome, [
          'key' => TRUE,
          'recipient_kind' => TRUE,
          'status' => TRUE,
        ]),
        $notifications,
      ),
    ], [
      'resource' => 'staffApplication',
      'version' => $this->version->issue($application),
    ]);
  }

}
