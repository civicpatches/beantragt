<?php

declare(strict_types=1);

namespace Drupal\beantragt_comment\Service;

use Drupal\beantragt_application\Access\ApplicationCommentStaffScope;
use Drupal\beantragt_application\Entity\Application;
use Drupal\beantragt_application\Entity\ApplicationAttachmentInterface;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationDependentMutationLock;
use Drupal\beantragt_application\Service\AttachmentFileIntegrity;
use Drupal\beantragt_application\Service\AttachmentScanResult;
use Drupal\beantragt_application\Service\AttachmentScanService;
use Drupal\beantragt_application\Service\AttachmentScanServiceInterface;
use Drupal\beantragt_application\Service\AttachmentStorageQuota;
use Drupal\beantragt_application\Service\ConfirmedApplicationMailbox;
use Drupal\beantragt_application\Service\StaffCreationResult;
use Drupal\beantragt_application\Service\TenantScopedEntityQuery;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\beantragt_comment\Entity\ApplicationCommentInterface;
use Drupal\beantragt_roles_api\BeantragtRoles;
use Drupal\beantragt_private_files\Paths;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_workflow\Service\SemanticStatusChanger;
use Drupal\beantragt_workflow_status\Entity\WorkflowStatusInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\group\Entity\GroupInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shared application comment, attachment and request-info operations.
 */
class ApplicationComments {

  /**
   * Public API version emitted by v1 comment endpoints.
   */
  protected const API_VERSION = '1.0';

  /**
   * Maximum allowed body length.
   */
  public const MAX_BODY_LENGTH = 5000;

  /**
   * Default page size for v1 comment lists.
   */
  protected const DEFAULT_LIMIT = 20;

  /**
   * Maximum page size for v1 comment lists.
   */
  protected const MAX_LIMIT = 100;

  /**
   * Maximum offset accepted by v1 comment lists.
   */
  protected const MAX_OFFSET = 10000;

  /**
   * Pseudo field id used for comment attachment claim entities.
   */
  protected const COMMENT_ATTACHMENT_FIELD_ID = 'comment_attachment';

  /**
   * Comment attachment claim token lifetime in seconds.
   */
  protected const CLAIM_TTL = 21600;

  /**
   * Context used for staff receipts, distinct from legacy and citizen claims.
   */
  private const STAFF_RECEIPT_CONTEXT = 'staff_application_message';

  /**
   * Private directory reserved for staff receipt files.
   */
  public const STAFF_RECEIPT_DIRECTORY = 'private://staff_message_attachments/';

  /**
   * Private directory for legacy and citizen comment attachments.
   */
  public const COMMENT_ATTACHMENT_DIRECTORY = 'private://application_comments/';

  /**
   * Flood window in seconds for comment mutations.
   */
  public const FLOOD_WINDOW = 60;

  /**
   * General comment create limit per citizen/IP.
   */
  protected const COMMENT_CREATE_FLOOD_LIMIT = 20;

  /**
   * Application-scoped comment create limit per citizen/IP.
   */
  protected const COMMENT_CREATE_TARGET_FLOOD_LIMIT = 10;

  /**
   * General comment attachment upload limit per citizen/IP.
   */
  protected const COMMENT_ATTACHMENT_UPLOAD_FLOOD_LIMIT = 10;

  /**
   * Application-scoped comment attachment upload limit per citizen/IP.
   */
  protected const COMMENT_ATTACHMENT_UPLOAD_TARGET_FLOOD_LIMIT = 5;

  /**
   * Base64url claim token shape.
   */
  protected const CLAIM_TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

  /**
   * UUID validation pattern for public inputs.
   */
  protected const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  /**
   * Maximum attachments per comment.
   */
  public const MAX_ATTACHMENTS = 5;

  /**
   * Allowed file extensions for uploads.
   */
  protected const ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

  /**
   * Allowed MIME types by extension.
   */
  protected const ALLOWED_MIMES = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
  ];

  /**
   * Maximum file size in bytes (10 MB).
   */
  protected const MAX_FILE_SIZE = 10485760;

  /**
   * Maximum filename length persisted for comment uploads.
   */
  protected const MAX_FILENAME_LENGTH = 180;

  /**
   * Application owner for a mutation lock held by this service.
   */
  private ?ApplicationInterface $applicationMutationLockOwner = NULL;

  /**
   * Whether the last status lookup asked the governing workflow.
   *
   * Set by resolveSemanticStatusId(); a miss after such a lookup is a normal
   * outcome, any other miss is logged.
   */
  private bool $requestInfoWorkflowAsked = FALSE;

  /**
   * Constructs the application comment service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current account.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger channel.
   * @param \Drupal\beantragt_private_files\PrivateFileStore|null $privateFiles
   *   The private file store.
   * @param \Drupal\beantragt_application\Service\TenantScopedEntityQuery $tenantScopedEntityQuery
   *   The tenant-scoped entity query service.
   * @param \Drupal\Core\Access\CsrfTokenGenerator|null $csrfToken
   *   The CSRF token generator.
   * @param \Drupal\Core\Lock\LockBackendInterface|null $lock
   *   The lock backend.
   * @param \Drupal\Component\Datetime\TimeInterface|null $time
   *   The time service.
   * @param \Drupal\Core\Flood\FloodInterface|null $flood
   *   The flood service.
   * @param \Drupal\Core\Database\Connection|null $database
   *   The database connection.
   * @param \Drupal\beantragt_application\Service\AttachmentScanServiceInterface|null $attachmentScanner
   *   The attachment scanner.
   * @param \Drupal\beantragt_application\Service\AttachmentStorageQuota|null $attachmentStorageQuota
   *   The tenant attachment storage quota service.
   * @param \Drupal\beantragt_application\Service\ApplicationDependentMutationLock|null $applicationMutationLock
   *   The shared application mutation lock service.
   * @param \Drupal\beantragt_workflow\Service\SemanticStatusChanger|null $semanticStatuses
   *   The semantic status changer, which knows the governing workflow.
   * @param \Drupal\beantragt_application\Service\ConfirmedApplicationMailbox|null $confirmedMailbox
   *   The confirmed anonymous application ownership service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
    protected readonly LoggerInterface $logger,
    protected readonly ?PrivateFileStore $privateFiles,
    protected readonly TenantScopedEntityQuery $tenantScopedEntityQuery,
    protected readonly ?CsrfTokenGenerator $csrfToken = NULL,
    protected readonly ?LockBackendInterface $lock = NULL,
    protected readonly ?TimeInterface $time = NULL,
    protected readonly ?FloodInterface $flood = NULL,
    protected readonly ?Connection $database = NULL,
    protected readonly ?AttachmentScanServiceInterface $attachmentScanner = NULL,
    protected readonly ?AttachmentStorageQuota $attachmentStorageQuota = NULL,
    protected readonly ?ApplicationDependentMutationLock $applicationMutationLock = NULL,
    protected readonly ?SemanticStatusChanger $semanticStatuses = NULL,
    protected readonly ?ConfirmedApplicationMailbox $confirmedMailbox = NULL,
  ) {}

  /**
   * Lists all comments for an application.
   *
   * @param string $application_id
   *   The application entity ID or UUID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON array of comments sorted by created ASC.
   */
  public function list(string $application_id): JsonResponse {
    $application = $this->loadApplication($application_id);
    if (!$application instanceof ApplicationInterface) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    // Use the same response as a missing application to avoid disclosing it.
    if (!$this->canAccessApplicationComments($application)) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    $comments = [];
    foreach ($this->visibleComments($application) as $comment) {
      $attachments = [];
      if (!$comment->get('field_attachments')->isEmpty()) {
        foreach ($comment->get('field_attachments') as $item) {
          $file = $this->manager->getStorage('file')->load($item->getValue()['target_id']);
          $size = $file instanceof FileInterface ? $this->messageAttachmentSize($file) : NULL;
          if ($file instanceof FileInterface && $size !== NULL) {
            $attachments[] = [
              'id' => (string) $file->uuid(),
              'filename' => $file->getFilename(),
              'url' => Url::fromRoute('beantragt_comment.attachment_download', [
                'application_id' => $application_id,
                'file_uuid' => (string) $file->uuid(),
              ])->toString(),
              'size' => $size,
            ];
          }
        }
      }

      $comments[] = [
        'id' => (int) $comment->id(),
        // Additive internal projection; v1 already uses the public UUID.
        'uuid' => (string) $comment->uuid(),
        'body' => $comment->getBody() ?? '',
        'authorRole' => $comment->getAuthorRole(),
        'visibility' => $comment->getVisibility(),
        'createdAt' => $this->formatTimestamp($comment->getCreatedTime()),
        'attachments' => $attachments,
      ];
    }

    $response = new JsonResponse(['data' => $comments]);
    $response->setPrivate();
    $response->setMaxAge(0);

    return $response;
  }

  /**
   * Loads published comments in chronological order with legacy visibility.
   *
   * @return list<\Drupal\beantragt_comment\Entity\ApplicationCommentInterface>
   *   The visible comments.
   */
  public function visibleComments(ApplicationInterface $application): array {
    $storage = $this->manager->getStorage('application_comment');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_application', (int) $application->id())
      ->condition('status', 1)
      ->sort('created', 'ASC')
      ->execute();
    $comments = [];
    if ($ids !== []) {
      $can_view_internal = $this->canReadInternalComment($application);
      foreach ($storage->loadMultiple($ids) as $comment) {
        if ($comment instanceof ApplicationCommentInterface && $this->commentVisibleToCurrentUser($comment, $can_view_internal)) {
          $comments[] = $comment;
        }
      }
    }
    return $comments;
  }

  /**
   * Applies the legacy text normalization before storing a message.
   */
  public static function normalizeBody(string $body): string {
    return trim(strip_tags($body));
  }

  /**
   * Lists comments for an application in the public v1 shape.
   *
   * @param string $application_uuid
   *   The application UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   Public v1 comment list response.
   */
  public function listV1(string $application_uuid, Request $request): JsonResponse {
    $auth_error = $this->authorizeApiV1('view application_comment entities');
    if ($auth_error instanceof JsonResponse) {
      return $auth_error;
    }

    $pagination = $this->parsePagination($request);
    if ($pagination instanceof JsonResponse) {
      return $pagination;
    }

    $application = $this->loadScopedApplicationV1($application_uuid, $request);
    if ($application instanceof JsonResponse) {
      return $application;
    }

    if (!$this->canAccessApplicationComments($application)) {
      return $this->applicationNotFoundV1();
    }

    $comment_storage = $this->manager->getStorage('application_comment');
    $ids = $comment_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_application', (int) $application->id())
      ->condition('status', 1)
      ->condition('field_visibility', 'public')
      ->sort('created', 'ASC')
      ->range($pagination['offset'], $pagination['limit'] + 1)
      ->execute();

    $comments = [];
    foreach ($comment_storage->loadMultiple($ids) as $comment) {
      if ($comment instanceof ApplicationCommentInterface) {
        if ($comment->isInternal()) {
          continue;
        }
        $comments[] = $this->normalizeCommentV1($comment);
      }
    }

    $has_more = count($comments) > $pagination['limit'];
    $comments = array_slice($comments, 0, $pagination['limit']);

    return $this->noStoreResponse([
      'data' => $comments,
      'meta' => [
        'apiVersion' => self::API_VERSION,
        'resource' => 'applicationComments',
        'count' => count($comments),
        'page' => $this->paginationMeta($pagination['limit'], $pagination['offset'], $has_more),
      ],
    ]);
  }

  /**
   * Creates a new comment on an application.
   *
   * @param string $application_id
   *   The application entity ID or UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The created comment or an error response.
   */
  public function add(string $application_id, Request $request): JsonResponse {
    $application = $this->loadApplication($application_id);
    if (!$application instanceof ApplicationInterface) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    // Use the same response as a missing application to avoid disclosing it.
    if (!$this->canAccessApplicationComments($application)) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    $flood_response = $this->commentFloodResponse($request, $application, 'create', legacy: TRUE);
    if ($flood_response !== NULL) {
      return $flood_response;
    }

    $decoded = json_decode($request->getContent());
    if (!$decoded instanceof \stdClass) {
      return new JsonResponse(
        ['error' => 'Invalid JSON body.'],
        Response::HTTP_BAD_REQUEST,
      );
    }
    $data = (array) $decoded;

    $body = $data['body'] ?? '';
    if (!is_string($body)) {
      return new JsonResponse(
        ['error' => 'The body field is required.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $body = self::normalizeBody($body);
    if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
      return new JsonResponse(
        ['error' => 'The body must not exceed ' . self::MAX_BODY_LENGTH . ' characters.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $author_role = $this->hasStaffCommentAccess($application) ? 'staff' : 'citizen';

    $visibility = $this->validatedCommentVisibility($data['visibility'] ?? NULL, $author_role);
    if ($visibility instanceof JsonResponse) {
      return $visibility;
    }
    if ($visibility === 'internal' && !$this->canReadInternalComment($application)) {
      return $this->internalCommentForbidden();
    }

    $attachment_ids = array_key_exists('attachment_ids', $data) ? $data['attachment_ids'] : [];
    if (!is_array($attachment_ids)) {
      return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
    if (count($attachment_ids) > self::MAX_ATTACHMENTS) {
      return new JsonResponse(
        ['error' => 'Maximum ' . self::MAX_ATTACHMENTS . ' attachments allowed.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $application_entity_id = (int) $application->id();
    $valid_files = [];
    if ($attachment_ids !== []) {
      $file_storage = $this->manager->getStorage('file');
      foreach ($attachment_ids as $fid) {
        if (!is_int($fid) || $fid <= 0 || isset($valid_files[$fid])) {
          return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $file = $file_storage->load($fid);
        $account_id = (int) $this->account->id();
        if (!$file instanceof FileInterface
          || $account_id <= 0
          || (int) $file->getOwnerId() !== $account_id
          || !$this->legacyCommentUploadMatchesApplication($file, $application_entity_id)) {
          return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $scanned = $this->readAndScanMessageFile($file);
        if ($scanned instanceof JsonResponse) {
          return $scanned;
        }
        unset($scanned);
        $valid_files[$fid] = $file;
      }
    }
    if ($body === '' && $valid_files === []) {
      return new JsonResponse(
        ['error' => 'Please write a message or add an attachment.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $tenant_quota_lock_name = NULL;
    $legacy_claim_locks = [];
    $legacy_claim_reservations = [];
    if ($valid_files !== []) {
      $legacy_claim_reservations = $this->legacyCommentAttachmentReservations($application, $valid_files);
      $legacy_claim_locks = $this->acquireCommentAttachmentLocks($legacy_claim_reservations);
      if ($legacy_claim_locks === NULL) {
        return new JsonResponse(
          ['error' => 'Attachment claim is currently being processed.'],
          Response::HTTP_CONFLICT,
        );
      }
      $revalidated_claims = $this->revalidateMessageAttachmentReservations(
        $application,
        $valid_files,
        $legacy_claim_reservations,
      );
      if ($revalidated_claims instanceof JsonResponse) {
        $this->releaseCommentAttachmentLocks($legacy_claim_locks);
        return $revalidated_claims;
      }
      $valid_files = $revalidated_claims['files'];
      $legacy_claim_reservations = $revalidated_claims['attachments'];
      $valid_attachment_bytes = $revalidated_claims['plaintextBytes'];
      $tenant_quota_lock_name = $this->acquireTenantQuotaLockForApplication($application);
      if ($tenant_quota_lock_name === FALSE) {
        $this->releaseCommentAttachmentLocks($legacy_claim_locks);
        return new JsonResponse(
          ['error' => 'Tenant attachment storage quota is currently being checked.'],
          Response::HTTP_CONFLICT,
        );
      }
      $tenant_quota_response = $this->tenantStorageQuotaResponse($application, $valid_attachment_bytes);
      if ($tenant_quota_response instanceof JsonResponse) {
        $this->releaseTenantQuotaLock($tenant_quota_lock_name);
        $this->releaseCommentAttachmentLocks($legacy_claim_locks);
        return $tenant_quota_response;
      }
    }

    $application_lock_name = $this->acquireApplicationMutationLock($application);
    if ($application_lock_name === FALSE) {
      $this->releaseTenantQuotaLock($tenant_quota_lock_name);
      $this->releaseCommentAttachmentLocks($legacy_claim_locks);
      return new JsonResponse(
        ['error' => 'The application is currently being deleted or delivered.'],
        Response::HTTP_CONFLICT,
      );
    }

    try {
      $current = $this->applicationMutationLock?->loadCurrentApplication($application_entity_id) ?? $application;
      if ($visibility === 'internal' && !$this->canReadInternalComment($current)) {
        return $this->internalCommentForbidden();
      }
      $comment = $this->persistMessage($current, $body, $author_role, $visibility, $valid_files, $legacy_claim_reservations);
      $status_changed = $author_role === 'staff' && $visibility === 'public' && $this->markApplicationRequestInfo($current);
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to save application comment: @message', [
        '@message' => $e->getMessage(),
      ]);
      return new JsonResponse(
        ['error' => 'Failed to save comment.'],
        Response::HTTP_INTERNAL_SERVER_ERROR,
      );
    }
    finally {
      $this->releaseMessageLocks($tenant_quota_lock_name, $legacy_claim_locks, $application_lock_name);
    }

    return new JsonResponse(
      [
        'data' => [
          'id' => (int) $comment->id(),
          // Additive internal projection; v1 already uses the public UUID.
          'uuid' => (string) $comment->uuid(),
          'body' => $comment->getBody() ?? '',
          'authorRole' => $comment->getAuthorRole(),
          'visibility' => $comment->getVisibility(),
          'createdAt' => $this->formatTimestamp($comment->getCreatedTime()),
          'attachments' => [],
          'statusChanged' => $status_changed,
        ],
      ],
      Response::HTTP_CREATED,
    );
  }

  /**
   * Atomically saves a message, its files and their claimed reservations.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The locked application receiving the message.
   * @param string $body
   *   Normalized text.
   * @param string $author_role
   *   The server-derived role.
   * @param string $visibility
   *   The validated visibility.
   * @param \Drupal\file\FileInterface[] $files
   *   The locked and revalidated files.
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $reservations
   *   The locked and revalidated reservations, keyed by entity ID.
   * @param bool $staff_receipts
   *   Whether to consume staff receipts using current database state.
   */
  private function persistMessage(ApplicationInterface $application, string $body, string $author_role, string $visibility, array $files, array $reservations, bool $staff_receipts = FALSE): ApplicationCommentInterface {
    $comment = $this->manager->getStorage('application_comment')->create([
      'field_application' => (int) $application->id(),
      'field_body' => $body,
      'field_author_role' => $author_role,
      'field_visibility' => $visibility,
      'uid' => $this->account->id(),
      'status' => 1,
    ]);
    if (!$comment instanceof ApplicationCommentInterface) {
      throw new \UnexpectedValueException('Application comment storage returned an unexpected entity type.');
    }
    if ($files !== []) {
      $comment->set('field_attachments', array_values(array_map(
        static fn(FileInterface $file): array => ['target_id' => (int) $file->id()],
        $files,
      )));
    }

    $transaction = $files !== [] ? $this->database?->startTransaction() : NULL;
    try {
      if ($staff_receipts) {
        foreach ($reservations as $receipt) {
          $this->consumeStaffReceipt($application, $receipt);
        }
      }
      foreach ($files as $file) {
        $file->setPermanent();
        $file->save();
        if (!$staff_receipts) {
          $this->claimMessageAttachmentReservation($application, $file, $reservations);
        }
      }
      $comment->save();
      $transaction?->commitOrRelease();
    }
    catch (\Throwable $exception) {
      if ($transaction !== NULL) {
        $transaction->rollBack();
        $this->manager->getStorage('file')->resetCache(array_map(
          static fn(FileInterface $file): int => (int) $file->id(),
          $files,
        ));
        $this->resetCommentAttachmentCache($reservations);
        if ($comment->id() !== NULL) {
          $this->manager->getStorage('application_comment')->resetCache([$comment->id()]);
        }
      }
      throw $exception;
    }
    return $comment;
  }

  /**
   * Releases each shared write lock even if another release fails.
   */
  private function releaseMessageLocks(string|false|null $quota, array $claims, string|false|null $case = NULL): void {
    try {
      $this->releaseTenantQuotaLock($quota);
    }
    finally {
      try {
        $this->releaseCommentAttachmentLocks($claims);
      }
      finally {
        if (is_string($case)) {
          $this->releaseApplicationMutationLock($case);
        }
      }
    }
  }

  /**
   * Creates a staff message while the caller holds the shared case lock.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The bound case, freshly read under the lock.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The authenticated request used for flood accounting.
   * @param string $body
   *   Normalized message text.
   * @param string $author_role
   *   The role resolved by legacy comment access.
   * @param string $visibility
   *   The validated visibility.
   * @param list<string> $receipt_ids
   *   The distinct upload receipt UUIDs.
   */
  public function createStaffMessage(ApplicationInterface $application, Request $request, string $body, string $author_role, string $visibility, array $receipt_ids): StaffCreationResult {
    if ($visibility === 'internal' && !$this->canReadInternalComment($application)) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated account cannot write an internal note for this application.');
    }
    $this->enforceStaffFlood($request, $application, 'create');
    if (count(array_unique($receipt_ids)) !== count($receipt_ids)) {
      throw $this->invalidReceipt();
    }
    $claims = $this->staffAttachmentReceipts($application, $receipt_ids);
    $locks = $this->acquireCommentAttachmentLocks($claims['attachments']);
    if ($locks === NULL) {
      throw new StaffApiException(409, 'attachment.claim_locked', 'Attachment claim is currently being processed.');
    }
    $quota = NULL;
    try {
      if ($claims['files'] !== []) {
        $claims = $this->revalidateMessageAttachmentReservations($application, $claims['files'], $claims['attachments'], staff_receipt: TRUE);
        if ($claims instanceof JsonResponse) {
          throw $this->invalidReceipt();
        }
        $quota = $this->acquireTenantQuotaLock($application, $claims['attachments']);
        if ($quota === FALSE) {
          throw new StaffApiException(409, 'attachment.tenant_storage_quota_locked', 'Tenant attachment storage quota is currently being checked.');
        }
        // The receipt already accounts for the file in tenant storage.
        if ($this->tenantStorageQuotaResponse($application, 0) !== NULL) {
          throw new StaffApiException(413, 'attachment.tenant_storage_quota_exceeded', 'Tenant attachment storage quota would be exceeded.');
        }
      }
      try {
        $comment = $this->persistMessage($application, $body, $author_role, $visibility, $claims['files'], $claims['attachments'], staff_receipts: TRUE);
      }
      catch (StaffApiException $exception) {
        throw $exception;
      }
      catch (\Throwable $exception) {
        $this->logger->error('Failed to save staff message for case {case} ({type}).', [
          'case' => $application->uuid(),
          'type' => $exception::class,
        ]);
        throw new StaffApiException(500, 'comment.save_failed', 'Failed to save comment.', previous: $exception);
      }
      $status_uuid = NULL;
      if ($author_role === 'staff' && $visibility === 'public' && $this->markApplicationRequestInfo($application)) {
        $status_uuid = $application->get('field_workflow_status')->entity->uuid();
      }
      return new StaffCreationResult($comment->uuid(), statusId: $status_uuid);
    }
    finally {
      $this->releaseMessageLocks($quota, $locks);
    }
  }

  /**
   * Loads staff receipt candidates in request order before claim locking.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The case that owns every receipt.
   * @param list<string> $receipt_ids
   *   The receipt UUIDs.
   *
   * @return array{files: \Drupal\file\FileInterface[], attachments: \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[]}
   *   Candidate files and receipts.
   */
  private function staffAttachmentReceipts(ApplicationInterface $application, array $receipt_ids): array {
    $files = [];
    $attachments = [];
    $storage = $this->manager->getStorage('application_attachment');
    foreach ($receipt_ids as $uuid) {
      $matches = $storage->loadByProperties([
        'uuid' => $uuid,
        'uid' => $this->account->id(),
        'field_application' => $application->id(),
        'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
        'field_upload_status' => 'uploaded',
      ]);
      $receipt = count($matches) === 1 ? reset($matches) : NULL;
      if (!$receipt instanceof ApplicationAttachmentInterface
        || !$this->commentAttachmentMatchesApplication($receipt, $application, self::STAFF_RECEIPT_CONTEXT)
        || (int) $receipt->get('field_claim_expires')->value <= $this->requestTime()) {
        throw $this->invalidReceipt();
      }
      $file = $receipt->get('field_file')->entity;
      if (!$file instanceof FileInterface || isset($files[$file->id()])) {
        throw $this->invalidReceipt();
      }
      $files[$file->id()] = $file;
      $attachments[$receipt->id()] = $receipt;
    }
    return ['files' => $files, 'attachments' => $attachments];
  }

  /**
   * Returns the same refusal for foreign, expired and used receipts.
   */
  private function invalidReceipt(): StaffApiException {
    return new StaffApiException(422, 'attachment.claim_invalid', 'Attachment receipt is invalid.');
  }

  /**
   * Locks and consumes a receipt inside the message save transaction.
   */
  private function consumeStaffReceipt(ApplicationInterface $application, ApplicationAttachmentInterface $receipt): void {
    $database = $this->database ?? throw new \LogicException('Staff receipt claims require a database transaction.');
    // An outer REPEATABLE READ transaction can still see an uploaded entity
    // after a competing claim commits. Read the row's current state.
    $query = $database->select('application_attachment', 'receipt');
    $query->fields('receipt', ['field_claim_expires'])
      ->condition('id', $receipt->id())
      ->condition('uuid', $receipt->uuid())
      ->condition('uid', $this->account->id())
      ->condition('field_application', $application->id())
      ->condition('field_field_id', self::COMMENT_ATTACHMENT_FIELD_ID)
      ->condition('field_file__target_id', $receipt->get('field_file')->target_id)
      ->condition('field_upload_status', 'uploaded')
      ->condition('field_scan_status', AttachmentScanResult::STATUS_CLEAN);
    $query->forUpdate();
    $expires = $query->execute()?->fetchField();
    // Check the clock after any wait for the row lock.
    if ((int) $expires <= ($this->time?->getCurrentTime() ?? time())) {
      throw $this->invalidReceipt();
    }
    // Update only the claim fields. The entity may still be a stale snapshot.
    $database->update('application_attachment')
      ->fields(['field_upload_status' => 'claimed', 'field_claim_expires' => NULL])
      ->condition('id', $receipt->id())
      ->execute();
    $this->resetCommentAttachmentCache([$receipt]);
  }

  /**
   * Shares the legacy per-account flood budget across both staff entrypoints.
   */
  private function enforceStaffFlood(Request $request, ApplicationInterface $application, string $operation): void {
    if ($this->commentFloodResponse($request, $application, $operation, legacy: TRUE) !== NULL) {
      throw new StaffApiException(429, 'rate_limited', 'Too many requests. Please try again later.');
    }
  }

  /**
   * Creates a text comment for an application in the public v1 shape.
   *
   * @param string $application_uuid
   *   The application UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   Public v1 created comment response.
   */
  public function addV1(string $application_uuid, Request $request): JsonResponse {
    $auth_error = $this->authorizeApiV1('create application_comment entities');
    if ($auth_error instanceof JsonResponse) {
      return $auth_error;
    }

    if (!$this->validateCsrfToken($request)) {
      return $this->apiV1Error(
        'csrf.invalid',
        'A valid X-CSRF-Token header is required for comment mutations.',
        Response::HTTP_FORBIDDEN,
      );
    }

    $application = $this->loadScopedApplicationV1($application_uuid, $request);
    if ($application instanceof JsonResponse) {
      return $application;
    }

    if (!$this->canAccessApplicationComments($application)) {
      return $this->applicationNotFoundV1();
    }

    $flood_response = $this->commentFloodResponse($request, $application, 'create');
    if ($flood_response instanceof JsonResponse) {
      return $flood_response;
    }

    $parsed = $this->parseCommentCreateV1($request);
    if ($parsed instanceof JsonResponse) {
      return $parsed;
    }

    $claim_result = $this->validateCommentAttachmentClaims($parsed['attachments'], $application);
    if ($claim_result instanceof JsonResponse) {
      return $claim_result;
    }

    $locks = $this->acquireCommentAttachmentLocks($claim_result['entities']);
    if ($locks === NULL) {
      return $this->apiV1Error(
        'attachment.claim_locked',
        'Attachment claim is currently being processed.',
        Response::HTTP_CONFLICT,
      );
    }
    $tenant_quota_lock_name = $this->acquireTenantQuotaLock($application, $claim_result['entities']);
    if ($tenant_quota_lock_name === FALSE) {
      $this->releaseCommentAttachmentLocks($locks);
      return $this->apiV1Error(
        'attachment.tenant_storage_quota_locked',
        'Tenant attachment storage quota is currently being checked.',
        Response::HTTP_CONFLICT,
      );
    }

    $this->resetCommentAttachmentCache($claim_result['entities']);
    $claim_result = $this->validateCommentAttachmentClaims($parsed['attachments'], $application);
    if ($claim_result instanceof JsonResponse) {
      $this->releaseTenantQuotaLock($tenant_quota_lock_name);
      $this->releaseCommentAttachmentLocks($locks);
      return $claim_result;
    }
    if ($claim_result['entities'] !== []) {
      $tenant_quota_response = $this->tenantStorageQuotaResponse($application, 0);
      if ($tenant_quota_response instanceof JsonResponse) {
        $this->releaseTenantQuotaLock($tenant_quota_lock_name);
        $this->releaseCommentAttachmentLocks($locks);
        return $tenant_quota_response;
      }
    }

    $application_lock_name = $this->acquireApplicationMutationLock($application);
    if ($application_lock_name === FALSE) {
      $this->releaseTenantQuotaLock($tenant_quota_lock_name);
      $this->releaseCommentAttachmentLocks($locks);
      return $this->apiV1Error(
        'comment.application_locked',
        'The application is currently being deleted or delivered.',
        Response::HTTP_CONFLICT,
      );
    }

    $comment_storage = $this->manager->getStorage('application_comment');
    $create_values = [
      'field_application' => (int) $application->id(),
      'field_body' => $parsed['body'],
      'field_author_role' => $this->authorRoleForAccount($this->account),
      'field_visibility' => 'public',
      'uid' => $this->account->id(),
      'status' => 1,
    ];
    if ($claim_result['files'] !== []) {
      $create_values['field_attachments'] = array_values(
        array_map(
          static fn(FileInterface $file): array => ['target_id' => (int) $file->id()],
          $claim_result['files'],
        ),
      );
    }
    $comment = $comment_storage->create($create_values);

    $transaction = $this->database instanceof Connection ? $this->database->startTransaction() : NULL;
    try {
      $comment->save();
      $this->claimCommentAttachments($claim_result['entities'], $application);
      unset($transaction);
    }
    catch (\Exception $e) {
      if ($transaction !== NULL) {
        $transaction->rollBack();
      }
      $this->logger->error('Failed to save public v1 application comment: @message', [
        '@message' => $e->getMessage(),
      ]);
      return $this->apiV1Error(
        'comment.save_failed',
        'Failed to save comment.',
        Response::HTTP_INTERNAL_SERVER_ERROR,
      );
    }
    finally {
      $this->releaseTenantQuotaLock($tenant_quota_lock_name);
      $this->releaseCommentAttachmentLocks($locks);
      $this->releaseApplicationMutationLock($application_lock_name);
    }

    return $this->noStoreResponse(
      [
        'data' => $comment instanceof ApplicationCommentInterface
          ? $this->normalizeCommentV1($comment)
          : [
            'type' => 'application_comment',
            'id' => (string) $comment->uuid(),
            'body' => $parsed['body'],
            'authorRole' => $this->authorRoleForAccount($this->account),
            'visibility' => 'public',
            'createdAt' => '',
            'attachments' => [],
          ],
        'meta' => [
          'apiVersion' => self::API_VERSION,
          'resource' => 'applicationComment',
        ],
      ],
    )->setStatusCode(Response::HTTP_CREATED);
  }

  /**
   * Uploads a comment attachment in the public v1 shape.
   */
  public function uploadV1(string $application_uuid, Request $request): JsonResponse {
    $auth_error = $this->authorizeApiV1('create application_comment entities');
    if ($auth_error instanceof JsonResponse) {
      return $auth_error;
    }

    if (!$this->validateCsrfToken($request)) {
      return $this->apiV1Error(
        'csrf.invalid',
        'A valid X-CSRF-Token header is required for comment attachment uploads.',
        Response::HTTP_FORBIDDEN,
      );
    }

    $application = $this->loadScopedApplicationV1($application_uuid, $request);
    if ($application instanceof JsonResponse) {
      return $application;
    }

    if (!$this->canAccessApplicationComments($application)) {
      return $this->applicationNotFoundV1();
    }

    $flood_response = $this->commentFloodResponse($request, $application, 'attachment_upload');
    if ($flood_response instanceof JsonResponse) {
      return $flood_response;
    }

    $schema_id = $this->applicationSchemaId($application);
    if ($schema_id === NULL) {
      return $this->apiV1Error(
        'attachment.invalid_context',
        'Application attachment context is invalid.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $uploaded_file = $request->files->get('file');
    if (!$uploaded_file instanceof UploadedFile || !$uploaded_file->isValid()) {
      return $this->apiV1Error(
        'attachment.file_missing',
        'No valid file was uploaded.',
        Response::HTTP_BAD_REQUEST,
      );
    }

    $validation_error = $this->validateCommentUploadFile($uploaded_file);
    if ($validation_error instanceof JsonResponse) {
      return $validation_error;
    }
    $application_lock_name = $this->acquireApplicationMutationLock($application);
    if ($application_lock_name === FALSE) {
      return $this->apiV1Error(
        'attachment.application_locked',
        'The application is currently being deleted or delivered.',
        Response::HTTP_CONFLICT,
      );
    }

    $tenant_quota_lock_name = $this->acquireTenantQuotaLockForApplication($application);
    if ($tenant_quota_lock_name === FALSE) {
      $this->releaseApplicationMutationLock($application_lock_name);
      return $this->apiV1Error(
        'attachment.tenant_storage_quota_locked',
        'Tenant attachment storage quota is currently being checked.',
        Response::HTTP_CONFLICT,
      );
    }

    $transaction = NULL;
    $committing = FALSE;
    try {
      $tenant_quota_response = $this->tenantStorageQuotaResponse($application, (int) $uploaded_file->getSize());
      if ($tenant_quota_response instanceof JsonResponse) {
        return $tenant_quota_response;
      }

      $extension = strtolower($uploaded_file->getClientOriginalExtension());
      $actual_mime = $this->detectUploadedMime($uploaded_file) ?: (self::ALLOWED_MIMES[$extension] ?? 'application/octet-stream');
      $safe_name = $this->sanitizeCommentFilename($uploaded_file->getClientOriginalName(), $extension);
      $directory = self::COMMENT_ATTACHMENT_DIRECTORY . (int) $application->id() . '/comment-attachments';
      $file_data = file_get_contents((string) $uploaded_file->getRealPath(), FALSE, NULL, 0, self::MAX_FILE_SIZE + 1);
      if ($file_data === FALSE || strlen($file_data) > self::MAX_FILE_SIZE) {
        throw new \RuntimeException('Could not read uploaded file.');
      }
      $scan_result = $this->scanAttachmentBytes($file_data, $actual_mime, $uploaded_file->getClientOriginalName());
      if ($scan_result->isScannerUnavailable()) {
        $this->logger->warning('Comment attachment scanner unavailable for application @id.', [
          '@id' => $application->id(),
        ]);
        return $this->apiV1Error(
          'attachment.save_failed',
          'Attachment could not be saved.',
          Response::HTTP_INTERNAL_SERVER_ERROR,
        );
      }
      $transaction = $this->database?->startTransaction();
      $file = $this->privateFileStore()->write(
        $file_data,
        $directory . '/' . $safe_name,
        FileExists::Rename,
      );
      $file->setTemporary();
      $file->setOwnerId((int) $this->account->id());
      $file->save();

      if ($scan_result->isQuarantined()) {
        $attachment = $this->manager->getStorage('application_attachment')->create([
          'field_schema' => ['target_id' => $schema_id],
          'field_application' => ['target_id' => (int) $application->id()],
          'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
          'field_file' => ['target_id' => (int) $file->id()],
          'field_claim_token_hash' => NULL,
          'field_claim_expires' => $this->requestTime(),
          'field_upload_status' => 'uploaded',
          'field_scan_status' => AttachmentScanResult::STATUS_QUARANTINED,
          'field_scan_message' => $scan_result->message(),
          'field_analysis_status' => 'not_requested',
          'field_analysis_metadata' => json_encode([
            'context' => 'application_comment',
            'applicationUuid' => (string) $application->uuid(),
          ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
          'field_original_filename' => $file->getFilename(),
          'field_mime_type' => $actual_mime,
          'field_size' => strlen($file_data),
          'uid' => (int) $this->account->id(),
        ]);
        $attachment->save();
        $committing = TRUE;
        $transaction?->commitOrRelease();

        return $this->apiV1Error(
          'attachment.quarantined',
          'Attachment was quarantined by malware scanning.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
          [
            'attachmentId' => (string) $attachment->uuid(),
            'scanStatus' => AttachmentScanResult::STATUS_QUARANTINED,
          ],
        );
      }

      $claim_token = $this->claimToken();
      $expires_at = $this->requestTime() + self::CLAIM_TTL;
      $attachment = $this->manager->getStorage('application_attachment')->create([
        'field_schema' => ['target_id' => $schema_id],
        'field_application' => ['target_id' => (int) $application->id()],
        'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
        'field_file' => ['target_id' => (int) $file->id()],
        'field_claim_token_hash' => hash('sha256', $claim_token),
        'field_claim_expires' => $expires_at,
        'field_upload_status' => 'uploaded',
        'field_scan_status' => AttachmentScanResult::STATUS_CLEAN,
        'field_scan_sha256' => $scan_result->isVerifiedClean() ? hash('sha256', $file_data) : NULL,
        'field_scan_message' => NULL,
        'field_analysis_status' => 'not_requested',
        'field_analysis_metadata' => json_encode([
          'context' => 'application_comment',
          'applicationUuid' => (string) $application->uuid(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'field_original_filename' => $file->getFilename(),
        'field_mime_type' => $actual_mime,
        'field_size' => strlen($file_data),
        'uid' => (int) $this->account->id(),
      ]);
      $attachment->save();
      $committing = TRUE;
      $transaction?->commitOrRelease();
    }
    catch (\Throwable $e) {
      if (!$committing) {
        $transaction?->rollBack();
      }
      $this->logger->error('Comment attachment upload failed ({type}).', ['type' => $e::class]);
      return $this->apiV1Error(
        'attachment.save_failed',
        'Attachment could not be saved.',
        Response::HTTP_INTERNAL_SERVER_ERROR,
      );
    }
    finally {
      $this->releaseTenantQuotaLock($tenant_quota_lock_name);
      $this->releaseApplicationMutationLock($application_lock_name);
    }

    return $this->noStoreResponse([
      'data' => [
        'id' => (string) $attachment->uuid(),
        'type' => 'comment_attachment',
        'applicationId' => (string) $application->uuid(),
        'claimToken' => $claim_token,
        'filename' => $file->getFilename(),
        'mimeType' => $actual_mime,
        'size' => strlen($file_data),
        'scanStatus' => AttachmentScanResult::STATUS_CLEAN,
        'expiresAt' => gmdate('c', $expires_at),
      ],
      'meta' => [
        'apiVersion' => self::API_VERSION,
        'resource' => 'commentAttachment',
      ],
    ])->setStatusCode(Response::HTTP_CREATED);
  }

  /**
   * Uploads a file attachment for a comment.
   *
   * @param string $application_id
   *   The application entity ID or UUID.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming request with multipart file upload.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The created file entity ID or an error response.
   */
  public function upload(string $application_id, Request $request): JsonResponse {
    $application = $this->loadApplication($application_id);
    if (!$application instanceof ApplicationInterface) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    // Use the same response as a missing application to avoid disclosing it.
    if (!$this->canAccessApplicationComments($application)) {
      return new JsonResponse(
        ['error' => 'Application not found.'],
        Response::HTTP_NOT_FOUND,
      );
    }

    $flood_response = $this->commentFloodResponse($request, $application, 'attachment_upload', legacy: TRUE);
    if ($flood_response !== NULL) {
      return $flood_response;
    }

    return $this->storeMessageUpload($application, $request->files->get('file'));
  }

  /**
   * Uploads a staff attachment and issues a case- and account-bound receipt.
   */
  public function uploadStaffAttachment(ApplicationInterface $application, Request $request, UploadedFile $upload): JsonResponse {
    $this->enforceStaffFlood($request, $application, 'attachment_upload');
    return $this->storeMessageUpload($application, $upload, staff_receipt: TRUE);
  }

  /**
   * Validates, scans and stages a private attachment for a message.
   */
  private function storeMessageUpload(ApplicationInterface $application, mixed $uploaded_file, bool $staff_receipt = FALSE): JsonResponse {
    if (!$uploaded_file instanceof UploadedFile || !$uploaded_file->isValid()) {
      return $this->messageUploadError($staff_receipt, 'request.invalid', 'No valid file uploaded.', 400);
    }

    if ($uploaded_file->getSize() > self::MAX_FILE_SIZE) {
      return $this->messageUploadError($staff_receipt, 'attachment.file_too_large', 'File exceeds maximum size of 10 MB.', 422);
    }

    $extension = strtolower($uploaded_file->getClientOriginalExtension());
    if (!in_array($extension, self::ALLOWED_EXTENSIONS, TRUE)) {
      return $this->messageUploadError($staff_receipt, 'attachment.unsupported_file_type', 'Only PDF, JPG, JPEG, and PNG files are allowed.', 422);
    }

    // Validate actual MIME type via magic bytes (prevents extension spoofing).
    $actual_mime = $this->detectUploadedMime($uploaded_file);
    $expected_mime = self::ALLOWED_MIMES[$extension];
    if ($actual_mime !== $expected_mime) {
      return $this->messageUploadError($staff_receipt, 'attachment.mime_mismatch', 'File content does not match extension.', 422);
    }

    $file_data = file_get_contents((string) $uploaded_file->getRealPath(), FALSE, NULL, 0, self::MAX_FILE_SIZE + 1);
    if ($file_data === FALSE || strlen($file_data) > self::MAX_FILE_SIZE) {
      return $this->messageUploadError($staff_receipt, 'attachment.save_failed', 'Failed to read uploaded file.', 500);
    }
    $scan_result = $this->scanAttachmentBytes($file_data, $actual_mime, $uploaded_file->getClientOriginalName());
    if ($scan_result->isQuarantined()) {
      return $this->messageUploadError($staff_receipt, 'attachment.quarantined', 'Attachment was quarantined by malware scanning.', 422);
    }

    $application_lock_name = $this->acquireApplicationMutationLock($application);
    if ($application_lock_name === FALSE) {
      return $this->messageUploadError($staff_receipt, 'application.locked', 'The application is currently being deleted or delivered.', 409);
    }

    $tenant_quota_lock_name = $this->acquireTenantQuotaLockForApplication($application);
    if ($tenant_quota_lock_name === FALSE) {
      $this->releaseApplicationMutationLock($application_lock_name);
      return $this->messageUploadError($staff_receipt, 'attachment.tenant_storage_quota_locked', 'Tenant attachment storage quota is currently being checked.', 409);
    }

    $transaction = NULL;
    $committing = FALSE;
    $receipt = NULL;
    try {
      $tenant_quota_response = $this->tenantStorageQuotaResponse($application, (int) $uploaded_file->getSize());
      if ($tenant_quota_response instanceof JsonResponse) {
        if ($staff_receipt) {
          throw new StaffApiException(413, 'attachment.tenant_storage_quota_exceeded', 'Tenant attachment storage quota would be exceeded.');
        }
        return $tenant_quota_response;
      }

      $original_name = $uploaded_file->getClientOriginalName();
      $sanitized_name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $original_name);
      $sanitized_name = preg_replace('/_+/', '_', $sanitized_name);
      $sanitized_name = trim($sanitized_name, '_.');
      if (empty($sanitized_name) || $sanitized_name === '.' . $extension) {
        $sanitized_name = 'attachment_' . time() . '.' . $extension;
      }

      $application_entity_id = (int) $application->id();
      $directory = ($staff_receipt ? self::STAFF_RECEIPT_DIRECTORY : self::COMMENT_ATTACHMENT_DIRECTORY) . $application_entity_id;
      $transaction = $this->database?->startTransaction();
      $file = $this->privateFileStore()->write(
        $file_data,
        $directory . '/' . $sanitized_name,
        FileExists::Rename,
      );

      // Set file as temporary until linked to a comment.
      $file->setOwnerId((int) $this->account->id());
      if (!$staff_receipt) {
        $file->setTemporary();
        $file->save();
      }
      $receipt = $this->reserveCommentAttachment(
        $application,
        $file,
        $actual_mime,
        $staff_receipt ? self::STAFF_RECEIPT_CONTEXT : 'legacy_application_comment',
        strlen($file_data),
        $scan_result->isVerifiedClean() ? hash('sha256', $file_data) : NULL,
      );
      if ($staff_receipt) {
        if ($receipt === NULL) {
          throw new \RuntimeException('The application has no form for the attachment receipt.');
        }
        // Adding a file usage can make a file permanent. Unclaimed staff
        // files remain temporary until the message transaction claims them.
        $file->setTemporary();
        $file->save();
      }
      $committing = TRUE;
      $transaction?->commitOrRelease();
    }
    catch (\Throwable $e) {
      if (!$committing) {
        $transaction?->rollBack();
      }
      if ($e instanceof StaffApiException) {
        throw $e;
      }
      $this->logger->error('Failed to save uploaded file ({type}).', ['type' => $e::class]);
      return $this->messageUploadError($staff_receipt, 'attachment.save_failed', 'Failed to save file.', 500);
    }
    finally {
      $this->releaseMessageLocks($tenant_quota_lock_name, [], $application_lock_name);
    }

    if ($staff_receipt && $receipt !== NULL) {
      return StaffApiResponse::success([
        'id' => $receipt->uuid(),
        'filename' => $file->getFilename(),
        'expiresAt' => gmdate('c', (int) $receipt->get('field_claim_expires')->value),
      ], ['resource' => 'staffApplicationMessageAttachmentReceipt'])->setStatusCode(201);
    }

    return new JsonResponse(
      [
        'data' => [
          'file_id' => (int) $file->id(),
          'filename' => $file->getFilename(),
        ],
      ],
      Response::HTTP_CREATED,
    );
  }

  /**
   * Adapts shared upload failures to the route's existing response format.
   */
  private function messageUploadError(bool $staff_receipt, string $code, string $message, int $status): JsonResponse {
    if (!$staff_receipt) {
      return new JsonResponse(['error' => $message], $status);
    }
    return StaffApiResponse::error($code, $message, $code === 'application.locked' ? 423 : $status);
  }

  /**
   * Downloads one comment attachment through the application/comment scope.
   */
  public function downloadAttachment(string $application_id, string $file_uuid): Response {
    $application = $this->loadApplication($application_id);
    if (!$application instanceof ApplicationInterface) {
      throw new NotFoundHttpException();
    }
    if (!$this->canAccessApplicationComments($application)) {
      throw new NotFoundHttpException();
    }

    return $this->downloadMessageAttachment($application, $file_uuid);
  }

  /**
   * Serves a visible attachment, optionally bound to a specific message UUID.
   */
  public function downloadMessageAttachment(ApplicationInterface $application, string $file_uuid, ?string $message_uuid = NULL): Response {
    $file = $this->loadFileByUuid($file_uuid);
    if (!$file instanceof FileInterface) {
      throw new NotFoundHttpException();
    }

    $comment = $this->loadCommentForAttachment($application, $file, $message_uuid);
    if (!$comment instanceof ApplicationCommentInterface
      || !$this->commentVisibleToCurrentUser($comment, $this->canReadInternalComment($application))) {
      throw new NotFoundHttpException();
    }
    $records = $this->commentAttachmentRecords($application, $file);
    foreach ($records as $record) {
      if ($this->attachmentScanStatus($record) === AttachmentScanResult::STATUS_QUARANTINED) {
        throw new NotFoundHttpException();
      }
    }

    $contents = $this->readMessageFile($file);
    if ($contents === NULL) {
      throw new NotFoundHttpException();
    }
    foreach ($records as $record) {
      if (!AttachmentFileIntegrity::matchesOriginal($record, $contents)) {
        throw new NotFoundHttpException();
      }
    }
    if ($this->scanAttachmentBytes(
      $contents,
      $file->getMimeType() ?: 'application/octet-stream',
      $file->getFilename() ?: 'attachment',
    )->isQuarantined()) {
      throw new NotFoundHttpException();
    }

    $response = PrivateFileStore::responseBytes($contents, [
      'Content-Type' => $file->getMimeType() ?: 'application/octet-stream',
      'Cache-Control' => 'private, no-store, max-age=0',
      'Pragma' => 'no-cache',
      'X-Content-Type-Options' => 'nosniff',
    ]);
    PrivateFileStore::setDisposition(
      $response,
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $file->getFilename() ?: 'attachment',
    );
    return $response;
  }

  /**
   * Checks whether the current user can access comments for an application.
   *
   * Mailbox proof permits public replies and attachment uploads on confirmed
   * anonymous applications as well as reading public comments. Staff comment
   * visibility and authorship still require staff access to this application.
   */
  public function canAccessApplicationComments(ApplicationInterface $application): bool {
    $account = $this->account;
    if (!$application->isEmailConfirmed()
      && !$account->hasPermission('administer application entities')) {
      return FALSE;
    }

    $account_id = (int) $account->id();
    if ($this->hasStaffCommentAccess($application)
      || ($account_id > 0 && (int) $application->getOwnerId() === $account_id)) {
      return TRUE;
    }
    if ($this->confirmedMailbox?->allowsRead($application, $account) !== TRUE) {
      return FALSE;
    }

    $this->confirmedMailbox->auditRead($application, $account);
    return TRUE;
  }

  /**
   * Checks staff access against the application's workspace scope.
   */
  protected function canStaffAccessApplicationComments(ApplicationInterface $application): bool {
    return (new ApplicationCommentStaffScope($this->manager))
      ->allows($application, $this->account);
  }

  /**
   * Checks the staff profile and application scope together.
   */
  public function hasStaffCommentAccess(ApplicationInterface $application): bool {
    return $this->isStaffAccount($this->account) && $this->canStaffAccessApplicationComments($application);
  }

  /**
   * Authorizes the public v1 comment profile.
   */
  protected function authorizeApiV1(string $permission): ?JsonResponse {
    $account = $this->account;
    if ((int) $account->id() <= 0) {
      return $this->apiV1Error(
        'auth.required',
        'Authentication required.',
        Response::HTTP_UNAUTHORIZED,
      );
    }
    if ($this->isServiceAccount($account)) {
      return $this->apiV1Error(
        'auth.unsupported_profile',
        'Service accounts cannot use citizen comment endpoints.',
        Response::HTTP_FORBIDDEN,
      );
    }
    if ($this->isStaffAccount($account)) {
      return $this->apiV1Error(
        'auth.unsupported_profile',
        'Staff accounts cannot use citizen comment endpoints.',
        Response::HTTP_FORBIDDEN,
      );
    }
    if (!$account->hasPermission($permission)) {
      return $this->apiV1Error(
        'comment.forbidden',
        'The authenticated account is not allowed to use application comments.',
        Response::HTTP_FORBIDDEN,
      );
    }
    return NULL;
  }

  /**
   * Returns TRUE when an account is a backend service account.
   */
  protected function isServiceAccount(AccountInterface $account): bool {
    return BeantragtRoles::isServiceAccount($account);
  }

  /**
   * Returns TRUE when an account is a staff/admin profile.
   */
  protected function isStaffAccount(AccountInterface $account): bool {
    return (int) $account->id() === 1 || BeantragtRoles::isStaffAccount($account);
  }

  /**
   * Validates or derives comment visibility.
   */
  protected function validatedCommentVisibility(mixed $value, string $author_role): string|JsonResponse {
    if ($author_role !== 'staff') {
      return 'public';
    }

    if ($value === NULL || $value === '') {
      return 'public';
    }
    if (!is_string($value) || !in_array($value, ['public', 'internal'], TRUE)) {
      return new JsonResponse(
        ['error' => 'The visibility field must be public or internal.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }
    return $value;
  }

  /**
   * Returns TRUE when the current user can see internal staff notes.
   */
  public function canReadInternalComment(ApplicationInterface $application): bool {
    return (new ApplicationCommentStaffScope($this->manager))
      ->canReadInternalComment($this->account, $application)->isAllowed();
  }

  /**
   * Returns the legacy refusal to write an internal note.
   */
  private function internalCommentForbidden(): JsonResponse {
    return new JsonResponse(
      ['error' => 'The authenticated account cannot write an internal note for this application.'],
      Response::HTTP_FORBIDDEN,
    );
  }

  /**
   * Returns TRUE when a comment should be exposed to the current user.
   */
  protected function commentVisibleToCurrentUser(ApplicationCommentInterface $comment, bool $can_view_internal): bool {
    return !$comment->isInternal() || $can_view_internal;
  }

  /**
   * Moves an application to the semantic request-info status when available.
   *
   * Only a status of the workflow that governs the application qualifies; a
   * form whose workflow has none keeps its status, and the comment mail
   * still goes out. That is a normal outcome, not a warning.
   */
  protected function markApplicationRequestInfo(ApplicationInterface $application): bool {
    $target_status_id = $this->resolveSemanticStatusId($application, 'request_info', [
      'returned',
      'nachforderung_offen',
      'rueckfrage_offen',
    ]);
    if ($target_status_id === NULL) {
      // Silent only when the governing workflow was asked and has no such
      // status; no organisation, no catalogue or no resolver stay a warning.
      if (!$this->requestInfoWorkflowAsked) {
        $this->logger->warning('Application @id: could not resolve a request-info workflow status after staff comment.', [
          '@id' => $application->id(),
        ]);
      }
      return FALSE;
    }

    if ($application->getWorkflowStatusId() === $target_status_id) {
      return FALSE;
    }

    $application->setWorkflowStatusId($target_status_id);
    $application->markSystemStatusChange(SemanticStatusChanger::COMMENT_REQUEST_INFO);
    try {
      $application->save();
      return TRUE;
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to update application status after staff comment: @message', [
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * Resolves a status by semantic flag, with legacy machine-name fallbacks.
   *
   * Both the flag and the legacy names are looked up among the statuses of
   * the governing workflow only (SemanticStatusChanger::governingStatusIds()).
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   Application receiving the status update.
   * @param string $flag
   *   Semantic workflow flag.
   * @param string[] $fallback_machine_names
   *   Legacy machine names to try if no semantic flag is stored yet (the
   *   unflagged "Rückfrage offen" statuses of the local demo seed).
   */
  protected function resolveSemanticStatusId(ApplicationInterface $application, string $flag, array $fallback_machine_names = []): ?int {
    $this->requestInfoWorkflowAsked = FALSE;
    $org_id = $this->applicationOrganisationId($application);
    if ($org_id === NULL || !$this->manager->hasDefinition('workflow_status')) {
      return NULL;
    }

    $storage = $this->manager->getStorage('workflow_status');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_group', $org_id)
      ->sort('field_weight', 'ASC')
      ->execute();
    $governing = $this->semanticStatuses?->governingStatusIds($application, $org_id);
    if ($governing !== NULL) {
      $this->requestInfoWorkflowAsked = TRUE;
      $ids = array_intersect($ids, $governing);
      if ($ids === []) {
        return NULL;
      }
    }

    $fallback_ids = [];
    foreach ($storage->loadMultiple($ids) as $status) {
      if (!$status instanceof WorkflowStatusInterface) {
        continue;
      }
      if ($status->hasSemanticFlag($flag)) {
        return (int) $status->id();
      }
      if (in_array($status->getMachineName(), $fallback_machine_names, TRUE)) {
        $fallback_ids[] = (int) $status->id();
      }
    }

    return $fallback_ids[0] ?? NULL;
  }

  /**
   * Resolves the owning organisation for an application.
   */
  protected function applicationOrganisationId(ApplicationInterface $application): ?int {
    if (function_exists('_beantragt_application_resolve_organisation_id')) {
      return _beantragt_application_resolve_organisation_id($application);
    }
    if ($application->hasField('field_organisation') && !$application->get('field_organisation')->isEmpty()) {
      return (int) $application->get('field_organisation')->target_id;
    }
    return NULL;
  }

  /**
   * Loads a file entity by UUID.
   */
  protected function loadFileByUuid(string $file_uuid): ?FileInterface {
    if ($this->normalizeUuid($file_uuid) === NULL) {
      return NULL;
    }
    $matches = $this->manager->getStorage('file')->loadByProperties(['uuid' => $file_uuid]);
    $file = count($matches) === 1 ? reset($matches) : NULL;
    return $file instanceof FileInterface ? $file : NULL;
  }

  /**
   * Loads the application comment that owns a file attachment.
   */
  protected function loadCommentForAttachment(ApplicationInterface $application, FileInterface $file, ?string $message_uuid = NULL): ?ApplicationCommentInterface {
    $comment_storage = $this->manager->getStorage('application_comment');
    $query = $comment_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_application', (int) $application->id())
      ->condition('status', 1)
      ->sort('created', 'ASC');
    if ($message_uuid !== NULL) {
      $query->condition('uuid', $message_uuid);
    }
    $ids = $query->execute();

    foreach ($comment_storage->loadMultiple($ids) as $comment) {
      if ($comment instanceof ApplicationCommentInterface && $this->commentOwnsFile($comment, $file)) {
        return $comment;
      }
    }
    return NULL;
  }

  /**
   * Returns TRUE when a comment references the given file.
   */
  protected function commentOwnsFile(ApplicationCommentInterface $comment, FileInterface $file): bool {
    if (!$comment->hasField('field_attachments') || $comment->get('field_attachments')->isEmpty()) {
      return FALSE;
    }
    $file_id = (int) $file->id();
    foreach ($comment->get('field_attachments') as $item) {
      if ((int) ($item->target_id ?? 0) === $file_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Verifies that a legacy comment upload belongs to the same application.
   */
  protected function legacyCommentUploadMatchesApplication(FileInterface $file, int $application_id): bool {
    $uri = (string) $file->getFileUri();
    $prefix = self::COMMENT_ATTACHMENT_DIRECTORY . $application_id . '/';
    return str_starts_with($uri, $prefix);
  }

  /**
   * Returns the file store once the module is active.
   */
  private function privateFileStore(): PrivateFileStore {
    return $this->privateFiles ?? throw new PrivateFileException('Private file storage is unavailable.');
  }

  /**
   * Returns plaintext size metadata for a classified message attachment.
   */
  public function messageAttachmentSize(FileInterface $file): ?int {
    if (!Paths::protected((string) $file->getFileUri())) {
      return NULL;
    }
    try {
      return $this->privateFileStore()->plaintextSize($file);
    }
    catch (PrivateFileException) {
      return NULL;
    }
  }

  /**
   * Reads complete authenticated message attachment bytes.
   */
  private function readMessageFile(FileInterface $file): ?string {
    if (!Paths::protected((string) $file->getFileUri())) {
      return NULL;
    }
    try {
      return $this->privateFileStore()->read($file, self::MAX_FILE_SIZE);
    }
    catch (PrivateFileException) {
      return NULL;
    }
  }

  /**
   * Re-scans an upload and retains the verified bytes for claim checks.
   */
  private function readAndScanMessageFile(FileInterface $file): string|JsonResponse {
    $contents = $this->readMessageFile($file);
    if ($contents === NULL) {
      return new JsonResponse(
        ['error' => 'Attachment claim is invalid.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }
    $scan_result = $this->scanAttachmentBytes(
      $contents,
      $file->getMimeType() ?: 'application/octet-stream',
      $file->getFilename() ?: 'attachment',
    );
    if ($scan_result->isQuarantined()) {
      return new JsonResponse(
        ['error' => 'Attachment was quarantined by malware scanning.'],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }
    return $contents;
  }

  /**
   * Creates an unclaimed attachment record for a legacy comment upload.
   */
  protected function reserveCommentAttachment(ApplicationInterface $application, FileInterface $file, string $mime_type, string $context, int $plaintext_size, ?string $sha256): ?ApplicationAttachmentInterface {
    $schema_id = $this->applicationSchemaId($application);
    if ($schema_id === NULL) {
      return NULL;
    }

    $attachment = $this->manager->getStorage('application_attachment')->create([
      'field_schema' => ['target_id' => $schema_id],
      'field_application' => ['target_id' => (int) $application->id()],
      'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
      'field_file' => ['target_id' => (int) $file->id()],
      'field_claim_token_hash' => NULL,
      'field_claim_expires' => $this->requestTime() + self::CLAIM_TTL,
      'field_upload_status' => 'uploaded',
      'field_scan_status' => AttachmentScanResult::STATUS_CLEAN,
      'field_scan_sha256' => $sha256,
      'field_scan_message' => NULL,
      'field_analysis_status' => 'not_requested',
      'field_analysis_metadata' => json_encode([
        'context' => $context,
        'applicationUuid' => (string) $application->uuid(),
      ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'field_original_filename' => $file->getFilename(),
      'field_mime_type' => $mime_type,
      'field_size' => $plaintext_size,
      'uid' => (int) $this->account->id(),
    ]);
    assert($attachment instanceof ApplicationAttachmentInterface);
    $attachment->save();
    return $attachment;
  }

  /**
   * Claims a locked comment upload reservation when the file is bound.
   */
  protected function claimMessageAttachmentReservation(ApplicationInterface $application, FileInterface $file, array $locked_reservations): void {
    foreach ($locked_reservations as $attachment) {
      if ((int) $attachment->get('field_file')->target_id !== (int) $file->id()) {
        continue;
      }
      $attachment->set('field_application', ['target_id' => (int) $application->id()]);
      $attachment->set('field_upload_status', 'claimed');
      $attachment->set('field_claim_expires', NULL);
      $attachment->save();
      return;
    }
  }

  /**
   * Loads legacy upload reservations that require a claim lock.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application receiving the comment.
   * @param \Drupal\file\FileInterface[] $files
   *   Validated legacy upload files.
   *
   * @return \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[]
   *   Matching reservation entities keyed by entity ID.
   */
  protected function legacyCommentAttachmentReservations(ApplicationInterface $application, array $files): array {
    $storage = $this->manager->getStorage('application_attachment');
    $reservations = [];
    foreach ($files as $file) {
      $matches = $storage->loadByProperties([
        'field_file' => (int) $file->id(),
        'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
        'field_upload_status' => 'uploaded',
      ]);
      foreach ($matches as $attachment) {
        if ($attachment instanceof ApplicationAttachmentInterface
          && $this->commentAttachmentMatchesApplication($attachment, $application)) {
          $reservations[(int) $attachment->id()] = $attachment;
        }
      }
    }
    return $reservations;
  }

  /**
   * Reloads uploaded files and reservations under their claim locks.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The application receiving the comment.
   * @param \Drupal\file\FileInterface[] $files
   *   Files validated before lock acquisition.
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $reservations
   *   Reservations whose claim locks are held.
   * @param bool $staff_receipt
   *   Whether to require the staff receipt context and file directory.
   *
   * @return array{files: \Drupal\file\FileInterface[], attachments: \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[], plaintextBytes: int}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Fresh locked claims or a validation error.
   */
  protected function revalidateMessageAttachmentReservations(ApplicationInterface $application, array $files, array $reservations, bool $staff_receipt = FALSE): array|JsonResponse {
    if ($reservations === [] || count($reservations) !== count($files)) {
      return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    $attachment_storage = $this->manager->getStorage('application_attachment');
    $file_storage = $this->manager->getStorage('file');
    $reservation_ids = array_map('intval', array_keys($reservations));
    $file_ids = array_values(array_map(
      static fn(FileInterface $file): int => (int) $file->id(),
      $files,
    ));
    $attachment_storage->resetCache($reservation_ids);
    $file_storage->resetCache($file_ids);

    $fresh_files = [];
    $fresh_reservations = [];
    $plaintext_bytes = 0;
    $account_id = (int) $this->account->id();
    foreach ($file_ids as $file_id) {
      $file = $file_storage->load($file_id);
      if (!$file instanceof FileInterface
        || $account_id <= 0
        || (int) $file->getOwnerId() !== $account_id
        || ($staff_receipt
          ? !str_starts_with((string) $file->getFileUri(), self::STAFF_RECEIPT_DIRECTORY . $application->id() . '/')
          : !$this->legacyCommentUploadMatchesApplication($file, (int) $application->id()))) {
        return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
      }
      $scanned = $this->readAndScanMessageFile($file);
      if ($scanned instanceof JsonResponse) {
        return $scanned;
      }

      $matches = $attachment_storage->loadByProperties([
        'field_file' => $file_id,
        'field_field_id' => self::COMMENT_ATTACHMENT_FIELD_ID,
        'field_upload_status' => 'uploaded',
      ]);
      $matched = NULL;
      foreach ($matches as $attachment) {
        $attachment_id = $attachment instanceof ApplicationAttachmentInterface ? (int) $attachment->id() : 0;
        if ($attachment instanceof ApplicationAttachmentInterface
          && isset($reservations[$attachment_id])
          && (int) $attachment->getOwnerId() === $account_id
          && (int) ($attachment->get('field_file')->target_id ?? 0) === $file_id
          && (int) ($attachment->get('field_claim_expires')->value ?? 0) > $this->requestTime()
          && $this->attachmentScanStatus($attachment) === AttachmentScanResult::STATUS_CLEAN
          && ($staff_receipt
            ? (int) $attachment->get('field_application')->target_id === (int) $application->id()
              && $this->commentAttachmentMatchesApplication($attachment, $application, self::STAFF_RECEIPT_CONTEXT)
            : $this->commentAttachmentMatchesApplication($attachment, $application))) {
          $matched = $attachment;
          break;
        }
      }
      if (!$matched instanceof ApplicationAttachmentInterface || !AttachmentFileIntegrity::matchesOriginal($matched, $scanned)) {
        return new JsonResponse(['error' => 'Attachment claim is invalid.'], Response::HTTP_UNPROCESSABLE_ENTITY);
      }
      $plaintext_bytes += strlen($scanned);
      unset($scanned);
      $fresh_files[] = $file;
      $fresh_reservations[(int) $matched->id()] = $matched;
    }

    return [
      'files' => $fresh_files,
      'attachments' => $fresh_reservations,
      'plaintextBytes' => $plaintext_bytes,
    ];
  }

  /**
   * Validates the CSRF header for public v1 comment mutations.
   */
  protected function validateCsrfToken(Request $request): bool {
    $token = $request->headers->get('X-CSRF-Token');
    if ($token === NULL || trim($token) === '' || !$this->csrfToken instanceof CsrfTokenGenerator) {
      return FALSE;
    }
    return $this->csrfToken->validate($token, CsrfRequestHeaderAccessCheck::TOKEN_KEY)
      || $this->csrfToken->validate($token, 'rest');
  }

  /**
   * Loads a v1 application by UUID and required workspace scope.
   */
  protected function loadScopedApplicationV1(string $application_uuid, Request $request): ApplicationInterface|JsonResponse {
    $scope = $this->resolveRequiredWorkspaceScopeV1($request);
    if ($scope instanceof JsonResponse) {
      return $scope;
    }

    $storage = $this->manager->getStorage('application');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uuid', $application_uuid)
      ->range(0, 1);
    $this->tenantScopedEntityQuery->applyWorkspaceScope(
      $query,
      'application',
      $scope['jurisdiction'],
      $scope['organisation'] ?? NULL,
    );
    $ids = $query->execute();
    if (!$ids) {
      return $this->applicationNotFoundV1();
    }

    $application = $storage->load(reset($ids));
    return $application instanceof ApplicationInterface ? $application : $this->applicationNotFoundV1();
  }

  /**
   * Resolves the required public v1 workspace scope.
   *
   * @return array{jurisdiction: \Drupal\group\Entity\GroupInterface, organisation?: \Drupal\group\Entity\GroupInterface}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Resolved workspace scope, or an error response.
   */
  protected function resolveRequiredWorkspaceScopeV1(Request $request): array|JsonResponse {
    if (!$request->query->has('jurisdiction')) {
      return $this->apiV1Error(
        'workspace.required',
        'Query parameter jurisdiction is required.',
        Response::HTTP_BAD_REQUEST,
      );
    }

    $jurisdiction_slug = $this->normalizePublicSlug($request->query->get('jurisdiction'));
    $organisation_slug = $this->normalizePublicSlug(
      $request->query->get('organisation')
      ?? $request->query->get('organization')
      ?? $request->query->get('org')
    );

    if ($jurisdiction_slug === NULL
      || (($request->query->has('organisation') || $request->query->has('organization') || $request->query->has('org')) && $organisation_slug === NULL)) {
      return $this->apiV1Error(
        'workspace.not_found',
        'Workspace scope not found.',
        Response::HTTP_NOT_FOUND,
      );
    }

    $jurisdiction = $this->loadGroupBySlug('jur', $jurisdiction_slug);
    if (!$jurisdiction instanceof GroupInterface) {
      return $this->apiV1Error(
        'workspace.not_found',
        'Workspace scope not found.',
        Response::HTTP_NOT_FOUND,
      );
    }

    $scope = ['jurisdiction' => $jurisdiction];
    if ($organisation_slug !== NULL) {
      $organisation = $this->loadOrganisationBySlug($organisation_slug, (int) $jurisdiction->id());
      if (!$organisation instanceof GroupInterface) {
        return $this->apiV1Error(
          'workspace.not_found',
          'Workspace scope not found.',
          Response::HTTP_NOT_FOUND,
        );
      }
      $scope['organisation'] = $organisation;
    }

    return $scope;
  }

  /**
   * Normalizes a public workspace slug.
   */
  protected function normalizePublicSlug(mixed $value): ?string {
    if (is_array($value)) {
      $value = reset($value);
    }
    if (!is_string($value)) {
      return NULL;
    }
    $slug = strtolower(trim($value));
    return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,126}[a-z0-9])?$/', $slug) === 1 ? $slug : NULL;
  }

  /**
   * Loads a jurisdiction or organisation group by public slug.
   */
  protected function loadGroupBySlug(string $bundle, string $slug): ?GroupInterface {
    $storage = $this->manager->getStorage('group');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->condition('field_slug', $slug)
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $group = $storage->load(reset($ids));
    return $group instanceof GroupInterface ? $group : NULL;
  }

  /**
   * Loads an organisation group by public slug and jurisdiction.
   */
  protected function loadOrganisationBySlug(string $slug, int $jurisdiction_id): ?GroupInterface {
    $storage = $this->manager->getStorage('group');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'org')
      ->condition('field_slug', $slug)
      ->condition('field_jurisdiction', $jurisdiction_id)
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $group = $storage->load(reset($ids));
    return $group instanceof GroupInterface ? $group : NULL;
  }

  /**
   * Parses the v1 list pagination query.
   *
   * @return array{limit: int, offset: int}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Parsed pagination values, or an error response.
   */
  protected function parsePagination(Request $request): array|JsonResponse {
    $limit = $this->parseIntegerQuery($request, 'limit', self::DEFAULT_LIMIT);
    $offset = $this->parseIntegerQuery($request, 'offset', 0);
    if ($limit === NULL || $limit < 1 || $limit > self::MAX_LIMIT) {
      return $this->apiV1Error(
        'pagination.invalid',
        'Query parameter limit must be an integer between 1 and 100.',
        Response::HTTP_BAD_REQUEST,
      );
    }
    if ($offset === NULL || $offset < 0 || $offset > self::MAX_OFFSET) {
      return $this->apiV1Error(
        'pagination.invalid',
        'Query parameter offset must be an integer between 0 and 10000.',
        Response::HTTP_BAD_REQUEST,
      );
    }
    return [
      'limit' => $limit,
      'offset' => $offset,
    ];
  }

  /**
   * Parses an integer query parameter.
   */
  protected function parseIntegerQuery(Request $request, string $name, int $default): ?int {
    $raw = $request->query->get($name);
    if ($raw === NULL || $raw === '') {
      return $default;
    }
    $value = filter_var((string) $raw, FILTER_VALIDATE_INT);
    return $value === FALSE ? NULL : (int) $value;
  }

  /**
   * Builds the v1 pagination metadata.
   *
   * @return array{limit: int, offset: int, hasMore: bool, nextOffset?: int}
   *   Pagination metadata.
   */
  protected function paginationMeta(int $limit, int $offset, bool $has_more): array {
    $page = [
      'limit' => $limit,
      'offset' => $offset,
      'hasMore' => $has_more,
    ];
    if ($has_more) {
      $page['nextOffset'] = $offset + $limit;
    }
    return $page;
  }

  /**
   * Parses and validates a public v1 comment create request body.
   *
   * @return array{body: string, attachments: array<int, array<string, mixed>>}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Parsed create payload, or an error response.
   */
  protected function parseCommentCreateV1(Request $request): array|JsonResponse {
    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      return $this->apiV1Error(
        'comment.invalid_request',
        'Request body must be a JSON object.',
        Response::HTTP_BAD_REQUEST,
      );
    }

    $resource = $data['data'] ?? NULL;
    if (!is_array($resource) || ($resource['type'] ?? NULL) !== 'application_comment') {
      return $this->apiV1Error(
        'comment.invalid_request',
        'Request body must contain data.type application_comment.',
        Response::HTTP_BAD_REQUEST,
      );
    }

    $attributes = $resource['attributes'] ?? NULL;
    $body = is_array($attributes) ? ($attributes['body'] ?? NULL) : NULL;
    if (!is_string($body) || trim($body) === '') {
      return $this->apiV1Error(
        'comment.body_required',
        'The comment body is required.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $body = strip_tags(trim($body));
    if ($body === '') {
      return $this->apiV1Error(
        'comment.body_required',
        'The comment body is required.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }
    if (mb_strlen($body) > self::MAX_BODY_LENGTH) {
      return $this->apiV1Error(
        'comment.body_too_long',
        'The comment body must not exceed ' . self::MAX_BODY_LENGTH . ' characters.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $attachments = $attributes['attachments'] ?? [];
    if (!is_array($attachments) || !array_is_list($attachments)) {
      return $this->apiV1Error(
        'attachment.invalid_claims',
        'Attachment claims must be an array.',
        Response::HTTP_BAD_REQUEST,
      );
    }

    return [
      'body' => $body,
      'attachments' => $attachments,
    ];
  }

  /**
   * Normalizes a comment into the external public v1 shape.
   */
  protected function normalizeCommentV1(ApplicationCommentInterface $comment): array {
    return [
      'type' => 'application_comment',
      'id' => (string) $comment->uuid(),
      'body' => $comment->getBody() ?? '',
      'authorRole' => $comment->getAuthorRole(),
      'visibility' => $comment->getVisibility(),
      'createdAt' => $this->formatTimestamp($comment->getCreatedTime()),
      'attachments' => $this->normalizeCommentAttachmentsV1($comment),
    ];
  }

  /**
   * Normalizes comment attachments without exposing file entity IDs.
   *
   * @return array<int, array{filename: string, size: int}>
   *   Safe attachment metadata.
   */
  protected function normalizeCommentAttachmentsV1(ApplicationCommentInterface $comment): array {
    if (!$comment->hasField('field_attachments') || $comment->get('field_attachments')->isEmpty()) {
      return [];
    }

    $attachments = [];
    $file_storage = $this->manager->getStorage('file');
    foreach ($comment->get('field_attachments') as $item) {
      $file = NULL;
      if (isset($item->entity) && $item->entity instanceof FileInterface) {
        $file = $item->entity;
      }
      elseif (isset($item->target_id)) {
        $file = $file_storage->load((int) $item->target_id);
      }
      if (!$file instanceof FileInterface) {
        continue;
      }
      $size = $this->messageAttachmentSize($file);
      if ($size === NULL) {
        continue;
      }
      $attachments[] = [
        'filename' => (string) $file->getFilename(),
        'size' => $size,
      ];
    }
    return $attachments;
  }

  /**
   * Applies account flood protection and the citizen v1 target limit.
   */
  protected function commentFloodResponse(Request $request, ApplicationInterface $application, string $operation, bool $legacy = FALSE): ?JsonResponse {
    if (!$this->flood instanceof FloodInterface) {
      return NULL;
    }

    $limits = match ($operation) {
      'attachment_upload' => [
        'event' => 'beantragt_comment.v1_attachment_upload',
        'target_event' => 'beantragt_comment.v1_attachment_upload_target',
        'limit' => self::COMMENT_ATTACHMENT_UPLOAD_FLOOD_LIMIT,
        'target_limit' => self::COMMENT_ATTACHMENT_UPLOAD_TARGET_FLOOD_LIMIT,
      ],
      default => [
        'event' => 'beantragt_comment.v1_create',
        'target_event' => 'beantragt_comment.v1_create_target',
        'limit' => self::COMMENT_CREATE_FLOOD_LIMIT,
        'target_limit' => self::COMMENT_CREATE_TARGET_FLOOD_LIMIT,
      ],
    };

    $event = $legacy ? 'beantragt_comment.legacy_' . $operation : $limits['event'];
    $identifier = $legacy ? 'uid:' . $this->account->id() : $this->commentFloodIdentifier($request);
    if (!$this->flood->isAllowed($event, $limits['limit'], self::FLOOD_WINDOW, $identifier)) {
      if ($legacy) {
        return new JsonResponse(['error' => 'Too many requests. Please try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
      }
      return $this->apiV1Error('rate_limit.exceeded', 'Too many requests. Please try again later.', Response::HTTP_TOO_MANY_REQUESTS);
    }
    $this->flood->register($event, self::FLOOD_WINDOW, $identifier);
    if ($legacy) {
      return NULL;
    }

    $target_identifier = hash('sha256', (string) $application->uuid() . ':' . $identifier);
    if (!$this->flood->isAllowed($limits['target_event'], $limits['target_limit'], self::FLOOD_WINDOW, $target_identifier)) {
      return $this->apiV1Error('rate_limit.exceeded', 'Too many requests. Please try again later.', Response::HTTP_TOO_MANY_REQUESTS);
    }
    $this->flood->register($limits['target_event'], self::FLOOD_WINDOW, $target_identifier);

    return NULL;
  }

  /**
   * Builds a flood identifier for authenticated citizen comment mutations.
   */
  protected function commentFloodIdentifier(Request $request): string {
    return hash('sha256', implode(':', [
      (string) $this->account->id(),
      (string) ($request->getClientIp() ?? 'unknown'),
    ]));
  }

  /**
   * Validates comment attachment claims for a comment create request.
   *
   * @return array{entities: array<int, \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface>, files: array<int, \Drupal\file\FileInterface>}|\Symfony\Component\HttpFoundation\JsonResponse
   *   Valid claim entities and files, or an error response.
   */
  protected function validateCommentAttachmentClaims(array $claims, ApplicationInterface $application): array|JsonResponse {
    if ($claims === []) {
      return [
        'entities' => [],
        'files' => [],
      ];
    }
    if (count($claims) > self::MAX_ATTACHMENTS) {
      return $this->apiV1Error(
        'attachment.too_many',
        'Maximum ' . self::MAX_ATTACHMENTS . ' attachments allowed.',
        Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
      );
    }

    $seen = [];
    $entities = [];
    $files = [];
    $attachment_storage = $this->manager->getStorage('application_attachment');
    $file_storage = $this->manager->getStorage('file');
    foreach ($claims as $claim) {
      if (!is_array($claim) || array_is_list($claim)) {
        return $this->apiV1Error(
          'attachment.invalid_claim',
          'Attachment claim is invalid.',
          Response::HTTP_BAD_REQUEST,
        );
      }
      $attachment_uuid = $this->normalizeUuid($claim['attachmentId'] ?? NULL);
      $claim_token = is_string($claim['claimToken'] ?? NULL) ? trim($claim['claimToken']) : '';
      if ($attachment_uuid === NULL || preg_match(self::CLAIM_TOKEN_PATTERN, $claim_token) !== 1) {
        return $this->apiV1Error(
          'attachment.invalid_claim',
          'Attachment claim is invalid.',
          Response::HTTP_BAD_REQUEST,
        );
      }
      if (isset($seen[$attachment_uuid])) {
        return $this->apiV1Error(
          'attachment.duplicate',
          'Attachment claim is duplicated.',
          Response::HTTP_BAD_REQUEST,
        );
      }
      $seen[$attachment_uuid] = TRUE;

      $matches = $attachment_storage->loadByProperties(['uuid' => $attachment_uuid]);
      $attachment = count($matches) === 1 ? reset($matches) : NULL;
      if (!$attachment instanceof ApplicationAttachmentInterface
        || $attachment->get('field_application')->isEmpty()
        || (int) $attachment->get('field_application')->target_id !== (int) $application->id()
        || !$this->commentAttachmentMatchesApplication($attachment, $application)
        || (string) $attachment->get('field_field_id')->value !== self::COMMENT_ATTACHMENT_FIELD_ID
        || (string) $attachment->get('field_upload_status')->value !== 'uploaded'
        || (int) $this->account->id() <= 0
        || (int) $attachment->getOwnerId() !== (int) $this->account->id()) {
        return $this->apiV1Error(
          'attachment.claim_invalid',
          'Attachment claim is invalid.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
        );
      }
      if ($this->attachmentScanStatus($attachment) === AttachmentScanResult::STATUS_QUARANTINED) {
        return $this->apiV1Error(
          'attachment.quarantined',
          'Attachment was quarantined by malware scanning.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
          ['attachmentId' => $attachment_uuid],
        );
      }

      $expires = (int) $attachment->get('field_claim_expires')->value;
      if ($expires <= $this->requestTime()) {
        return $this->apiV1Error(
          'attachment.claim_expired',
          'Attachment claim has expired.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
        );
      }
      $hash = (string) $attachment->get('field_claim_token_hash')->value;
      if ($hash === '' || !hash_equals($hash, hash('sha256', $claim_token))) {
        return $this->apiV1Error(
          'attachment.claim_invalid',
          'Attachment claim is invalid.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
        );
      }

      $file = NULL;
      if (!$attachment->get('field_file')->isEmpty()) {
        $file = $file_storage->load($attachment->get('field_file')->target_id);
      }
      if (!$file instanceof FileInterface) {
        return $this->apiV1Error(
          'attachment.claim_invalid',
          'Attachment claim is invalid.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
        );
      }
      $bytes = $this->readMessageFile($file);
      if ($bytes === NULL || !AttachmentFileIntegrity::matchesOriginal($attachment, $bytes)) {
        return $this->apiV1Error(
          'attachment.claim_invalid',
          'Attachment claim is invalid.',
          Response::HTTP_UNPROCESSABLE_ENTITY,
        );
      }

      $entities[(int) $attachment->id()] = $attachment;
      $files[(int) $file->id()] = $file;
    }

    return [
      'entities' => $entities,
      'files' => $files,
    ];
  }

  /**
   * Verifies that an uploaded comment attachment belongs to the application.
   */
  protected function commentAttachmentMatchesApplication(ApplicationAttachmentInterface $attachment, ApplicationInterface $application, ?string $context = NULL): bool {
    if (!$attachment->hasField('field_analysis_metadata') || $attachment->get('field_analysis_metadata')->isEmpty()) {
      return FALSE;
    }

    try {
      $metadata = json_decode((string) $attachment->get('field_analysis_metadata')->value, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return FALSE;
    }

    $allowed_contexts = $context === NULL ? ['application_comment', 'legacy_application_comment'] : [$context];
    return is_array($metadata)
      && in_array($metadata['context'] ?? NULL, $allowed_contexts, TRUE)
      && is_string($metadata['applicationUuid'] ?? NULL)
      && strtolower($metadata['applicationUuid']) === strtolower((string) $application->uuid());
  }

  /**
   * Claims uploaded comment attachments after comment creation.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $attachments
   *   Validated claim entities.
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   Application owning the created comment.
   */
  protected function claimCommentAttachments(array $attachments, ApplicationInterface $application): void {
    if ($attachments === []) {
      return;
    }

    $file_storage = $this->manager->getStorage('file');
    foreach ($attachments as $attachment) {
      if (!$attachment->get('field_file')->isEmpty()) {
        $file = $file_storage->load($attachment->get('field_file')->target_id);
        if ($file instanceof FileInterface) {
          $file->setPermanent();
          $file->setOwnerId((int) $this->account->id());
          $file->save();
        }
      }
      $attachment->set('field_application', ['target_id' => (int) $application->id()]);
      $attachment->set('field_upload_status', 'claimed');
      $attachment->set('field_claim_token_hash', NULL);
      $attachment->set('field_claim_expires', NULL);
      $attachment->setOwnerId((int) $this->account->id());
      $attachment->save();
    }
  }

  /**
   * Returns an error when the tenant storage quota would be exceeded.
   */
  protected function tenantStorageQuotaResponse(ApplicationInterface $application, int $next_size): ?JsonResponse {
    if (!$this->attachmentStorageQuota instanceof AttachmentStorageQuota) {
      return NULL;
    }
    $jurisdiction = $this->jurisdictionForApplication($application);
    if (!$jurisdiction instanceof GroupInterface) {
      return NULL;
    }
    $violation = $this->attachmentStorageQuota->violationForJurisdiction($jurisdiction, $next_size);
    if ($violation === NULL) {
      return NULL;
    }

    return $this->apiV1Error(
      'attachment.tenant_storage_quota_exceeded',
      'Tenant attachment storage quota would be exceeded.',
      Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
      $violation,
    );
  }

  /**
   * Resolves the jurisdiction group for an application.
   */
  protected function jurisdictionForApplication(ApplicationInterface $application): ?GroupInterface {
    if (!$application->hasField('field_jurisdiction') || $application->get('field_jurisdiction')->isEmpty()) {
      return NULL;
    }
    $field = $application->get('field_jurisdiction');
    $group = $field->entity ?? NULL;
    if ($group instanceof GroupInterface) {
      return $group;
    }
    $target_id = (int) ($field->target_id ?? 0);
    if ($target_id <= 0) {
      return NULL;
    }
    $loaded = $this->manager->getStorage('group')->load($target_id);
    return $loaded instanceof GroupInterface ? $loaded : NULL;
  }

  /**
   * Scans raw attachment bytes with the configured scanner.
   */
  protected function scanAttachmentBytes(string $bytes, string $mime_type, string $filename): AttachmentScanResult {
    $scanner = $this->attachmentScanner ?? new AttachmentScanService();
    return $scanner->scan($bytes, $filename, $mime_type);
  }

  /**
   * Returns the persisted scan status for an attachment entity.
   */
  protected function attachmentScanStatus(ApplicationAttachmentInterface $attachment): string {
    if (!$attachment->hasField('field_scan_status') || $attachment->get('field_scan_status')->isEmpty()) {
      return AttachmentScanResult::STATUS_CLEAN;
    }
    $status = (string) $attachment->get('field_scan_status')->value;
    return in_array($status, [AttachmentScanResult::STATUS_CLEAN, AttachmentScanResult::STATUS_QUARANTINED], TRUE)
      ? $status
      : AttachmentScanResult::STATUS_QUARANTINED;
  }

  /**
   * Loads the integrity and quarantine records for a message file.
   *
   * @return array<\Drupal\beantragt_application\Entity\ApplicationAttachmentInterface>
   *   Attachments for this application and file.
   */
  private function commentAttachmentRecords(ApplicationInterface $application, FileInterface $file): array {
    return array_filter($this->manager->getStorage('application_attachment')->loadByProperties([
      'field_application' => (int) $application->id(),
      'field_file' => (int) $file->id(),
    ]), static fn(mixed $attachment): bool => $attachment instanceof ApplicationAttachmentInterface);
  }

  /**
   * Acquires short-lived locks for comment attachment claims.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $attachments
   *   Validated claim entities.
   *
   * @return string[]|null
   *   Lock names, or NULL when acquisition failed.
   */
  protected function acquireCommentAttachmentLocks(array $attachments): ?array {
    if ($attachments === [] || !$this->lock instanceof LockBackendInterface) {
      return [];
    }

    $locks = [];
    foreach ($attachments as $attachment) {
      $lock_name = 'beantragt_comment.attachment_claim.' . (int) $attachment->id();
      if (!$this->lock->acquire($lock_name, 30.0)) {
        $this->releaseCommentAttachmentLocks($locks);
        return NULL;
      }
      $locks[] = $lock_name;
    }
    return $locks;
  }

  /**
   * Acquires the jurisdiction quota lock while comment claims are bound.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationInterface $application
   *   The comment target application.
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $attachments
   *   Validated claim entities.
   *
   * @return string|false|null
   *   Lock name, NULL when no lock is needed, or FALSE when acquisition failed.
   */
  protected function acquireTenantQuotaLock(ApplicationInterface $application, array $attachments): string|false|null {
    if ($attachments === []) {
      return NULL;
    }
    return $this->acquireTenantQuotaLockForApplication($application);
  }

  /**
   * Acquires the jurisdiction quota lock for one application.
   */
  protected function acquireTenantQuotaLockForApplication(ApplicationInterface $application): string|false|null {
    if (!$this->lock instanceof LockBackendInterface || !$this->attachmentStorageQuota instanceof AttachmentStorageQuota) {
      return NULL;
    }
    $jurisdiction = $this->jurisdictionForApplication($application);
    if (!$jurisdiction instanceof GroupInterface) {
      return NULL;
    }
    $lock_name = 'beantragt_application.attachment_storage_quota.' . (int) $jurisdiction->id();
    return $this->lock->acquire($lock_name, 30.0) ? $lock_name : FALSE;
  }

  /**
   * Releases a tenant quota lock.
   */
  protected function releaseTenantQuotaLock(string|false|null $lock_name): void {
    if (is_string($lock_name) && $this->lock instanceof LockBackendInterface) {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Acquires the application deletion barrier and reloads the target from DB.
   */
  protected function acquireApplicationMutationLock(ApplicationInterface $application): string|false|null {
    if ($this->applicationMutationLock instanceof ApplicationDependentMutationLock) {
      if (!$this->applicationMutationLock->acquireApplication($application)) {
        return FALSE;
      }
      $this->applicationMutationLockOwner = $application;
      return Application::deletionLockName((int) $application->id());
    }

    if (!$this->lock instanceof LockBackendInterface) {
      return NULL;
    }

    $application_id = (int) $application->id();
    if ($application_id <= 0) {
      return FALSE;
    }
    $lock_name = Application::deletionLockName($application_id);
    if (!$this->lock->acquire($lock_name, 300.0)) {
      return FALSE;
    }

    try {
      $storage = $this->manager->getStorage('application');
      $storage->resetCache([$application_id]);
      $current = $storage->load($application_id);
    }
    catch (\Throwable $exception) {
      $this->lock->release($lock_name);
      throw $exception;
    }
    if (!$current instanceof ApplicationInterface
      || $current->uuid() !== $application->uuid()) {
      $this->lock->release($lock_name);
      return FALSE;
    }

    return $lock_name;
  }

  /**
   * Releases an application mutation lock.
   */
  protected function releaseApplicationMutationLock(string|false|null $lock_name): void {
    if ($this->applicationMutationLock instanceof ApplicationDependentMutationLock
      && $this->applicationMutationLockOwner instanceof ApplicationInterface) {
      $this->applicationMutationLock->release($this->applicationMutationLockOwner);
      $this->applicationMutationLockOwner = NULL;
      return;
    }

    if (is_string($lock_name) && $this->lock instanceof LockBackendInterface) {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Releases comment attachment claim locks.
   *
   * @param string[] $locks
   *   Lock names.
   */
  protected function releaseCommentAttachmentLocks(array $locks): void {
    if (!$this->lock instanceof LockBackendInterface) {
      return;
    }
    foreach ($locks as $lock_name) {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Clears attachment storage cache before revalidating locked claim state.
   *
   * @param \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface[] $attachments
   *   Validated claim entities.
   */
  protected function resetCommentAttachmentCache(array $attachments): void {
    if ($attachments === []) {
      return;
    }

    $ids = array_values(array_map(
      static fn(ApplicationAttachmentInterface $attachment): int => (int) $attachment->id(),
      $attachments,
    ));
    $this->manager->getStorage('application_attachment')->resetCache($ids);
  }

  /**
   * Validates one uploaded comment attachment file.
   */
  protected function validateCommentUploadFile(UploadedFile $uploaded_file): ?JsonResponse {
    if ((int) $uploaded_file->getSize() > self::MAX_FILE_SIZE) {
      return $this->apiV1Error(
        'attachment.file_too_large',
        'File exceeds maximum size of 10 MB.',
        Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
      );
    }

    $extension = strtolower($uploaded_file->getClientOriginalExtension());
    if (!in_array($extension, self::ALLOWED_EXTENSIONS, TRUE)) {
      return $this->apiV1Error(
        'attachment.unsupported_file_type',
        'Only PDF, JPG, JPEG and PNG files are allowed.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    $actual_mime = $this->detectUploadedMime($uploaded_file);
    $expected_mime = self::ALLOWED_MIMES[$extension];
    if ($actual_mime !== $expected_mime) {
      return $this->apiV1Error(
        'attachment.mime_mismatch',
        'File content does not match extension.',
        Response::HTTP_UNPROCESSABLE_ENTITY,
      );
    }

    return NULL;
  }

  /**
   * Detects supported MIME types using magic bytes.
   */
  protected function detectUploadedMime(UploadedFile $uploaded_file): ?string {
    $path = $uploaded_file->getRealPath();
    if (!is_string($path) || $path === '') {
      return NULL;
    }
    $handle = @fopen($path, 'rb');
    if ($handle === FALSE) {
      return NULL;
    }
    $bytes = (string) fread($handle, 12);
    fclose($handle);

    if (str_starts_with($bytes, '%PDF-')) {
      return 'application/pdf';
    }
    if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
      return 'image/png';
    }
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
      return 'image/jpeg';
    }
    return NULL;
  }

  /**
   * Sanitizes a client-provided upload filename.
   */
  protected function sanitizeCommentFilename(string $filename, string $extension): string {
    $basename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?? '';
    $basename = preg_replace('/_+/', '_', $basename) ?? '';
    $basename = trim($basename, '_.');
    if ($basename === '' || $basename === $extension) {
      $basename = 'attachment_' . $this->requestTime() . '.' . $extension;
    }
    if (!str_ends_with(strtolower($basename), '.' . $extension)) {
      $basename .= '.' . $extension;
    }
    if (strlen($basename) > self::MAX_FILENAME_LENGTH) {
      $suffix = '.' . $extension;
      $basename = substr($basename, 0, self::MAX_FILENAME_LENGTH - strlen($suffix)) . $suffix;
    }
    return $basename;
  }

  /**
   * Returns the schema id attached to an application.
   */
  protected function applicationSchemaId(ApplicationInterface $application): ?int {
    if (!$application->hasField('field_schema') || $application->get('field_schema')->isEmpty()) {
      return NULL;
    }
    $target_id = (int) $application->get('field_schema')->target_id;
    return $target_id > 0 ? $target_id : NULL;
  }

  /**
   * Builds a random one-time claim token.
   */
  protected function claimToken(): string {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
  }

  /**
   * Normalizes public UUID inputs.
   */
  protected function normalizeUuid(mixed $uuid): ?string {
    if (!is_string($uuid)) {
      return NULL;
    }
    $uuid = strtolower(trim($uuid));
    return preg_match(self::UUID_PATTERN, $uuid) === 1 ? $uuid : NULL;
  }

  /**
   * Returns the current request time.
   */
  protected function requestTime(): int {
    return $this->time instanceof TimeInterface ? $this->time->getRequestTime() : time();
  }

  /**
   * Derives the comment author role from the authenticated account.
   */
  protected function authorRoleForAccount(AccountInterface $account): string {
    if ($this->isStaffAccount($account)) {
      return 'staff';
    }
    return 'citizen';
  }

  /**
   * Creates a private, non-cacheable JSON response.
   */
  protected function noStoreResponse(array $data): JsonResponse {
    $response = new JsonResponse($data);
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
    return $response;
  }

  /**
   * Creates a private public v1 error envelope.
   */
  protected function apiV1Error(string $code, string $message, int $status, array $details = []): JsonResponse {
    $error = [
      'code' => $code,
      'message' => $message,
    ];
    if ($details !== []) {
      $error['details'] = $details;
    }
    return $this->noStoreResponse([
      'error' => $error,
      'meta' => [
        'apiVersion' => self::API_VERSION,
      ],
    ])->setStatusCode($status);
  }

  /**
   * Creates the v1 not-found response for hidden or missing applications.
   */
  protected function applicationNotFoundV1(): JsonResponse {
    return $this->apiV1Error(
      'application.not_found',
      'Application not found.',
      Response::HTTP_NOT_FOUND,
    );
  }

  /**
   * Loads an application by numeric entity ID or UUID.
   *
   * @param string $application_id
   *   The incoming application identifier.
   *
   * @return \Drupal\beantragt_application\Entity\ApplicationInterface|null
   *   The loaded application or NULL.
   */
  protected function loadApplication(string $application_id): ?ApplicationInterface {
    $storage = $this->manager->getStorage('application');
    if (ctype_digit($application_id)) {
      $application = $storage->load((int) $application_id);
      return $application instanceof ApplicationInterface ? $application : NULL;
    }

    $applications = $storage->loadByProperties(['uuid' => $application_id]);
    $application = reset($applications);
    return $application instanceof ApplicationInterface ? $application : NULL;
  }

  /**
   * Formats an entity timestamp as an ISO-8601 string for the frontend.
   */
  protected function formatTimestamp(int $timestamp): string {
    return gmdate('c', $timestamp);
  }

}
