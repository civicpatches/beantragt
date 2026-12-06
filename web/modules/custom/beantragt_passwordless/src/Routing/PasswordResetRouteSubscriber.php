<?php

declare(strict_types=1);

namespace Drupal\beantragt_passwordless\Routing;

use Drupal\beantragt_passwordless\Service\OtpService;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\user\UserInterface;
use Symfony\Component\Routing\RouteCollection;

/**
 * Restricts Drupal's core one-time password reset routes.
 */
final class PasswordResetRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach (['user.reset', 'user.reset.form', 'user.reset.login'] as $name) {
      $collection->get($name)?->setRequirement('_custom_access', self::class . '::access');
    }
  }

  /**
   * Rechecks the target account's current roles before any reset controller.
   */
  public static function access(string $uid): AccessResultInterface {
    $account = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
    return AccessResult::allowedIf($account instanceof UserInterface && !OtpService::isNonInteractiveAccount($account))
      ->setCacheMaxAge(0);
  }

}
