<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\RevisionLog;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Reads the audited differences between a correction and its predecessor.
 */
final class ApplicationDataCorrectionHistory {

  private const DATA_CORRECTIONS_PAGE_SIZE = 10;
  private const CURSOR_PURPOSE = 'beantragt_staff_data_corrections_v1';

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly Connection $database,
    private readonly AccountInterface $account,
    private readonly ApplicationDataProtectionService $dataProtection,
    private readonly ProtectedDataGate $protectedDataGate,
  ) {}

  /**
   * Checks the current or historical case and its submitted data.
   *
   * The v1 route also requires reveal permission, since even corrections to
   * unflagged fields can contain personal data in values and free-text reasons.
   */
  public function canRead(ApplicationInterface $application, bool $v1 = FALSE): bool {
    return $application->access('view all revisions', $this->account)
      && $application->get('field_data')->access('view', $this->account)
      && (!$v1 || $this->canRevealProtectedData($application));
  }

  /**
   * Encodes a revision boundary for this case and reader.
   */
  public function cursor(ApplicationInterface $application, int $revision_id): string {
    return StaffApiCursor::encode((string) $revision_id, $this->cursorContext($application), self::CURSOR_PURPOSE);
  }

  /**
   * Reads a boundary previously issued to this reader for this case.
   */
  public function revisionBoundary(ApplicationInterface $application, mixed $cursor): ?int {
    $value = StaffApiCursor::decode($cursor, $this->cursorContext($application), self::CURSOR_PURPOSE);
    return $value !== NULL && ctype_digit($value) && (int) $value > 0 ? (int) $value : NULL;
  }

  /**
   * Binds tokens to an application and the reader who received them.
   */
  private function cursorContext(ApplicationInterface $application): string {
    return $application->uuid() . ':' . $this->account->id();
  }

  /**
   * Checks the staff reveal permission in the effective scope.
   */
  private function canRevealProtectedData(ApplicationInterface $application): bool {
    return $this->account->hasPermission('view protected application data')
      && $this->protectedDataGate->allows($application, $this->account);
  }

  /**
   * Projects corrections from the saved revision and its immediate predecessor.
   *
   * @return array{0: array, 1: int|null}
   *   A page of corrections and the exclusive revision cursor, if any.
   */
  public function page(ApplicationInterface $application, ?int $before_revision_id, bool $v1 = FALSE): array {
    $storage = $this->manager->getStorage('application');
    if (!$storage instanceof RevisionableStorageInterface
      || !$this->canRead($application, $v1)
      || (json_decode($application->getData() ?? '', TRUE)['_anonymized'] ?? FALSE) === TRUE) {
      return [[], NULL];
    }
    // Select only likely correction revisions before loading submitted data.
    // The revision log decoder below verifies the actual event.
    $query = $this->database->select('application_revision', 'r')->fields('r', ['revision_id'])
      ->condition('r.id', $application->id())
      ->condition('r.revision_id', (int) $application->getRevisionId(), '<=')
      ->condition('r.revision_log_message', '%' . $this->database->escapeLike('"data_edited"') . '%', 'LIKE')
      ->orderBy('r.revision_id', 'DESC')->range(0, self::DATA_CORRECTIONS_PAGE_SIZE + 1);
    $query->addExpression('(SELECT MAX(p.revision_id) FROM {application_revision} p WHERE p.id = r.id AND p.revision_id < r.revision_id)', 'previous_revision_id');
    if ($before_revision_id !== NULL) {
      $query->condition('r.revision_id', $before_revision_id, '<');
    }
    $rows = $query->execute()->fetchAll();
    $next_before = count($rows) > self::DATA_CORRECTIONS_PAGE_SIZE ? (int) $rows[self::DATA_CORRECTIONS_PAGE_SIZE - 1]->revision_id : NULL;
    $corrections = [];
    $revealed_protected_data = FALSE;
    foreach (array_slice($rows, 0, self::DATA_CORRECTIONS_PAGE_SIZE) as $row) {
      $revision = $storage->loadRevision($row->revision_id);
      if (!$revision instanceof ApplicationInterface) {
        continue;
      }
      $log = RevisionLog::decode((string) $revision->getRevisionLogMessage());
      if (!in_array('data_edited', $log['events'] ?? [], TRUE)) {
        continue;
      }
      // A moved case can contain revisions created before the move.
      $before = $row->previous_revision_id === NULL ? NULL : $storage->loadRevision($row->previous_revision_id);
      if (!$before instanceof ApplicationInterface
        || !$this->canRead($revision, $v1)
        || !$this->canRead($before, $v1)) {
        continue;
      }
      $requires_reveal = !$v1 && ($this->dataProtection->applicationRequiresProtectedReveal($before)
        || $this->dataProtection->applicationRequiresProtectedReveal($revision));
      if ($requires_reveal && (!$this->canRevealProtectedData($application)
        || !$this->canRevealProtectedData($before)
        || !$this->canRevealProtectedData($revision))) {
        continue;
      }
      $old_data = $this->dataProtection->revealDataJson($before->getData());
      $new_data = $this->dataProtection->revealDataJson($revision->getData());
      $changes = [];
      foreach (array_keys($old_data + $new_data) as $field) {
        $before_present = array_key_exists($field, $old_data);
        $after_present = array_key_exists($field, $new_data);
        $old_value = $old_data[$field] ?? NULL;
        if ($before_present !== $after_present || $old_value !== ($new_data[$field] ?? NULL)) {
          $changes[] = $v1
            ? ['field' => (string) $field, 'before' => $old_value, 'after' => $new_data[$field] ?? NULL]
            : ['field' => (string) $field, 'oldValue' => $old_value, 'hadOldValue' => $before_present];
        }
      }
      $author = $revision->getRevisionUser();
      $visible_author = $author?->access('view label', $this->account) ? $author : NULL;
      $revision_id = (int) $row->revision_id;
      $timestamp = (int) $revision->getRevisionCreationTime();
      $entry = $v1
        ? [
          'id' => $this->cursor($application, $revision_id),
          'timestamp' => date(\DateTimeInterface::ATOM, $timestamp ?: $revision->getCreatedTime()),
          'author' => $visible_author === NULL ? NULL : [
            'id' => $visible_author->uuid(),
            'name' => $visible_author->getDisplayName(),
          ],
        ] + RevisionLog::signInSummary($log ?? [])
        : [
          'kind' => 'data_edited',
          'revisionId' => $revision_id,
          'timestamp' => $timestamp > 0 ? date(\DateTimeInterface::ATOM, $timestamp) : '',
          'author' => $visible_author === NULL ? ['label' => NULL] : [
            'id' => (int) $revision->getRevisionUserId(),
            'label' => $visible_author->getDisplayName(),
          ],
        ];
      $corrections[] = $entry + [
        'reason' => ($log['message'] ?? '') !== '' ? $log['message'] : NULL,
        'changes' => $changes,
      ];
      $revealed_protected_data = $revealed_protected_data || $requires_reveal;
    }
    if (!$v1 && $revealed_protected_data) {
      $this->dataProtection->logProtectedReveal($application, $this->account, 'admin_data_history');
    }
    return [$corrections, $next_before];
  }

}
