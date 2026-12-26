<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_application\Kernel;

use Drupal\beantragt_application\Controller\ApplicationAttachmentApiController;
use Drupal\beantragt_application\Entity\ApplicationAttachmentInterface;
use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Service\ProtectedAccessLog;
use Drupal\beantragt_comment\Entity\ApplicationComment;
use Drupal\beantragt_notification\Service\NotificationMailer;
use Drupal\beantragt_private_files\Paths;
use Drupal\Core\File\FileExists;
use Drupal\file\FileInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exercises message visibility and the attachment routes together.
 */
#[CoversClass(ApplicationAttachmentApiController::class)]
#[Group('beantragt_application')]
#[RunTestsInSeparateProcesses]
final class MessageAttachmentContextKernelTest extends StaffApiKernelTestBase {

  use StaffMessageFilesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'jsonapi',
    'language',
    'serialization',
    'beantragt_workflow',
    'beantragt_notification',
    'beantragt_comment',
  ];

  private const STAFF_PERMISSIONS = [
    'view published application entities',
    'view protected application data',
    'view application_comment entities',
  ];

  /**
   * The case discussed in both public messages and internal notes.
   */
  private ApplicationInterface $application;

  /**
   * The admin attachment list path for the case.
   */
  private string $adminPath;

  /**
   * The legacy comment list path for the case.
   */
  private string $commentPath;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('application_comment');
    $this->installSchema('beantragt_application', [ProtectedAccessLog::TABLE]);
    $this->prepareMessageFiles();
    $this->container->set('beantragt_notification.mailer', $this->createMock(NotificationMailer::class));
    [$this->application] = $this->createWorkflowCase(message_field: ['id' => 'comment_attachment', 'type' => 'file']);
    $this->adminPath = '/api/admin/applications/' . $this->application->id() . '/attachments';
    $this->commentPath = '/api/comments/' . $this->application->uuid();
  }

  /**
   * Admin routes expose only files belonging to sent, published messages.
   */
  public function testOnlySentAttachmentsHaveContext(): void {
    $staff = $this->createStaffAccount(permissions: self::STAFF_PERMISSIONS);
    [$file, $attachment] = $this->createMessageFile('nachweis.pdf');
    $download = $this->adminPath . '/' . $attachment->uuid() . '/download';

    $this->assertSame([], $this->listRows($this->adminPath, $staff));
    $this->assertSame(403, $this->read($download, $staff)->getStatusCode());
    $note = $this->createMessage($file, 'internal', $staff);
    $rows = $this->listRows($this->adminPath, $staff);
    $this->assertCount(1, $rows);
    $this->assertSame($file->uuid(), $rows[0]['fileId']);
    $this->assertSame((string) $note->id(), $rows[0]['comment']['id']);
    $this->assertSame('internal', $rows[0]['comment']['visibility']);
    $this->assertArrayNotHasKey('body', $rows[0]['comment']);
    $this->assertPdf($this->read($download, $staff));

    $note->setUnpublished()->save();
    $this->assertSame([], $this->listRows($this->adminPath, $staff));
    $this->assertSame(403, $this->read($download, $staff)->getStatusCode());
    $note->delete();
    $this->assertSame([], $this->listRows($this->adminPath, $staff));
  }

  /**
   * Form uploads may use the same field ID as message upload reservations.
   */
  public function testFormAttachmentWithCommentAttachmentFieldId(): void {
    $staff = $this->createStaffAccount(permissions: [...self::STAFF_PERMISSIONS, 'view application_attachment entities']);
    [, $attachment] = $this->createMessageFile('form-proof.pdf', 'private://application_attachments/forms', reservation: FALSE);
    $rows = $this->listRows($this->adminPath, $staff);
    $this->assertSame([$attachment->uuid()], array_column($rows, 'id'));
    $this->assertArrayNotHasKey('comment', $rows[0]);
    $this->assertPdf($this->read($this->adminPath . '/' . $attachment->uuid() . '/download', $staff));
    $this->assertSame(403, $this->read('/system/files/application_attachments/forms/form-proof.pdf', $staff)->getStatusCode());
  }

  /**
   * Internal notes and attachments require staff scope and case view.
   */
  public function testInternalNoteAndFileVisibility(): void {
    $owner = $this->createUser(['view own application entities', 'view application_comment entities']);
    $this->application->setOwnerId((int) $owner->id())->save();
    $staff = $this->createStaffAccount(permissions: self::STAFF_PERMISSIONS);
    $staff_without_case = $this->createStaffAccount(permissions: [
      'view application_comment entities',
      'view protected application data',
      'administer application_comment entities',
    ]);
    $staff_without_comments = $this->createStaffAccount(permissions: [
      'view published application entities',
      'view protected application data',
      'view application_attachment entities',
    ]);
    $catalogue_directory = 'application_attachments/catalogue/' . $this->application->uuid() . '/internal';
    [$internal_file, $internal_attachment] = $this->createMessageFile('interne-notiz.pdf', 'private://' . $catalogue_directory, reservation: FALSE);
    $internal_attachment->set('field_field_id', 'catalogue_pdf')->save();
    [$public_file, $public_attachment] = $this->createMessageFile('rueckfrage.pdf');
    $internal = $this->createMessage($internal_file, 'internal', $staff);
    $public = $this->createMessage($public_file, 'public', $staff);

    $private = '/system/files/application_comments/' . $this->application->id() . '/';
    $private_internal = '/system/files/' . $catalogue_directory . '/' . $internal_file->getFilename();
    $internal_download = $this->commentPath . '/attachments/' . $internal_file->uuid() . '/download';
    $admin_internal = $this->adminPath . '/' . $internal_attachment->uuid();
    $admin_public = $this->adminPath . '/' . $public_attachment->uuid();
    $this->assertFalse($this->application->access('view', $staff_without_case));
    $this->assertTrue($this->application->access('view', $staff_without_comments));
    $this->assertTrue($internal_attachment->access('view', $staff_without_comments));

    foreach ([$owner, $staff_without_case] as $account) {
      $this->assertFalse($internal->access('view', $account));
      $this->assertSame(403, $this->read($private_internal, $account)->getStatusCode());
      $this->assertSame(404, $this->read($internal_download, $account)->getStatusCode());
      $this->assertSame([(int) $public->id()], array_column($this->listRows($this->commentPath, $account), 'id'));
      $this->assertSame(403, $this->read($this->adminPath, $account)->getStatusCode());
      $this->assertSame(403, $this->read($admin_internal . '/download', $account)->getStatusCode());
    }

    $this->assertSame([], $this->listRows($this->adminPath, $staff_without_comments));
    $this->assertSame(403, $this->read($private_internal, $staff_without_comments)->getStatusCode());
    foreach ([$admin_internal, $admin_public] as $path) {
      $this->assertSame(403, $this->read($path . '/download', $staff_without_comments)->getStatusCode());
      $this->assertSame(403, $this->read($path . '/derivative', $staff_without_comments)->getStatusCode());
    }

    $this->assertTrue($public->access('view', $owner));
    $public_rows = $this->listRows($this->commentPath, $owner);
    $this->assertSame($public_file->uuid(), $public_rows[0]['attachments'][0]['id']);
    $this->assertPdf($this->read($public_rows[0]['attachments'][0]['url'], $owner));
    $this->assertSame(403, $this->read($private . $public_file->getFilename(), $owner)->getStatusCode());

    $this->assertTrue($internal->access('view', $staff));
    $this->assertSame(403, $this->read($private_internal, $staff)->getStatusCode());
    $this->assertPdf($this->read($internal_download, $staff));
    $this->assertEqualsCanonicalizing(
      [$internal_file->uuid(), $public_file->uuid()],
      array_column($this->listRows($this->adminPath, $staff), 'fileId'),
    );
    $this->assertPdf($this->read($admin_internal . '/download', $staff));
    $this->assertPdf($this->read($admin_public . '/download', $staff));
  }

  /**
   * The generic file route refuses orphaned files in every protected root.
   */
  public function testGenericPrivateRouteDeniesEveryProtectedRoot(): void {
    $administrator = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $administrator);
    $store = $this->container->get('beantragt_private_files.store');
    foreach (Paths::ROOTS as $root) {
      $path = $root . '/orphan.pdf';
      $store->writeUnmanaged(self::MESSAGE_PDF, 'private://' . $path)->commit();
      $response = $this->read('/system/files/' . $path, $administrator);
      $this->assertSame(403, $response->getStatusCode(), $path);
      $this->assertStringNotContainsString(self::MESSAGE_PDF, (string) $response->getContent());
    }
  }

  /**
   * Generic JSON:API cannot upload or attach files even with entity access.
   */
  #[DataProvider('jsonApiResourceModes')]
  public function testJsonApiCannotWriteCaseFiles(bool $expose_core_routes): void {
    $this->container->get('config.factory')->getEditable('jsonapi.settings')
      ->set('read_only', FALSE)->save();
    if ($expose_core_routes) {
      // The product removes these routes. Expose them inside this fixture
      // only, to exercise the separate write guards in core's real routing,
      // authentication and JSON:API controllers.
      $subscriber = $this->container->get('beantragt_schema.jsonapi_resource_type_subscriber');
      $this->container->get('event_dispatcher')->removeSubscriber($subscriber);
      $this->container->get('cache.jsonapi_resource_types')->deleteAll();
    }
    $this->container->get('router.builder')->rebuild();
    $administrator = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $administrator);
    $permissions = ['administer application_attachment entities', 'administer application_comment entities'];
    if (Role::load('service_account') === NULL) {
      $this->createRole($permissions, 'service_account');
    }
    $service = $this->createUser($permissions, 'file-write-service');
    $service->addRole('service_account')->save();
    [$file, $attachment] = $this->createMessageFile('existing.pdf');
    $comment = $this->createMessage($file, 'public', $administrator);
    $other = $this->container->get('beantragt_private_files.store')->write(self::MESSAGE_PDF, 'private://application_attachments/unrelated.pdf', FileExists::Error);
    $reference = ['type' => 'file--file', 'id' => $other->uuid()];
    $file_storage = $this->entityTypeManager()->getStorage('file');
    $file_count = $file_storage->getQuery()->accessCheck(FALSE)->count()->execute();

    $actors = [$administrator, $service];
    $protected_fields = [
      [$attachment, 'field_file', $reference],
      [$attachment, 'field_guard_derivative', $reference],
      [$comment, 'field_attachments', [$reference]],
    ];
    foreach ($actors as $actor) {
      $actor->setPassword('synthetic-file-route-password')->save();
      foreach ($protected_fields as [$entity, $field, $relationship]) {
        $type = $entity->getEntityTypeId();
        $this->assertTrue($entity->access('update', $actor));
        $this->assertTrue($this->entityTypeManager()->getAccessControlHandler($type)->createAccess(account: $actor));
        $collection = '/jsonapi/' . $type . '/' . $type;
        $individual = $collection . '/' . $entity->uuid();
        foreach ([$collection, $individual] as $target) {
          $response = $this->jsonApiWrite($actor, 'POST', $target . '/' . $field);
          $expected = $expose_core_routes ? 403 : 404;
          $this->assertSame($expected, $response->getStatusCode(), $target . '/' . $field . ' as ' . $actor->id());
          if ($expose_core_routes) {
            $this->assertStringContainsString('Use the case attachment upload endpoint.', (string) $response->getContent());
          }
        }
        $document = [
          'type' => $type . '--' . $type,
          'relationships' => [$field => ['data' => $relationship]],
        ];
        $relationship_url = $individual . '/relationships/' . $field;
        $mutations = [
          ['POST', $collection, $document],
          ['PATCH', $individual, $document + ['id' => $entity->uuid()]],
          ['PATCH', $relationship_url, $relationship],
        ];
        if (array_is_list($relationship)) {
          $mutations[] = ['POST', $relationship_url, $relationship];
        }
        foreach ($mutations as [$method, $url, $data]) {
          $response = $this->jsonApiWrite($actor, $method, $url, ['data' => $data]);
          $this->assertSame($expose_core_routes ? 403 : 404, $response->getStatusCode(), $method . ' ' . $url . ' as ' . $actor->id());
        }
      }
      if (!$expose_core_routes) {
        continue;
      }
      // Core grants file entity updates to the owner. URI changes still fail.
      $other->setOwnerId((int) $actor->id())->save();
      $this->assertTrue($other->access('update', $actor));
      $response = $this->jsonApiWrite($actor, 'PATCH', '/jsonapi/file/file/' . $other->uuid(), [
        'data' => [
          'type' => 'file--file',
          'id' => $other->uuid(),
          'attributes' => ['uri' => 'private://application_attachments/redirected.pdf'],
        ],
      ]);
      $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
      $this->assertSame($other->getFileUri(), $file_storage->loadUnchanged($other->id())->getFileUri());
    }
    $this->assertSame($file_count, $file_storage->getQuery()->accessCheck(FALSE)->count()->execute());
    $attachment_storage = $this->entityTypeManager()->getStorage('application_attachment');
    $reloaded = $attachment_storage->loadUnchanged($attachment->id());
    $this->assertSame((int) $file->id(), (int) $reloaded->get('field_file')->target_id);
    $this->assertTrue($reloaded->get('field_guard_derivative')->isEmpty());
    $reloaded_comment = $this->entityTypeManager()->getStorage('application_comment')->loadUnchanged($comment->id());
    $this->assertSame([(int) $file->id()], array_map('intval', array_column($reloaded_comment->get('field_attachments')->getValue(), 'target_id')));
  }

  /**
   * Exercises both the deployed route policy and the explicit write guards.
   */
  public static function jsonApiResourceModes(): iterable {
    yield 'deployed route policy' => [FALSE];
    yield 'core routes built in fixture' => [TRUE];
  }

  /**
   * Sends a JSON:API write or a raw upload using HTTP Basic authentication.
   */
  private function jsonApiWrite(UserInterface $actor, string $method, string $path, ?array $document = NULL): Response {
    $account_name = $actor->getAccountName();
    $password = 'synthetic-file-route-password';
    $request = Request::create($path, $method, server: [
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($account_name . ':' . $password),
      'PHP_AUTH_USER' => $account_name,
      'PHP_AUTH_PW' => $password,
      'CONTENT_TYPE' => $document === NULL ? 'application/octet-stream' : 'application/vnd.api+json',
      'HTTP_CONTENT_DISPOSITION' => 'file; filename="bypass-marker.pdf"',
    ], content: $document === NULL ? self::MESSAGE_PDF : json_encode($document, JSON_THROW_ON_ERROR));
    return $this->request($request, NULL);
  }

  /**
   * Creates a legacy comment file and the corresponding attachment record.
   *
   * @return array{\Drupal\file\FileInterface, \Drupal\beantragt_application\Entity\ApplicationAttachmentInterface}
   *   The file and its application attachment record.
   */
  private function createMessageFile(string $filename, ?string $directory = NULL, bool $reservation = TRUE): array {
    $directory ??= 'private://application_comments/' . $this->application->id();
    $file = $this->container->get('beantragt_private_files.store')->write(self::MESSAGE_PDF, $directory . '/' . $filename, FileExists::Error);
    $file->setPermanent();
    $file->save();
    $attachment = $this->entityTypeManager()->getStorage('application_attachment')->create([
      'field_application' => $this->application->id(),
      'field_field_id' => 'comment_attachment',
      'field_file' => $file->id(),
      'field_upload_status' => 'claimed',
      'field_mime_type' => 'application/pdf',
    ]);
    $this->assertInstanceOf(ApplicationAttachmentInterface::class, $attachment);
    if ($reservation) {
      $attachment->set('field_analysis_metadata', '{"context":"legacy_application_comment"}');
    }
    $attachment->save();
    return [$file, $attachment];
  }

  /**
   * Creates a sent comment referring to the file.
   */
  private function createMessage(FileInterface $file, string $visibility, UserInterface $author): ApplicationComment {
    $comment = ApplicationComment::create([
      'field_application' => $this->application->id(),
      'field_body' => 'Test message',
      'field_author_role' => 'staff',
      'field_visibility' => $visibility,
      'field_attachments' => [['target_id' => $file->id()]],
      'uid' => $author->id(),
      'status' => 1,
    ]);
    $comment->save();
    return $comment;
  }

  /**
   * Reads the route through the authenticated HTTP kernel.
   */
  private function read(string $path, UserInterface $account): Response {
    return $this->request(Request::create($path, server: ['HTTP_ACCEPT' => 'application/json']), $account);
  }

  /**
   * Extracts the rows from a successful list.
   */
  private function listRows(string $path, UserInterface $account): array {
    $response = $this->read($path, $account);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode($response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)['data'];
  }

  /**
   * Asserts that the expected file was served.
   */
  private function assertPdf(Response $response): void {
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(self::MESSAGE_PDF, $response->getContent());
  }

}
