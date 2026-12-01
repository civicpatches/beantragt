<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs idempotent staff creates and replays their short-lived responses.
 */
final class StaffApplicationIdempotency {

  public function __construct(
    private readonly KeyValueStoreExpirableInterface $store,
    private readonly LockBackendInterface $lock,
    private readonly StaffApplicationAccess $access,
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Creates a resource once per key or returns the existing result.
   *
   * Call after the route's authentication, permission and any additional
   * access checks. Case visibility and the required entity operation are
   * checked here on both paths.
   *
   * @param string|null $key
   *   The Idempotency-Key request header.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current account authorized by the route.
   * @param string $routeName
   *   The Drupal route name.
   * @param string $applicationUuid
   *   The application UUID from the route.
   * @param string $bodyHash
   *   The validated JSON body's fingerprint from ApplicationIdempotency.
   * @param callable(): (\Drupal\beantragt_application\Service\StaffCreationResult|\Symfony\Component\HttpFoundation\JsonResponse) $sideEffect
   *   Returns IDs after creation, or a 4xx staff response when the request was
   *   rejected before making any changes. A thrown exception may follow a
   *   change, so its reservation expires on the normal schedule.
   * @param string $operation
   *   The route's required application access operation, e.g. 'update' for
   *   creating decision drafts.
   * @param (callable(\Drupal\beantragt_application\Service\StaffCreationResult): \Symfony\Component\HttpFoundation\Response)|null $render
   *   Optional read-only renderer invoked on both paths. Use immutable
   *   content or a fixed revision identified by the retained IDs.
   */
  public function run(?string $key, AccountInterface $account, string $routeName, string $applicationUuid, string $bodyHash, callable $sideEffect, string $operation = 'view', ?callable $render = NULL): Response {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || (string) $this->currentUser->id() !== (string) $account->id()) {
      throw new \LogicException('Staff idempotency requires the current request and account.');
    }
    $application_uuid = strtolower($applicationUuid);
    $binding = $this->access->bindApplication($request, $application_uuid, $operation);
    if ($binding instanceof JsonResponse) {
      return $binding;
    }

    if ($key === NULL) {
      return StaffApiResponse::error('request.idempotency_key_required', 'Idempotency-Key is required.', Response::HTTP_BAD_REQUEST);
    }
    if (preg_match(PublicApplicationIdempotencyService::IDEMPOTENCY_KEY_PATTERN, $key) !== 1) {
      return StaffApiResponse::error('request.invalid', 'Idempotency-Key must contain 32 to 128 safe characters.', Response::HTTP_BAD_REQUEST);
    }
    if (preg_match('/\A[a-f0-9]{64}\z/', $bodyHash) !== 1) {
      throw new \InvalidArgumentException('The body fingerprint must be a SHA-256 hash.');
    }
    $scope = serialize([(string) $account->id(), $routeName, $application_uuid, $key]);
    $store_key = 'staff.v1.' . hash('sha256', $scope);
    $lock_name = 'beantragt_application.idempotency.' . $store_key;
    if (!$this->lock->acquire($lock_name, ApplicationIdempotency::TTL)) {
      return $this->conflict('A request with this Idempotency-Key is in progress.');
    }

    try {
      $record = $this->store->get($store_key);
      if (is_array($record)) {
        if ($record['payloadHash'] !== $bodyHash) {
          return $this->conflict('Idempotency-Key was already used with a different request payload.');
        }
        if (!isset($record['id'])) {
          return $this->conflict('A request with this Idempotency-Key has no completed response.');
        }
        return (new StaffCreationResult($record['id'], $record['httpStatus'], $record['statusId']))->toResponse($render);
      }

      // Reserve before invoking the callback. An interrupted request or a
      // failed response write could otherwise repeat a partially made change.
      $record = ['payloadHash' => $bodyHash];
      $this->store->setWithExpire($store_key, $record, ApplicationIdempotency::TTL);
      $result = $sideEffect();
      if ($result instanceof JsonResponse) {
        if (!$result->isClientError()) {
          throw new \UnexpectedValueException('Only creation results and pre-mutation client errors are supported.');
        }
        $this->store->delete($store_key);
        StaffApiResponse::preventStorage($result);
        return $result;
      }
      $this->complete($store_key, $record, $result);
      return $result->toResponse($render);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Completes the reservation with the validated replay fields.
   */
  private function complete(string $storeKey, array $record, StaffCreationResult $result): void {
    $this->store->setWithExpire($storeKey, $record + [
      'id' => $result->id,
      'httpStatus' => $result->httpStatus,
      'statusId' => $result->statusId,
    ], ApplicationIdempotency::TTL);
  }

  /**
   * Reports a key already bound to another request or an incomplete result.
   */
  private function conflict(string $message): JsonResponse {
    return StaffApiResponse::error('request.idempotency_conflict', $message, Response::HTTP_CONFLICT);
  }

}
