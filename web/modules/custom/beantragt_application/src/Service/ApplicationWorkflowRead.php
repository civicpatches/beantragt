<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Access\ApplicationCaseScope;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\UserInterface;

/**
 * Resolves available status changes for the legacy and v1 case reads.
 */
final class ApplicationWorkflowRead {

  /**
   * Preview reason when the previous status is outside the governing workflow.
   */
  public const ROLLBACK_TARGET_NOT_IN_WORKFLOW_REASON = 'target_not_in_workflow';

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly ApplicationCaseScope $caseScope,
    private readonly ?EffectiveWorkflowResolver $workflowResolver,
  ) {}

  /**
   * Returns status options the account may use on the case.
   *
   * @return array{canChangeStatus: bool, reviewCode: string|null, allowedTargets: list<\Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>, correctionTargets: list<\Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>}
   *   Permission, review state and available forward or correction targets.
   */
  public function statusOptions(ApplicationInterface $application, AccountInterface $account): array {
    $resolver = $this->workflowResolver();
    $review = $resolver->reviewCode($application);
    $can_change = $this->caseScope->canChangeStatus($application, $account);
    return [
      'canChangeStatus' => $can_change,
      'reviewCode' => $review,
      'allowedTargets' => $can_change && $review === NULL ? $this->allowedNextStatuses($application, $resolver) : [],
      'correctionTargets' => $can_change && $review !== NULL ? $this->loadStatuses($resolver->correctionTargetIds($application)) : [],
    ];
  }

  /**
   * Loads the effective workflow catalogue in workflow order.
   *
   * @return list<\Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>
   *   The statuses that govern this case.
   */
  public function statuses(ApplicationInterface $application): array {
    return $this->loadStatuses($this->workflowResolver()->governingStatusIds($application));
  }

  /**
   * Resolves the rollback preview after the caller has checked case access.
   *
   * @return array{targetRevision: \Drupal\beantragt_application\Entity\ApplicationInterface, currentStatusRevision: \Drupal\beantragt_application\Entity\ApplicationInterface, targetStatus: \Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface|null, unavailableReason: string|null}|null
   *   The previous status and the revision that introduced the current status.
   */
  public function rollbackPreview(ApplicationInterface $application, AccountInterface $account): ?array {
    $context = $this->rollbackContext($application, $account);
    if ($context === NULL) {
      return NULL;
    }
    $target_id = (int) ($context['targetRevision']->get('field_workflow_status')->target_id ?? 0);
    $target = $this->eligibleRollbackStatus($application, $target_id);
    return $context + [
      'targetStatus' => $target,
      'unavailableReason' => $target === NULL ? self::ROLLBACK_TARGET_NOT_IN_WORKFLOW_REASON : NULL,
    ];
  }

  /**
   * Returns the status change time and the author information staff may see.
   *
   * @return array{created?: int, authorName?: string, authorSystem?: true}
   *   Available revision metadata for the rollback preview.
   */
  public function statusRevisionDetails(ApplicationInterface $revision, AccountInterface $account): array {
    $details = [];
    $created = (int) $revision->getRevisionCreationTime();
    if ($created > 0) {
      $details['created'] = $created;
    }

    $author = $revision->getRevisionUser();
    if ($author instanceof AccountInterface && $author->isAnonymous()) {
      $details['authorSystem'] = TRUE;
    }
    elseif ($author instanceof UserInterface && $author->access('view label', $account)) {
      $details['authorName'] = $author->getDisplayName();
    }
    return $details;
  }

  /**
   * Loads status entities in the order of their supplied IDs.
   *
   * @param int[] $ids
   *   Internal status IDs from the effective workflow resolver.
   *
   * @return list<\Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>
   *   Existing statuses.
   */
  private function loadStatuses(array $ids): array {
    if ($ids === []) {
      return [];
    }
    $loaded = $this->manager->getStorage('workflow_status')->loadMultiple($ids);
    $statuses = [];
    foreach ($ids as $id) {
      if (($loaded[$id] ?? NULL) instanceof WorkflowStatusInterface) {
        $statuses[] = $loaded[$id];
      }
    }
    return $statuses;
  }

  /**
   * Returns the targets that enforcement accepts for this application.
   *
   * Same result as WorkflowManager::isApplicationTransitionAllowed() for
   * every status of the group.
   *
   * The form's transitions when its governing workflow overrides the graph,
   * else the organisation edges of the current status; nothing from a
   * terminal status. Statuses of another group are never targets.
   *
   * @return list<\Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface>
   *   Target statuses.
   */
  private function allowedNextStatuses(ApplicationInterface $application, EffectiveWorkflowResolver $resolver): array {
    $current = $application->get('field_workflow_status')->entity ?? NULL;
    if (!$current instanceof WorkflowStatusInterface || $current->isTerminal()) {
      return [];
    }

    $ids = $resolver->allowedTargetIds($application, $current) ?? $current->getAllowedNextIds();
    $current_id = (int) $current->id();
    $result = [];
    foreach ($this->manager->getStorage('workflow_status')->loadMultiple(array_map('intval', $ids)) as $status) {
      if ($status instanceof WorkflowStatusInterface
        && (int) $status->id() !== $current_id
        && $status->getGroupId() === $current->getGroupId()) {
        $result[] = $status;
      }
    }
    return $result;
  }

  /**
   * Whether "Rückgängig" may lead into a status.
   *
   * Only into a status of the workflow that governs the application's form
   * (EffectiveWorkflowResolver::governingStatusIds(): the published
   * workflow, or for a form without own workflow the statuses its standard
   * reaches), terminal statuses included. An undo is a person's change, and
   * a status the form switched off would bring back its outcome and mail.
   * A status without group restricts nothing, as everywhere in the resolver.
   */
  public function rollbackTargetInWorkflow(ApplicationInterface $application, int $target_status_id): bool {
    return $this->eligibleRollbackStatus($application, $target_status_id) !== NULL;
  }

  /**
   * Loads the previous status if the governing workflow still allows it.
   */
  private function eligibleRollbackStatus(ApplicationInterface $application, int $target_status_id): ?WorkflowStatusInterface {
    $target = $this->manager->getStorage('workflow_status')->load($target_status_id);
    if (!$target instanceof WorkflowStatusInterface) {
      return NULL;
    }
    $group_id = $target->getGroupId();
    if ($group_id === NULL || $group_id <= 0
      || in_array($target_status_id, $this->workflowResolver()->governingStatusIds($application, $group_id), TRUE)) {
      return $target;
    }
    return NULL;
  }

  /**
   * Builds context for undoing the latest distinct workflow status run.
   *
   * @return array{targetRevision: \Drupal\beantragt_application\Entity\ApplicationInterface, currentStatusRevision: \Drupal\beantragt_application\Entity\ApplicationInterface}|null
   *   The earlier target revision and the revision that introduced the current
   *   status run, or NULL when no earlier distinct status exists.
   */
  public function rollbackContext(ApplicationInterface $application, AccountInterface $account): ?array {
    $application_id = $application->id();
    if ($application_id === NULL) {
      return NULL;
    }

    $storage = $this->manager->getStorage('application');
    if (!$storage instanceof RevisionableStorageInterface) {
      return NULL;
    }

    $current_revision_id = (int) $application->getRevisionId();
    $current_status_id = (int) ($application->get('field_workflow_status')->target_id ?? 0);
    if ($current_status_id <= 0) {
      return NULL;
    }

    $current_status_revision = $application;
    $revision_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('id', $application_id)
      ->sort('revision_id', 'DESC')
      ->execute();

    foreach (array_keys($revision_ids) as $revision_id) {
      $revision_id = (int) $revision_id;
      if ($revision_id === $current_revision_id) {
        continue;
      }
      $revision = $storage->loadRevision($revision_id);
      if (!$revision instanceof ApplicationInterface) {
        continue;
      }
      if (!$revision->access('view', $account)) {
        // A rollback cannot skip an invisible intervening scope transition.
        return NULL;
      }
      $revision_status_id = (int) ($revision->get('field_workflow_status')->target_id ?? 0);
      if ($revision_status_id === $current_status_id) {
        $current_status_revision = $revision;
        continue;
      }
      if ($revision_status_id > 0) {
        return [
          'targetRevision' => $revision,
          'currentStatusRevision' => $current_status_revision,
        ];
      }
    }

    return NULL;
  }

  /**
   * Returns the effective workflow resolver.
   */
  private function workflowResolver(): EffectiveWorkflowResolver {
    if (!$this->workflowResolver instanceof EffectiveWorkflowResolver) {
      throw new \LogicException('The effective workflow resolver is not available.');
    }
    return $this->workflowResolver;
  }

}
