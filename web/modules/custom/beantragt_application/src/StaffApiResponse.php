<?php

declare(strict_types=1);

namespace Drupal\beantragt_application;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds the shared staff v1 response envelope.
 */
final class StaffApiResponse {

  /**
   * Wraps successful data with the version and optional resource metadata.
   */
  public static function success(mixed $data, array $meta = [], ?CacheableMetadata $cacheability = NULL): JsonResponse {
    $payload = ['data' => $data, 'meta' => ['apiVersion' => '1.0'] + $meta];
    if ($cacheability !== NULL) {
      $response = new CacheableJsonResponse($payload);
      $response->addCacheableDependency($cacheability);
    }
    else {
      $response = new JsonResponse($payload);
    }
    self::preventStorage($response);
    return $response;
  }

  /**
   * Wraps a public error code and message in the v1 envelope.
   */
  public static function error(string $code, string $message, int $status, ?array $details = NULL): JsonResponse {
    $error = ['code' => $code, 'message' => $message];
    if ($details !== NULL) {
      $error['details'] = $details !== [] && array_is_list($details) ? $details : (object) $details;
    }
    $response = new JsonResponse(['error' => $error, 'meta' => ['apiVersion' => '1.0']], $status);
    self::preventStorage($response);
    return $response;
  }

  /**
   * Applies the staff API's cache policy to any response.
   */
  public static function preventStorage(Response $response): void {
    $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
    $response->headers->set('Pragma', 'no-cache');
  }

}
