<?php

declare(strict_types=1);

namespace Drupal\beantragt_comment;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\beantragt_application\Access\ApplicationCommentStaffScope;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_comment\Entity\ApplicationCommentInterface;
use Drupal\beantragt_roles_api\BeantragtRoles;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Defines the access control handler for the application_comment entity type.
 */
final class ApplicationCommentAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Constructs the access handler.
   */
  public function __construct(EntityTypeInterface $entity_type, protected readonly ApplicationCommentStaffScope $staffScope) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static($entity_type, $container->get('beantragt_application.comment_staff_scope'));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    // Messages of erased accounts belong to the anonymous user (uid 0). An
    // anonymous visitor must never match that owner, whatever permissions
    // the anonymous role carries.
    if ((int) $account->id() === 0) {
      return AccessResult::forbidden('Anonymous users cannot access application messages.')
        ->cachePerUser();
    }

    $admin = $account->hasPermission($this->entityType->getAdminPermission());
    if ($operation === 'view' && $entity instanceof ApplicationCommentInterface && $entity->isInternal()) {
      $application = $this->commentApplication($entity);
      if (!$application instanceof ApplicationInterface || (!$admin && !$account->hasPermission('view application_comment entities'))) {
        return AccessResult::forbidden()->cachePerPermissions()->addCacheableDependency($entity);
      }
      return $this->staffScope->canReadInternalComment($account, $application)->addCacheableDependency($entity);
    }

    if ($admin) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    switch ($operation) {
      case 'view':
        $permission = AccessResult::allowedIfHasPermission($account, 'view application_comment entities')
          ->cachePerUser()->addCacheableDependency($entity)->addCacheContexts(['user.roles']);
        return $permission->isAllowed()
          ? $permission->andIf($this->commentApplicationAccess($entity, $account))
          : $permission;

      case 'delete':
        if ($account->hasPermission('delete any application_comment entities')) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        $application = $this->commentApplication($entity);
        if ($application instanceof ApplicationInterface && $application->isEmailConfirmed()) {
          // Messages on a submitted application belong to the record of the
          // authority, like the application itself.
          return AccessResult::forbidden('Messages on submitted applications stay with the authority.')
            ->cachePerPermissions()
            ->addCacheableDependency($entity)
            ->addCacheableDependency($application);
        }
        $account_id = (int) $account->id();
        return AccessResult::allowedIf(
          $account->hasPermission('delete own application_comment entities') &&
          $account_id > 0 &&
          $account_id === (int) $entity->getOwnerId()
        )->cachePerPermissions()->cachePerUser()->addCacheableDependency($entity);

      default:
        // Comments are immutable. No update operation.
        return AccessResult::neutral();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIf(
      $account->hasPermission($this->entityType->getAdminPermission())
      || (
        BeantragtRoles::isServiceAccount($account)
        && $account->hasPermission('create application_comment entities')
      )
    )->cachePerPermissions()->cachePerUser();
  }

  /**
   * Checks whether the account can access the related application.
   */
  protected function commentApplicationAccess(EntityInterface $comment, AccountInterface $account): AccessResultInterface {
    $application = $this->commentApplication($comment);
    if (!$application instanceof ApplicationInterface) {
      return AccessResult::forbidden('The comment has no application.');
    }

    if ($this->isStaff($account)) {
      return $application->access('view', $account, TRUE);
    }

    $account_id = (int) $account->id();
    return AccessResult::allowedIf($account_id > 0 && (int) $application->getOwnerId() === $account_id)
      ->cachePerUser()->addCacheableDependency($application);
  }

  /**
   * Loads the application a comment belongs to, or NULL.
   */
  protected function commentApplication(EntityInterface $comment): ?ApplicationInterface {
    if (!$comment instanceof FieldableEntityInterface
      || !$comment->hasField('field_application')
      || $comment->get('field_application')->isEmpty()) {
      return NULL;
    }
    $application = $comment->get('field_application')->entity;
    return $application instanceof ApplicationInterface ? $application : NULL;
  }

  /**
   * Identifies staff accounts for application view access.
   */
  protected function isStaff(AccountInterface $account): bool {
    return (int) $account->id() === 1 || BeantragtRoles::isStaffAccount($account);
  }

}
