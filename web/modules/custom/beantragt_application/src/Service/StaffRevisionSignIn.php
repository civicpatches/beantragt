<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Authentication\AuditedBasicAuth;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Reads verifiable sign-in metadata for a specific staff account.
 *
 * @phpstan-type SignIn array{array{authenticationMethod: string, signInProviderLabel?: string}, array<string, string>}
 */
final class StaffRevisionSignIn {

  public const UNKNOWN = [['authenticationMethod' => 'unknown'], []];

  public function __construct(
    private readonly RequestStack $requestStack,
    private readonly AccountInterface $currentUser,
    private readonly SessionConfigurationInterface $sessionConfiguration,
  ) {}

  /**
   * Returns staff-visible audit metadata and private SSO details.
   *
   * @return SignIn
   *   The method and optional provider label, followed by private SSO context.
   */
  public function forAccount(int $uid): array {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || $uid <= 0 || $uid !== (int) $this->currentUser->id()
      || !StaffApplicationAccess::supportsAccount($this->currentUser)) {
      return self::UNKNOWN;
    }
    $basic_uid = $request->attributes->get(AuditedBasicAuth::REQUEST_UID);
    if ($basic_uid !== NULL) {
      return $basic_uid === $uid ? [['authenticationMethod' => 'basic'], []] : self::UNKNOWN;
    }
    if (!$this->sessionConfiguration->hasSession($request) || !$request->hasSession()) {
      return self::UNKNOWN;
    }
    $session = $request->getSession();
    if ((int) $session->get('uid') !== $uid) {
      return self::UNKNOWN;
    }
    $code = $session->get('beantragt_passwordless.last_login');
    if (is_array($code) && ($code['method'] ?? NULL) === 'code' && (int) ($code['uid'] ?? 0) === $uid) {
      return [['authenticationMethod' => 'code'], []];
    }
    $sso = $session->get('beantragt_sso.last_login');
    if (!is_array($sso) || ($sso['method'] ?? NULL) !== 'sso' || (int) ($sso['uid'] ?? 0) !== $uid) {
      return self::UNKNOWN;
    }
    $public = ['authenticationMethod' => 'sso'];
    $label = $sso['label'] ?? NULL;
    if (is_string($label) && $label !== '' && mb_check_encoding($label, 'UTF-8')) {
      $public['signInProviderLabel'] = $label;
    }
    $private = array_filter([
      'providerId' => $sso['provider'] ?? NULL,
      'assuranceLevel' => $sso['assurance_level'] ?? NULL,
    ], static fn(mixed $value): bool => is_string($value) && $value !== '');
    return [$public, $private];
  }

}
