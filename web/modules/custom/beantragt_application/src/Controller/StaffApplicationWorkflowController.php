<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Controller;

use Drupal\beantragt_application\Access\ApplicationCaseScope;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationWorkflowMutation;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Handles versioned staff workflow and deadline writes.
 */
final class StaffApplicationWorkflowController implements ContainerInjectionInterface {

  /**
   * Constructs the staff workflow controller.
   */
  public function __construct(
    private readonly StaffApplicationAccess $staffAccess,
    private readonly ApplicationCaseScope $caseScope,
    private readonly ApplicationWorkflowMutation $workflowMutation,
    private readonly StaffApplicationVersion $version,
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('beantragt_application.staff_access'),
      $container->get('beantragt_application.application_case_scope'),
      $container->get('beantragt_application.workflow_mutation'),
      $container->get('beantragt_application.staff_application_version'),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * Validates the request for the operation selected by the matched route.
   */
  public function mutate(string $application_uuid, Request $request, string $operation): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid), 'update');
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    $this->assertChangeAccess($application);

    $payload = $this->decodeBody($request, $operation);
    $note = trim($payload['note'] ?? '');
    $target_uuid = $payload['targetStatusId'] ?? NULL;
    $attributes = (array) ($payload['attributes'] ?? []);
    $reason = $payload['publicRejectionReason'] ?? '';
    $due_date = NULL;
    try {
      if ($operation === 'transition') {
        $this->workflowMutation->assertTransitionAttributeSize($application, $attributes);
      }
      if ($operation === 'deadline') {
        if (!array_key_exists('dueDate', $payload)) {
          throw $this->invalid('Missing dueDate.');
        }
        $due_date = $this->workflowMutation->normalizeDueDate($payload['dueDate']);
      }
    }
    catch (BadRequestHttpException $exception) {
      throw $this->invalid($exception->getMessage());
    }

    $public_reason = '';
    $persist = NULL;
    if ($operation === 'transition') {
      $persist = function (ApplicationInterface $current) use (&$public_reason): void {
        $this->workflowMutation->saveTransition($current, $public_reason);
      };
    }
    $authorize = function (?ApplicationInterface $current, bool $locking_read) use ($request): void {
      $current = $this->staffAccess->requireCurrentApplicationVisible($request, $current, $locking_read);
      $this->assertChangeAccess($current);
    };
    $saved = $this->version->save($application, $payload['expectedVersion'] ?? NULL, function (ApplicationInterface $current) use ($operation, $target_uuid, $attributes, $note, $reason, $due_date, &$public_reason): void {
      try {
        switch ($operation) {
          case 'transition':
            $public_reason = $this->workflowMutation->prepareStaffTransition($current, $this->loadStatus($target_uuid), $attributes, $note, $reason);
            break;

          case 'rollback':
            if (!$this->workflowMutation->prepareRollback($current, $note)) {
              throw new StaffApiException(Response::HTTP_UNPROCESSABLE_ENTITY, ApplicationWorkflowMutation::ROLLBACK_TARGET_NOT_IN_WORKFLOW_CODE, ApplicationWorkflowMutation::ROLLBACK_TARGET_NOT_IN_WORKFLOW_MESSAGE);
            }
            break;

          case 'correction':
            $this->workflowMutation->assertInReview($current);
            $this->workflowMutation->prepareCorrection($current, (int) $this->loadStatus($target_uuid)?->id(), $note);
            break;

          case 'deadline':
            $this->workflowMutation->assertDeadlineAvailable($current);
            $this->workflowMutation->prepareDeadline($current, $due_date);
            break;
        }
      }
      catch (ConflictHttpException $exception) {
        $code = $operation === 'correction' ? 'workflow.not_in_review' : 'workflow.rollback_unavailable';
        throw new StaffApiException(Response::HTTP_CONFLICT, $code, $exception->getMessage(), previous: $exception);
      }
      catch (BadRequestHttpException $exception) {
        throw $this->invalid($exception->getMessage());
      }
      catch (UnprocessableEntityHttpException $exception) {
        // Entity validation messages may contain internal IDs or field values.
        if ($operation === 'deadline') {
          throw new StaffApiException(Response::HTTP_UNPROCESSABLE_ENTITY, 'application.deadline_invalid', 'The deadline cannot be saved for this application.', previous: $exception);
        }
        throw new StaffApiException(Response::HTTP_UNPROCESSABLE_ENTITY, 'workflow.transition_invalid', 'Workflow transition is invalid for this application.', previous: $exception);
      }
    }, $persist, serialize: TRUE, authorize: $authorize);

    return StaffApiResponse::success(['id' => $saved->uuid()], [
      'resource' => 'staffApplication',
      'version' => $this->version->issue($saved),
    ]);
  }

  /**
   * Checks the same case access as the legacy workflow routes.
   */
  private function assertChangeAccess(ApplicationInterface $application): void {
    if (!$this->caseScope->canChangeStatus($application, $this->account)) {
      throw new StaffApiException(Response::HTTP_FORBIDDEN, 'application.forbidden', 'The authenticated staff account cannot change this application.');
    }
  }

  /**
   * Parses strict JSON without conflating lists with empty objects.
   *
   * @return array<string, mixed>
   *   Validated request fields. A missing version is handled by the guard.
   */
  private function decodeBody(Request $request, string $operation): array {
    try {
      $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw $this->invalid('The request body must be a JSON object.');
    }
    if (!$body instanceof \stdClass) {
      throw $this->invalid('The request body must be a JSON object.');
    }
    $payload = (array) $body;
    $allowed = match ($operation) {
      'transition' => ['targetStatusId', 'attributes', 'note', 'publicRejectionReason'],
      'rollback' => ['note'],
      'correction' => ['targetStatusId', 'note'],
      'deadline' => ['dueDate'],
      default => throw new \LogicException('Unknown staff workflow operation.'),
    };
    if (array_diff(array_keys($payload), ['expectedVersion', ...$allowed]) !== []) {
      throw $this->invalid('The request contains unknown fields.');
    }
    if (array_key_exists('expectedVersion', $payload)
      && (!is_string($payload['expectedVersion']) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $payload['expectedVersion']) !== 1)) {
      throw $this->invalid('expectedVersion must be a valid version token.');
    }
    if (in_array('targetStatusId', $allowed, TRUE)
      && (!is_string($payload['targetStatusId'] ?? NULL) || !Uuid::isValid($payload['targetStatusId']))) {
      throw $this->invalid('targetStatusId must be a UUID.');
    }
    foreach (['note' => 2000, 'publicRejectionReason' => 1000] as $field => $limit) {
      if (array_key_exists($field, $payload)
        && (!is_string($payload[$field]) || mb_strlen($payload[$field]) > $limit)) {
        throw $this->invalid("$field must be text of at most $limit characters.");
      }
    }
    if (array_key_exists('attributes', $payload)) {
      $this->validateAttributeShape($payload['attributes']);
    }
    return $payload;
  }

  /**
   * Validates attribute container and value shapes before workflow validation.
   */
  private function validateAttributeShape(mixed $attributes): void {
    if (!$attributes instanceof \stdClass) {
      throw $this->invalid('Workflow attributes must be a JSON object.');
    }
    foreach ((array) $attributes as $key => $value) {
      if ($key === '' || ($value !== NULL && !is_scalar($value) && !is_array($value))) {
        throw $this->invalid('Workflow attributes contain an invalid value.');
      }
      if (is_array($value) && array_filter($value, 'is_scalar') !== $value) {
        throw $this->invalid('Workflow attribute lists must contain scalar values.');
      }
    }
  }

  /**
   * Resolves a public workflow status UUID for validation under the lock.
   */
  private function loadStatus(?string $uuid): ?WorkflowStatusInterface {
    $matches = $this->manager->getStorage('workflow_status')->loadByProperties(['uuid' => strtolower((string) $uuid)]);
    $status = reset($matches);
    return $status instanceof WorkflowStatusInterface ? $status : NULL;
  }

  /**
   * Builds a strict request validation error.
   */
  private function invalid(string $message): StaffApiException {
    return new StaffApiException(Response::HTTP_BAD_REQUEST, 'request.invalid', $message);
  }

}
