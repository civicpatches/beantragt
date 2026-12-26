<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_comment\Kernel;

use Drupal\beantragt_application\Service\AttachmentScanService;
use Drupal\beantragt_comment\Controller\CommentApiController;
use Drupal\beantragt_comment\Entity\ApplicationComment;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileExists;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Tests\beantragt_application\Kernel\NativePrivateFilesTrait;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests persistence of comments with attachments.
 */
#[CoversClass(ApplicationComment::class)]
#[CoversClass(CommentApiController::class)]
#[Group('beantragt_comment')]
#[RunTestsInSeparateProcesses]
final class AttachmentOnlyCommentKernelTest extends GroupKernelTestBase {

  use NativePrivateFilesTrait;

  private const APPLICATION_UUID = '90000000-0000-4000-8000-000000000001';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth',
    'datetime',
    'file',
    'jsonapi',
    'json_form_widget',
    'language',
    'serialization',
    'beantragt_schema',
    'beantragt_workflow_status',
    'beantragt_application',
    'beantragt_private_files',
    'beantragt_group',
    'beantragt_roles_api',
    'beantragt_workflow',
    'beantragt_notification',
    'beantragt_comment',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->cleanNativePrivateFiles();
    parent::tearDown();
  }

  /**
   * An empty body survives SQL storage without a required-field violation.
   */
  public function testEmptyBodyCanBeStored(): void {
    $this->installEntitySchema('application');
    $this->installEntitySchema('application_comment');
    $this->insertApplication(0);
    $comment = ApplicationComment::create([
      'field_application' => 1,
      'field_body' => '',
      'field_author_role' => 'citizen',
      'uid' => 1,
    ]);
    $this->assertCount(0, $comment->get('field_body')->validate());
    $comment->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('application_comment');
    $storage->resetCache();
    $this->assertSame('', $storage->load($comment->id())->getBody() ?? '');
  }

  /**
   * A failed comment save leaves the same upload available for a retry.
   */
  #[DataProvider('replyRoles')]
  public function testCanRetryWithSameUploadAfterSaveFailure(string $author_role): void {
    $this->prepareNativePrivateFiles();
    foreach (['application', 'application_comment', 'application_attachment', 'file'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->insertApplication((int) $this->getCurrentUser()->id());
    if ($author_role === 'staff') {
      $this->setCurrentUser(User::load(1));
    }
    $uid = (int) $this->getCurrentUser()->id();

    $file = $this->container->get('beantragt_private_files.store')
      ->write("%PDF-1.4\n%%EOF\n", 'private://application_comments/1/reply.pdf', FileExists::Error);
    $file->setOwnerId($uid);
    $file->setTemporary();
    $file->save();

    $manager = $this->container->get('entity_type.manager');
    $attachments = $manager->getStorage('application_attachment');
    $expires = $this->container->get('datetime.time')->getRequestTime() + 60;
    $reservation = $attachments->create([
      'field_application' => 1,
      'field_field_id' => 'comment_attachment',
      'field_file' => $file->id(),
      'field_claim_expires' => $expires,
      'field_upload_status' => 'uploaded',
      'field_scan_status' => 'clean',
      'field_analysis_metadata' => json_encode([
        'context' => 'legacy_application_comment',
        'applicationUuid' => self::APPLICATION_UUID,
      ], JSON_THROW_ON_ERROR),
      'uid' => $uid,
    ]);
    $reservation->save();
    // Saving the file field adds a usage that makes the file permanent.
    $file->setTemporary();
    $file->save();

    $this->container->set('beantragt_application.attachment_scanner', new AttachmentScanService());
    $controller = CommentApiController::create($this->container);
    $request = Request::create('/api/comments/1', 'POST', content: json_encode([
      'body' => 'Reply with an attachment',
      'attachment_ids' => [(int) $file->id()],
    ], JSON_THROW_ON_ERROR));

    $files = $manager->getStorage('file');
    $this->assertTrue($files->loadUnchanged($file->id())->isTemporary());
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('application_comment', 'application_comment_unavailable');
    try {
      $failed = $controller->add('1', $request);
      $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $failed->getStatusCode(), (string) $failed->getContent());
    }
    finally {
      $schema->renameTable('application_comment_unavailable', 'application_comment');
    }

    $this->assertTrue($files->loadUnchanged($file->id())->isTemporary());
    $claim = $attachments->loadUnchanged($reservation->id());
    $this->assertSame('uploaded', $claim->get('field_upload_status')->value);
    $this->assertSame($expires, (int) $claim->get('field_claim_expires')->value);

    $retry = $controller->add('1', clone $request);
    $this->assertSame(Response::HTTP_CREATED, $retry->getStatusCode(), (string) $retry->getContent());
    $reply = json_decode((string) $retry->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
    $this->assertSame($author_role, $reply['authorRole']);
    $comment = $manager->getStorage('application_comment')->load($reply['id']);
    $this->assertSame((int) $file->id(), (int) $comment->get('field_attachments')->target_id);
    $this->assertTrue($files->loadUnchanged($file->id())->isPermanent());
    $this->assertSame('claimed', $attachments->loadUnchanged($reservation->id())->get('field_upload_status')->value);
  }

  /**
   * Provides the author roles accepted by the reply endpoint.
   */
  public static function replyRoles(): array {
    return [
      'citizen' => ['citizen'],
      'staff' => ['staff'],
    ];
  }

  /**
   * Stores the application and its revision for the test comments.
   */
  private function insertApplication(int $uid): void {
    $database = $this->container->get('database');
    $database->insert('application')->fields([
      'id' => 1,
      'revision_id' => 1,
      'uuid' => self::APPLICATION_UUID,
      'uid' => $uid,
      'status' => 1,
    ])->execute();
    $database->insert('application_revision')->fields([
      'id' => 1,
      'revision_id' => 1,
      'uid' => $uid,
      'status' => 1,
    ])->execute();
  }

}
