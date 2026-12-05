<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Blocks generic upload ingress before the controller spools any file bytes.
 */
final class JsonApiWriteSubscriber implements EventSubscriberInterface {

  public const FIELDS = [
    'application_attachment' => ['field_file', 'field_guard_derivative'],
    'application_comment' => ['field_attachments'],
    'bulk_item' => ['field_file'],
  ];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['denyUpload', 29]];
  }

  /**
   * Refuses generic upload routes for case resources.
   */
  public function denyUpload(RequestEvent $event): void {
    $route = $event->getRequest()->attributes->get('_route');
    if (is_string($route) && preg_match('/^jsonapi\.(application_attachment|application_comment)--[^.]+\.file_upload\./', $route)) {
      throw new AccessDeniedHttpException('Use the case attachment upload endpoint.');
    }
  }

}
