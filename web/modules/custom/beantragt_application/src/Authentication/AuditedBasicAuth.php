<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderChallengeInterface;
use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Records a successful Basic authentication on the request it verified.
 */
final class AuditedBasicAuth implements AuthenticationProviderInterface, AuthenticationProviderChallengeInterface {

  public const REQUEST_UID = '_beantragt_verified_basic_uid';

  public function __construct(
    private readonly AuthenticationProviderInterface&AuthenticationProviderChallengeInterface $inner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(Request $request) {
    return $this->inner->applies($request);
  }

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request) {
    $account = $this->inner->authenticate($request);
    if ($account instanceof AccountInterface) {
      $request->attributes->set(self::REQUEST_UID, (int) $account->id());
    }
    return $account;
  }

  /**
   * {@inheritdoc}
   */
  public function challengeException(Request $request, \Exception $previous) {
    return $this->inner->challengeException($request, $previous);
  }

}
