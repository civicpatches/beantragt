<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_passwordless\Functional;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\OneTimeAuthentication;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the machine account policy on Drupal's password recovery routes.
 */
#[Group('beantragt_passwordless')]
#[RunTestsInSeparateProcesses]
final class CorePasswordResetTest extends BrowserTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['beantragt_passwordless'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The public form confirms every request but only mails interactive users.
   */
  public function testRecoveryFormSuppressesMachineMail(): void {
    foreach (['service_account', 'bulk_agent'] as $name) {
      $this->ensureRole($name);
    }
    foreach (['service_account', 'bulk_agent', NULL] as $role) {
      $account = $this->drupalCreateUser(values: ['roles' => $role === NULL ? [] : [$role]]);
      $this->drupalGet('user/password');
      $this->submitForm(['name' => $account->getEmail()], 'Submit');
      $this->assertSession()->pageTextContains('is a valid account, an email will be sent with instructions to reset your password.');
      $this->container->get('state')->resetCache();
      $this->assertCount($role === NULL ? 1 : 0, $this->getMails(['id' => 'user_password_reset']));
    }
  }

  /**
   * A recovery link already issued to a machine account cannot log it in.
   */
  public function testRecoveryLinkRejectsMachineAccounts(): void {
    foreach (['service_account', 'bulk_agent'] as $role) {
      $this->ensureRole($role);
      $account = $this->drupalCreateUser(values: ['roles' => [$role]]);
      $timestamp = \Drupal::time()->getRequestTime();
      $parameters = [
        'uid' => $account->id(),
        'timestamp' => $timestamp,
        'hash' => $this->container->get(OneTimeAuthentication::class)->generateHmac($account, $timestamp),
      ];
      foreach (['user.reset', 'user.reset.login'] as $route) {
        $this->drupalGet(Url::fromRoute($route, $parameters));
        $this->assertSession()->statusCodeEquals(403);
      }
    }

    $account = $this->drupalCreateUser();
    $timestamp = \Drupal::time()->getRequestTime();
    $this->drupalGet(Url::fromRoute('user.reset', [
      'uid' => $account->id(),
      'timestamp' => $timestamp,
      'hash' => $this->container->get(OneTimeAuthentication::class)->generateHmac($account, $timestamp),
    ]));
    $this->assertSession()->pageTextContains('one-time login');
  }

  /**
   * Adds a machine role when it was not installed with dependencies.
   */
  private function ensureRole(string $id): void {
    if (Role::load($id) === NULL) {
      Role::create(['id' => $id, 'label' => $id])->save();
    }
  }

}
