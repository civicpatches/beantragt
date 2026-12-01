<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Controller;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationLockedHttpException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationAssignment;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Adapts legacy assignment routes to the shared case services.
 */
final class ApplicationAssignmentController implements ContainerInjectionInterface {

  public function __construct(
    private readonly ApplicationAssignment $assignment,
    private readonly ?StaffApplicationVersion $version = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('beantragt_application.assignment'),
      $container->get('beantragt_application.staff_application_version'),
    );
  }

  /**
   * Checks legacy access to assignment metadata.
   */
  public function viewAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    return $this->assignment->viewAccess($application, $account);
  }

  /**
   * Checks legacy access to change the assignment.
   */
  public function assignAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    return $this->assignment->assignAccess($application, $account);
  }

  /**
   * Checks legacy access to delegate to a different organisation.
   */
  public function delegateAccess(ApplicationInterface $application, AccountInterface $account): AccessResultInterface {
    return $this->assignment->delegateAccess($application, $account);
  }

  /**
   * Returns the legacy assignment selector payload.
   */
  public function candidates(ApplicationInterface $application): JsonResponse {
    return $this->respond($this->assignment->legacyCandidates($application));
  }

  /**
   * Updates assignment using the legacy timestamp and revision preconditions.
   */
  public function assign(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing assignment payload.');
    }

    $this->assertPreconditions($application, $payload, revision_required: TRUE);
    $assignment = $this->assignment->prepareAssignment($application, $payload['assignee_uuid'] ?? NULL, $payload['team_uuid'] ?? NULL, $payload['note'] ?? '');
    $result = [];
    $this->write($application, function (ApplicationInterface $current) use ($assignment, &$result): void {
      $result = $this->assignment->assign($current, $assignment);
    });
    return $this->respond($result);
  }

  /**
   * Delegates using the legacy timestamp and optional revision preconditions.
   */
  public function delegate(ApplicationInterface $application, Request $request): JsonResponse {
    $payload = json_decode($request->getContent(), TRUE);
    if (!is_array($payload)) {
      throw new BadRequestHttpException('Missing delegation payload.');
    }

    $this->assertPreconditions($application, $payload, revision_required: FALSE);
    $prepared = $this->assignment->prepareDelegation($application, $payload['target_org_uuid'] ?? NULL, $payload['note'] ?? NULL, legacy_validation_order: TRUE);
    $delegation = NULL;
    $result = [];
    $this->write(
      $application,
      function (ApplicationInterface $current) use ($prepared, &$delegation): void {
        $delegation = $this->assignment->delegate($current, $prepared);
      },
      function (ApplicationInterface $saved) use (&$delegation, &$result): void {
        /** @var array{source: string, target_org: array{uuid: string, label: string}, note: string} $delegation */
        $result = $this->assignment->finishDelegation($saved, $delegation);
      },
    );
    return $this->respond($result);
  }

  /**
   * Validates legacy preconditions in their original order.
   */
  private function assertPreconditions(ApplicationInterface $application, array $payload, bool $revision_required): void {
    $expected_changed = $payload['expected_changed'] ?? NULL;
    if (!is_string($expected_changed) && !is_int($expected_changed)) {
      throw new BadRequestHttpException('Missing expected changed timestamp.');
    }
    $normalized_expected_changed = $this->normalizeChangedTimestamp($expected_changed);
    if ($normalized_expected_changed < 0) {
      throw new BadRequestHttpException('Invalid expected changed timestamp.');
    }
    if ($normalized_expected_changed !== $application->getChangedTime()) {
      throw new ConflictHttpException('Application changed since it was loaded.');
    }

    $expected_revision_id = $payload['expected_revision_id'] ?? NULL;
    if ($revision_required && ($expected_revision_id === NULL || $expected_revision_id === '')) {
      throw new HttpException(428, 'Missing expected revision id.');
    }
    if ($expected_revision_id === NULL) {
      return;
    }
    if (!is_int($expected_revision_id) && !is_string($expected_revision_id)) {
      throw new BadRequestHttpException('Expected revision id must be an integer.');
    }
    $normalized_expected_revision_id = filter_var($expected_revision_id, FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 1],
    ]);
    if ($normalized_expected_revision_id === FALSE) {
      throw new BadRequestHttpException('Expected revision id must be an integer.');
    }
    if ((int) $normalized_expected_revision_id !== (int) $application->getRevisionId()) {
      throw new ConflictHttpException('Application revision changed since it was loaded.');
    }
  }

  /**
   * Normalizes string or integer Drupal changed values.
   */
  private function normalizeChangedTimestamp(string|int $value): int {
    if (is_int($value) || ctype_digit($value)) {
      return (int) $value;
    }
    $timestamp = strtotime($value);
    return $timestamp === FALSE ? -1 : $timestamp;
  }

  /**
   * Verifies the route-bound revision against the locked row before writing.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application used for the legacy precondition checks.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void $persist
   *   The operation to perform under the case lock.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): void|null $after_save
   *   Optional notification after save, while the lock is still held.
   */
  private function write(ApplicationInterface $application, callable $persist, ?callable $after_save = NULL): void {
    if ($this->version === NULL) {
      $persist($application);
      if ($after_save !== NULL) {
        $after_save($application);
      }
      return;
    }

    try {
      $this->version->save($application, $this->version->issue($application), NULL, $persist, afterSave: $after_save);
    }
    catch (StaffApiException $exception) {
      if ($exception->errorCode === 'application.version_conflict') {
        throw new ConflictHttpException('Application changed since it was loaded.', $exception);
      }
      if ($exception->errorCode === ApplicationLockedHttpException::ERROR_CODE) {
        throw new ApplicationLockedHttpException($exception);
      }
      if ($exception->errorCode === 'workflow.transition_invalid' && $exception->getPrevious() !== NULL) {
        throw $exception->getPrevious();
      }
      // Legacy callers retain Drupal's error format.
      throw new HttpException($exception->getStatusCode(), $exception->getMessage(), $exception);
    }
  }

  /**
   * Builds the original legacy response and cache headers.
   */
  private function respond(array $payload): JsonResponse {
    $response = new JsonResponse($payload);
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    return $response;
  }

}
