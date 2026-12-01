<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Component\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fields a staff creation route can retain for replay.
 */
final class StaffCreationResult {

  public function __construct(
    public readonly string $id,
    public readonly int $httpStatus = Response::HTTP_CREATED,
    public readonly ?string $statusId = NULL,
  ) {
    if (!Uuid::isValid($id) || ($statusId !== NULL && !Uuid::isValid($statusId))) {
      throw new \InvalidArgumentException('Staff creation result IDs must be UUIDs.');
    }
    if (!in_array($httpStatus, [Response::HTTP_OK, Response::HTTP_CREATED, Response::HTTP_ACCEPTED], TRUE)) {
      throw new \InvalidArgumentException('Staff creation must return a successful HTTP status with a body.');
    }
  }

  /**
   * Builds the same response for a creation and its replay.
   *
   * @param (callable(self): \Symfony\Component\HttpFoundation\Response)|null $render
   *   Builds a route-specific response from the retained result.
   */
  public function toResponse(?callable $render = NULL): Response {
    if ($render === NULL) {
      $data = ['id' => $this->id];
      if ($this->statusId !== NULL) {
        $data['statusId'] = $this->statusId;
      }
      $response = StaffApiResponse::success($data);
    }
    else {
      $response = $render($this);
      StaffApiResponse::preventStorage($response);
    }
    $response->setStatusCode($this->httpStatus);
    return $response;
  }

}
