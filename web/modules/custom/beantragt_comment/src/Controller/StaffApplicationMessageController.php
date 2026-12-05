<?php

declare(strict_types=1);

namespace Drupal\beantragt_comment\Controller;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\ApplicationIdempotency;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_application\Service\ProtectedDataGate;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\StaffApplicationIdempotency;
use Drupal\beantragt_application\Service\StaffCreationResult;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\beantragt_comment\Service\ApplicationComments;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\FileInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Exposes case messages and their attachments under the staff v1 contract.
 */
final class StaffApplicationMessageController implements ContainerInjectionInterface {

  public function __construct(
    private readonly StaffApplicationAccess $access,
    private readonly StaffApplicationIdempotency $idempotency,
    private readonly ApplicationComments $comments,
    private readonly ApplicationDependentMutationLock $caseLock,
    private readonly Connection $database,
    private readonly AccountInterface $account,
    private readonly ApplicationDataProtectionService $dataProtection,
    private readonly ProtectedDataGate $protectedDataGate,
    private readonly ProtectedAccessLog $accessLog,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('beantragt_application.staff_access'),
      $container->get('beantragt_application.staff_idempotency'),
      $container->get('beantragt_comment.application_comments'),
      $container->get('beantragt_application.dependent_mutation_lock'),
      $container->get('database'),
      $container->get('current_user'),
      $container->get('beantragt_application.data_protection'),
      $container->get('beantragt_application.protected_data_gate'),
      $container->get('beantragt_application.protected_access_log'),
    );
  }

  /**
   * Lists published case messages and notes using UUIDs.
   */
  public function messages(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->bind($request, $application_uuid);
    if ($binding instanceof JsonResponse) {
      return $binding;
    }

    $application = $binding['application'];
    $protected_identity = $this->dataProtection->applicationHasProtectedIdentityLinkage($application);
    $may_reveal = $this->account->hasPermission('view protected application data')
      && $this->protectedDataGate->allows($application, $this->account);
    $revealed = FALSE;
    $messages = [];
    foreach ($this->comments->visibleComments($application) as $comment) {
      $owner = $comment->get('uid')->entity;
      $author_role = $comment->getAuthorRole();
      $protected_author = $protected_identity && $author_role === 'citizen';
      $author = NULL;
      if ($owner instanceof UserInterface && (int) $owner->id() > 0 && (!$protected_author || $may_reveal)) {
        $author = ['id' => $owner->uuid(), 'name' => $owner->getDisplayName()];
        $revealed = $revealed || $protected_author;
      }
      $attachments = [];
      foreach ($comment->get('field_attachments')->referencedEntities() as $file) {
        $size = $file instanceof FileInterface ? $this->comments->messageAttachmentSize($file) : NULL;
        if ($file instanceof FileInterface && $size !== NULL) {
          $attachments[] = [
            'id' => $file->uuid(),
            'filename' => $file->getFilename(),
            'mimeType' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $size,
          ];
        }
      }
      $messages[] = [
        'id' => $comment->uuid(),
        'body' => $comment->getBody() ?? '',
        'authorRole' => $author_role,
        'visibility' => $comment->getVisibility(),
        'createdAt' => gmdate('c', $comment->getCreatedTime()),
        'attachments' => $attachments,
        'author' => $author,
      ];
    }
    if ($revealed) {
      $this->accessLog->record($application, $this->account, 'staff_message_authors', deduplicate: FALSE);
    }
    return StaffApiResponse::success($messages, [
      'resource' => 'staffApplicationMessages',
      'count' => count($messages),
    ]);
  }

  /**
   * Creates a message once per key and returns only the retained result.
   */
  public function createMessage(string $application_uuid, Request $request): Response {
    $binding = $this->bind($request, $application_uuid);
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $author_role = $this->comments->hasStaffCommentAccess($binding['application']) ? 'staff' : 'citizen';
    $body = $this->messageBody($request);
    $text = ApplicationComments::normalizeBody($body['text']);
    $receipts = array_map('strtolower', $body['attachments'] ?? []);
    $visibility = $body['visibility'];
    if ($visibility === 'internal' && !$this->comments->canReadInternalComment($binding['application'])) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated account cannot write an internal note for this application.');
    }

    return $this->idempotency->run(
      $request->headers->get('Idempotency-Key'),
      $this->account,
      (string) $request->attributes->get('_route'),
      $application_uuid,
      ApplicationIdempotency::hashBody($body),
      function () use ($binding, $request, $text, $author_role, $visibility, $receipts): StaffCreationResult|JsonResponse {
        try {
          return $this->withCurrentCase($binding, function (ApplicationInterface $current) use ($request, $text, $author_role, $visibility, $receipts): StaffCreationResult {
            return $this->comments->createStaffMessage(
              $current,
              $request,
              $text,
              $author_role,
              $visibility,
              $receipts,
            );
          });
        }
        catch (StaffApiException $exception) {
          if ($exception->getStatusCode() >= 500) {
            throw $exception;
          }
          return $this->staffError($exception);
        }
      },
      render: static fn(StaffCreationResult $result): JsonResponse => StaffApiResponse::success([
        'id' => $result->id,
        'statusChanged' => $result->statusId !== NULL,
        'statusId' => $result->statusId,
      ], ['resource' => 'staffApplicationMessage']),
    );
  }

  /**
   * Stages a private attachment for this account and case.
   */
  public function upload(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->bind($request, $application_uuid);
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $files = $request->files->all();
    if ($request->request->count() !== 0 || array_keys($files) !== ['file'] || !$files['file'] instanceof UploadedFile) {
      throw new StaffApiException(400, 'request.invalid', 'The multipart body must contain exactly one file field.');
    }
    try {
      return $this->withCurrentCase($binding, fn(ApplicationInterface $current): JsonResponse => $this->comments->uploadStaffAttachment($current, $request, $files['file']));
    }
    catch (StaffApiException $exception) {
      return $this->staffError($exception);
    }
  }

  /**
   * Delivers bytes only when both nested UUIDs identify a visible attachment.
   */
  public function download(string $application_uuid, string $message_uuid, string $file_uuid, Request $request): Response {
    $binding = $this->bind($request, $application_uuid);
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    try {
      return $this->comments->downloadMessageAttachment($binding['application'], strtolower($file_uuid), strtolower($message_uuid));
    }
    catch (NotFoundHttpException $exception) {
      throw new StaffApiException(404, 'attachment.not_found', 'Attachment not found.', previous: $exception);
    }
  }

  /**
   * Applies workspace and legacy comment access before reading inputs.
   *
   * @return array{scope: array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}, application: \Drupal\beantragt_application\Entity\ApplicationInterface}|\Symfony\Component\HttpFoundation\JsonResponse
   *   The bound case or the workspace or case error.
   */
  private function bind(Request $request, string $uuid): array|JsonResponse {
    $binding = $this->access->bindApplication($request, strtolower($uuid));
    if (is_array($binding) && !$this->comments->canAccessApplicationComments($binding['application'])) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated account cannot access comments for this application.');
    }
    return $binding;
  }

  /**
   * Checks a strictly shaped request and the legacy normalized text limit.
   *
   * @return array{visibility: string, text: string, attachments?: list<string>}
   *   The original body values for idempotency and message creation.
   */
  private function messageBody(Request $request): array {
    try {
      $value = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new StaffApiException(400, 'request.invalid', 'The request body must be valid JSON.', previous: $exception);
    }
    $body = $value instanceof \stdClass ? get_object_vars($value) : [];
    $attachments = $body['attachments'] ?? [];
    if (array_diff(array_keys($body), ['visibility', 'text', 'attachments']) !== []
      || !in_array($body['visibility'] ?? NULL, ['public', 'internal'], TRUE)
      || !is_string($body['text'] ?? NULL)
      || (array_key_exists('attachments', $body) && !is_array($body['attachments']))
      || count($attachments) > ApplicationComments::MAX_ATTACHMENTS) {
      throw new StaffApiException(400, 'request.invalid', 'Expected visibility, text and up to five attachment receipts.');
    }
    $text = ApplicationComments::normalizeBody($body['text']);
    if (mb_strlen($body['text']) > ApplicationComments::MAX_BODY_LENGTH || ($text === '' && $attachments === [])) {
      throw new StaffApiException(400, 'request.invalid', 'Text must be at most 5000 characters and contain a message after normalization unless attachments are supplied.');
    }
    foreach ($attachments as $receipt) {
      if (!is_string($receipt) || preg_match('/\A' . Uuid::VALID_PATTERN . '\z/i', $receipt) !== 1) {
        throw new StaffApiException(400, 'request.invalid', 'Each attachment receipt must be a UUID.');
      }
    }
    return $body;
  }

  /**
   * Checks fresh case visibility under the shared mutation lease.
   *
   * @param array{scope: array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}, application: \Drupal\beantragt_application\Entity\ApplicationInterface} $binding
   *   The authorized workspace and case.
   * @param callable(\Drupal\beantragt_application\Entity\ApplicationInterface): T $write
   *   The write to run while the lease is held.
   *
   * @return T
   *   The write result.
   *
   * @template T of StaffCreationResult|JsonResponse
   */
  private function withCurrentCase(array $binding, callable $write): StaffCreationResult|JsonResponse {
    $application = $binding['application'];
    $accepts_unconfirmed = $this->account->hasPermission('administer application entities');
    $owner = new \stdClass();
    try {
      if (!$this->caseLock->acquireCase($application, $owner)) {
        throw new StaffApiException(423, 'application.locked', 'Application is currently being changed.');
      }

      // Check E5 against a current row even inside a repeatable-read snapshot.
      // Keep the lease through the service's own transaction and status save.
      $transaction = $this->database->startTransaction();
      try {
        $query = $this->database->select('application', 'a');
        $query->fields('a', ['uuid', 'revision_id', 'changed', 'field_email_confirmed']);
        $query->condition('id', $application->id());
        $query->forUpdate();
        $row = $query->execute()?->fetchAssoc();
        $current = $row && $row['uuid'] === $application->uuid()
          ? $this->caseLock->loadCurrentApplication((int) $application->id())
          : NULL;
        $current = $this->access->requireBoundApplicationVisible($binding['scope'], $current, TRUE);
        if (!$accepts_unconfirmed && !(bool) $row['field_email_confirmed']) {
          throw new StaffApiException(403, 'application.forbidden', 'The application email is not confirmed.');
        }
        if ((int) $current->getRevisionId() !== (int) $row['revision_id']
          || $current->getChangedTime() !== (int) $row['changed']) {
          throw new StaffApiException(423, 'application.locked', 'Application is currently being changed.');
        }
        $transaction->commitOrRelease();
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
      return $write($current);
    }
    finally {
      $this->caseLock->release($owner);
    }
  }

  /**
   * Renders a staff refusal and exposes the flood window on rate limits.
   */
  private function staffError(StaffApiException $exception): JsonResponse {
    $response = StaffApiResponse::error($exception->errorCode, $exception->getMessage(), $exception->getStatusCode());
    if ($exception->getStatusCode() === 429) {
      $response->headers->set('Retry-After', (string) ApplicationComments::FLOOD_WINDOW);
    }
    return $response;
  }

}
