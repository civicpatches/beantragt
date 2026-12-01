<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Access;

use Drupal\beantragt_application\Exception\StaffApiAccessException;
use Drupal\beantragt_application\Service\StaffApplicationAccess;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\SessionConfigurationInterface;
use Drupal\user\Access\PermissionAccessCheck;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;

/**
 * Checks staff request access before any workspace or application lookup.
 */
final class StaffApiAccessCheck implements AccessInterface {

  public function __construct(
    private readonly SessionConfigurationInterface $sessionConfiguration,
    private readonly CsrfRequestHeaderAccessCheck $csrfCheck,
  ) {}

  /**
   * Enforces the ordered staff access contract for a matched request.
   */
  public function access(Route $route, AccountInterface $account, Request $request): AccessResultInterface {
    $has_cookie = $this->sessionConfiguration->hasSession($request);
    // Symfony surfaces Basic credentials both as Authorization and as the
    // PHP_AUTH_* headers used by Drupal's Basic authentication provider.
    $has_basic = preg_match('/^\s*Basic(?:\s|$)/i', $request->headers->get('Authorization', '')) === 1
      || ($request->headers->has('PHP_AUTH_USER') && $request->headers->has('PHP_AUTH_PW'));
    if ($has_cookie && $has_basic) {
      throw new StaffApiAccessException(Response::HTTP_BAD_REQUEST, 'auth.ambiguous', 'Send only one authentication credential.');
    }
    $allows_basic = $request->isMethodSafe() && in_array('basic_auth', $route->getOption('_auth') ?? [], TRUE);
    $has_authenticated_session = $has_cookie && $request->hasSession()
      && (int) $request->getSession()->get('uid') === (int) $account->id();
    if (!$account->isAuthenticated() || !($has_authenticated_session || ($has_basic && $allows_basic))) {
      throw new StaffApiAccessException(Response::HTTP_UNAUTHORIZED, 'auth.required', 'Authentication required.');
    }
    if (!StaffApplicationAccess::supportsAccount($account)) {
      throw new StaffApiAccessException(Response::HTTP_FORBIDDEN, 'auth.unsupported_profile', 'This endpoint requires a staff account.');
    }
    if (!$request->isMethodSafe()) {
      $allowed_types = $route->getOption('_staff_api_upload')
        ? ['multipart/form-data']
        : ['application/json'];
      if ($route->getOption('_staff_api_allow_jsonapi')) {
        $allowed_types[] = 'application/vnd.api+json';
      }
      $media_type = strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0]));
      if (!in_array($media_type, $allowed_types, TRUE)) {
        throw new StaffApiAccessException(
          Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
          'request.unsupported_media_type',
          'Content-Type must be ' . implode(' or ', $allowed_types) . '.',
        );
      }
    }

    // Drupal combines access results without short-circuiting and appends its
    // dynamic CSRF checker after static permissions. Reuse both route checks
    // here so their failures stop immediately and CSRF takes precedence.
    if ($route->hasRequirement('_csrf_request_header_token') && !$this->csrfCheck->access($request, $account)->isAllowed()) {
      throw new StaffApiAccessException(Response::HTTP_FORBIDDEN, 'csrf.invalid', 'A valid X-CSRF-Token request header is required.');
    }
    if ($route->hasRequirement('_permission') && !(new PermissionAccessCheck())->access($route, $account)->isAllowed()) {
      throw new StaffApiAccessException(Response::HTTP_FORBIDDEN, 'permission.denied', 'The authenticated staff account lacks permission for this operation.');
    }
    return AccessResult::allowed()->setCacheMaxAge(0);
  }

}
