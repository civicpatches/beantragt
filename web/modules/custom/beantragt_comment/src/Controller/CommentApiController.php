<?php

declare(strict_types=1);

namespace Drupal\beantragt_comment\Controller;

use Drupal\beantragt_comment\Service\ApplicationComments;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps the existing comment endpoints on their original HTTP contracts.
 */
final class CommentApiController implements ContainerInjectionInterface {

  public function __construct(private readonly ApplicationComments $comments) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('beantragt_comment.application_comments'));
  }

  /**
   * Lists comments in the legacy format.
   */
  public function list(string $application_id): JsonResponse {
    return $this->comments->list($application_id);
  }

  /**
   * Lists comments in the citizen v1 format.
   */
  public function listV1(string $application_uuid, Request $request): JsonResponse {
    return $this->comments->listV1($application_uuid, $request);
  }

  /**
   * Posts a comment in the legacy format.
   */
  public function add(string $application_id, Request $request): JsonResponse {
    return $this->comments->add($application_id, $request);
  }

  /**
   * Posts a comment in the citizen v1 format.
   */
  public function addV1(string $application_uuid, Request $request): JsonResponse {
    return $this->comments->addV1($application_uuid, $request);
  }

  /**
   * Uploads a citizen v1 comment attachment.
   */
  public function uploadV1(string $application_uuid, Request $request): JsonResponse {
    return $this->comments->uploadV1($application_uuid, $request);
  }

  /**
   * Uploads a legacy comment attachment.
   */
  public function upload(string $application_id, Request $request): JsonResponse {
    return $this->comments->upload($application_id, $request);
  }

  /**
   * Downloads a legacy comment attachment.
   */
  public function downloadAttachment(string $application_id, string $file_uuid): BinaryFileResponse {
    return $this->comments->downloadAttachment($application_id, $file_uuid);
  }

}
