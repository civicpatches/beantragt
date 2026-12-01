<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\EventSubscriber;

use Drupal\beantragt_application\Exception\StaffApiException;
use Drupal\beantragt_application\StaffApiResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * Renders staff v1 errors and applies staff v1 response headers.
 */
final class StaffApiResponseSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::EXCEPTION => ['onException', 100],
      KernelEvents::RESPONSE => ['onResponse', -1000],
    ];
  }

  /**
   * Renders a staff API error in the v1 envelope.
   */
  public function onException(ExceptionEvent $event): void {
    $error = $event->getThrowable();
    if ($error instanceof StaffApiException) {
      $event->setResponse(StaffApiResponse::error($error->errorCode, $error->getMessage(), $error->getStatusCode(), $error->details));
    }
  }

  /**
   * Enforces response headers even when a request fails outside a controller.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $route = $request->attributes->get(RouteObjectInterface::ROUTE_OBJECT);
    $paths = [$request->getPathInfo()];
    if ($route instanceof Route) {
      $paths[] = $route->getPath();
    }
    foreach ($paths as $path) {
      if ($path === '/api/v1/staff' || str_starts_with($path, '/api/v1/staff/')) {
        $response = $event->getResponse();
        StaffApiResponse::preventStorage($response);
        $challenges = $response->headers->all('WWW-Authenticate');
        $challenges = array_values(array_filter($challenges, static fn(string $challenge): bool => preg_match('/^\s*Basic(?:\s|$)/i', $challenge) !== 1));
        if ($challenges === []) {
          $response->headers->remove('WWW-Authenticate');
        }
        else {
          $response->headers->set('WWW-Authenticate', $challenges);
        }
        return;
      }
    }
  }

}
