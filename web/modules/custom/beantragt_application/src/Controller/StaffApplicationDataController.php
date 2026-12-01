<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Controller;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationDataValidationException;
use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\Service\ApplicationDataCorrection;
use Drupal\beantragt_application\Service\ApplicationDataCorrectionHistory;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\beantragt_application\Service\StaffApplicationVersion;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Handles versioned data corrections and their audited history.
 */
final class StaffApplicationDataController implements ContainerInjectionInterface {

  public function __construct(
    private readonly StaffApplicationAccess $staffAccess,
    private readonly StaffApplicationVersion $version,
    private readonly ApplicationDataCorrection $correction,
    private readonly ApplicationDataCorrectionHistory $history,
    private readonly ProtectedAccessLog $accessLog,
    private readonly AccountInterface $account,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('beantragt_application.staff_access'),
      $container->get('beantragt_application.staff_application_version'),
      $container->get('beantragt_application.data_correction'),
      $container->get('beantragt_application.data_correction_history'),
      $container->get('beantragt_application.protected_access_log'),
      $container->get('current_user'),
    );
  }

  /**
   * Corrects submitted data using the case's pinned form revision.
   */
  public function update(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid));
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    $this->assertCorrectionAccess($application);

    try {
      $payload = json_decode($request->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
      $allowed = ['expectedVersion', 'data', 'reason'];
      if (!is_array($payload) || array_diff(array_keys($payload), $allowed) !== []) {
        throw new BadRequestHttpException('The request must be a JSON object containing only expectedVersion, data and reason.');
      }
      $data = $payload['data'] ?? NULL;
      // A JSON list decodes to a list of consecutive integer keys.
      if (!is_array($data) || array_is_list($data)) {
        throw new BadRequestHttpException('Application data must be a non-empty object keyed by form field identifiers.');
      }
      if (array_key_exists('expectedVersion', $payload)
        && (!is_string($payload['expectedVersion']) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $payload['expectedVersion']) !== 1)) {
        throw new BadRequestHttpException('expectedVersion must be a valid version token.');
      }
      $this->correction->assertDataShape($data);
      $this->correction->assertRequestSize($application, $data);
      $reason = $this->correction->normalizeReason($payload['reason'] ?? NULL, strict: TRUE);
      $saved = $this->version->save(
        $application,
        $payload['expectedVersion'] ?? NULL,
        function (ApplicationInterface $current) use ($data, $reason): void {
          $this->correction->assertTransferAvailable($current);
          $this->correction->prepare($current, $data, $reason);
        },
        serialize: TRUE,
        authorize: function (?ApplicationInterface $current, bool $locking_read) use ($request): void {
          $current = $this->staffAccess->requireCurrentApplicationVisible($request, $current, $locking_read);
          $this->assertCorrectionAccess($current);
        },
        accessFields: ['field_data', 'field_schema_version'],
      );
    }
    catch (\JsonException | BadRequestHttpException $exception) {
      $message = $exception instanceof BadRequestHttpException ? $exception->getMessage() : 'The request body must be valid JSON.';
      throw new StaffApiException(400, 'request.invalid', $message, previous: $exception);
    }
    catch (UnprocessableEntityHttpException $exception) {
      // Only expose explicit field metadata. Exception messages may contain
      // stored values or internal IDs.
      $details = $exception instanceof ApplicationDataValidationException ? [
        [
          'field' => $exception->field,
          'section' => $exception->section,
          'entry' => $exception->entry,
          'reason' => $exception->reason,
        ],
      ] : NULL;
      throw new StaffApiException(422, 'application.data_edit_invalid', 'The corrected data does not match the submitted form.', $details, $exception);
    }

    return StaffApiResponse::success(['id' => $saved->uuid()], [
      'resource' => 'staffApplication',
      'version' => $this->version->issue($saved),
    ]);
  }

  /**
   * Lists corrections in reverse revision order.
   */
  public function history(string $application_uuid, Request $request): JsonResponse {
    $binding = $this->staffAccess->bindApplication($request, strtolower($application_uuid));
    if ($binding instanceof JsonResponse) {
      return $binding;
    }
    $application = $binding['application'];
    if (!$this->history->canRead($application, v1: TRUE)) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated staff account cannot read the correction history.');
    }

    $cursor = $request->query->all()['before'] ?? NULL;
    $boundary = $cursor === NULL ? NULL : $this->history->revisionBoundary($application, $cursor);
    if ($cursor !== NULL && $boundary === NULL) {
      throw new StaffApiException(400, 'request.invalid', 'Invalid correction history cursor.');
    }
    [$entries, $next_before] = $this->history->page($application, $boundary, v1: TRUE);
    $this->accessLog->record($application, $this->account, 'admin_data_history', deduplicate: FALSE);

    return StaffApiResponse::success($entries, [
      'resource' => 'staffApplicationDataCorrections',
      'nextBefore' => $next_before === NULL ? NULL : $this->history->cursor($application, $next_before),
    ]);
  }

  /**
   * Applies the legacy case rule with the staff API error envelope.
   */
  private function assertCorrectionAccess(ApplicationInterface $application): void {
    try {
      $this->correction->assertAccess($application);
    }
    catch (AccessDeniedHttpException $exception) {
      throw new StaffApiException(403, 'application.forbidden', 'The authenticated staff account cannot correct this application.', previous: $exception);
    }
  }

}
