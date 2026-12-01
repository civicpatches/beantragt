<?php

declare(strict_types=1);

namespace Drupal\beantragt_schema\EventSubscriber;

use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvent;
use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps messages and attachments on their application-scoped APIs.
 */
final class JsonApiResourceTypeSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ResourceTypeBuildEvents::BUILD => 'disableResourceTypes'];
  }

  /**
   * Disables all JSON:API routes for messages and attachments.
   */
  public function disableResourceTypes(ResourceTypeBuildEvent $event): void {
    if (in_array($event->getResourceTypeName(), [
      'application_comment--application_comment',
      'application_attachment--application_attachment',
    ], TRUE)) {
      $event->disableResourceType();
    }
  }

}
