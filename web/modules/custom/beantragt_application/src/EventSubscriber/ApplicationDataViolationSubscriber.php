<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\EventSubscriber;

use Drupal\beantragt_application\Plugin\Validation\Constraint\ApplicationDataConstraint;
use Drupal\jsonapi\Exception\UnprocessableHttpEntityException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Preserves the issue code and JSON pointer that core's normalizer discards.
 */
final class ApplicationDataViolationSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::EXCEPTION => ['onException', 40]];
  }

  /**
   * Only handles our own violation after JSON:API filtered inaccessible fields.
   */
  public function onException(ExceptionEvent $event): void {
    $exception = $event->getThrowable();
    if (!$exception instanceof UnprocessableHttpEntityException) {
      return;
    }
    foreach ($exception->getViolations() as $violation) {
      if (!$violation->getConstraint() instanceof ApplicationDataConstraint) {
        continue;
      }
      $cause = $violation->getCause();
      $field = $cause['field'];
      $pointer = '/data/attributes/field_data';
      if ($field !== '') {
        $pointer .= '/' . str_replace(['~', '/'], ['~0', '~1'], $field);
        if ($cause['entry'] !== NULL) {
          $pointer .= '/' . $cause['entry'];
        }
      }
      $error = [
        'status' => '422',
        'code' => $violation->getCode(),
        'detail' => (string) $violation->getMessage(),
        'source' => ['pointer' => $pointer],
      ];
      $event->setResponse(new JsonResponse(['errors' => [$error]], 422, [
        'Content-Type' => 'application/vnd.api+json',
        'Cache-Control' => 'private, no-store',
      ]));
      return;
    }
  }

}
