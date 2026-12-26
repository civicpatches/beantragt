<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_group\Kernel;

use Drupal\beantragt_group\Commands\JurisdictionFontCommands;
use Drupal\beantragt_group\Service\BrandingFontValidator;
use Drupal\beantragt_group\Service\JurisdictionFontStorage;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\group\Entity\GroupInterface;
use Drupal\Tests\group\Kernel\GroupKernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Exercises jurisdiction branding through real storage, routing and access.
 */
#[Group('beantragt_group')]
#[RunTestsInSeparateProcesses]
final class JurisdictionBrandingKernelTest extends GroupKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'basic_auth', 'datetime', 'file', 'jsonapi', 'json_form_widget', 'page_cache', 'serialization',
    'beantragt_roles_api', 'beantragt_schema', 'beantragt_workflow_status',
    'beantragt_application', 'beantragt_group',
  ];

  /**
   * The published test jurisdiction.
   */
  private GroupInterface $jurisdiction;

  /**
   * The shared font storage service.
   */
  private JurisdictionFontStorage $fonts;

  /**
   * Native temporary directory for the private volume and file fixtures.
   */
  private string $privateDirectory;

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
  protected function setUp(): void {
    parent::setUp();
    $this->privateDirectory = sys_get_temp_dir() . '/jurisdiction-branding-' . $this->getDatabasePrefix();
    self::assertTrue(mkdir($this->privateDirectory, 0700));
    $this->setSetting('file_private_path', $this->privateDirectory);
    $this->container->get('stream_wrapper_manager')->register();
    $this->installConfig(['user', 'beantragt_group']);
    $this->installEntitySchema('workflow_status');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->container->get('module_handler')->loadInclude('beantragt_group', 'install');
    _beantragt_group_ensure_slug_field($this->container->get('entity_type.manager'));
    if (Role::load('department_admin') === NULL) {
      $this->createRole([], 'department_admin');
    }
    $this->jurisdiction = $this->createGroup(['type' => 'jur', 'field_slug' => 'branding-fixture', 'status' => 1]);
    $this->fonts = $this->container->get('beantragt_group.jurisdiction_font_storage');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->privateDirectory)) {
      $this->container->get('file_system')->deleteRecursive($this->privateDirectory);
    }
    parent::tearDown();
  }

  /**
   * Serves only assigned assets of a published jurisdiction with safe headers.
   */
  public function testPublicConfigAndFontDelivery(): void {
    $bytes = 'wOF2fixture';
    $hash = hash('sha256', $bytes);
    $group = $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $bytes, 'heading', 'Test Serif', 400, 'italic');
    $favicon = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1A\n");
    $this->container->get('beantragt_group.jurisdiction_config')->mergeSection($group, 'theme', ['faviconDataUrl' => $favicon]);
    $url = '/api/v1/jurisdictions/branding-fixture/fonts/' . $hash . '.woff2';

    $config = $this->handle(Request::create('/api/v1/jurisdictions/branding-fixture/config'));
    self::assertSame(200, $config->getStatusCode(), (string) $config->getContent());
    $theme = self::json($config)['data']['theme'];
    self::assertSame($favicon, $theme['faviconDataUrl']);
    self::assertSame([
      'heading' => ['family' => 'Test Serif', 'faces' => [['weight' => 400, 'style' => 'italic', 'url' => $url]]],
    ], $theme['fonts']);

    $response = $this->handle(Request::create($url, server: ['HTTP_ORIGIN' => 'https://other.example']));
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame($bytes, $response->getContent());
    self::assertSame('font/woff2', $response->headers->get('Content-Type'));
    self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    foreach (['public', 'max-age', 'immutable'] as $directive) {
      self::assertTrue($response->headers->hasCacheControlDirective($directive));
    }
    self::assertSame('31536000', (string) $response->headers->getCacheControlDirective('max-age'));
    self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));

    $head = $this->handle(Request::create($url, 'HEAD'));
    self::assertSame(200, $head->getStatusCode());
    self::assertSame('font/woff2', $head->headers->get('Content-Type'));
    self::assertSame('', $head->getContent());

    $other = $this->createGroup(['type' => 'jur', 'field_slug' => 'other-fixture', 'status' => 1]);
    $foreignUri = $this->uri($other, $hash);
    self::assertTrue(mkdir(dirname($foreignUri), 0770, TRUE));
    self::assertSame(strlen($bytes), file_put_contents($foreignUri, $bytes));
    foreach ([
      str_replace('branding-fixture', 'missing-fixture', $url),
      str_replace('branding-fixture', 'other-fixture', $url),
      str_replace($hash, hash('sha256', 'wOF2different'), $url),
      str_replace($hash, 'bad.hash', $url),
    ] as $missingUrl) {
      $this->assertNotFound($missingUrl);
    }

    $group->set('status', 0)->save();
    $this->assertNotFound($url);
    self::assertFileExists($this->uri($group, $hash));
    $directUrl = '/system/files/jurisdiction-fonts/' . $group->uuid() . '/' . $hash . '.woff2';
    self::assertSame(403, $this->handle(Request::create($directUrl))->getStatusCode());
  }

  /**
   * Retains shared files and cleans replaced or removed files after commit.
   */
  public function testReplacementRemovalAndRollback(): void {
    $old = 'wOF2shared';
    $new = 'wOF2replacement';
    $oldUri = $this->uri($this->jurisdiction, hash('sha256', $old));
    $newUri = $this->uri($this->jurisdiction, hash('sha256', $new));
    $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $old, 'heading', 'Test Serif', 400, 'normal');
    $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $old, 'body', 'Test Sans', 400, 'normal');

    $transaction = $this->container->get('database')->startTransaction();
    $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $new, 'heading', 'Test Serif', 400, 'normal');
    self::assertFileExists($oldUri);
    self::assertFileExists($newUri);
    $transaction->rollBack();
    unset($transaction);
    self::assertFileExists($oldUri);
    self::assertFileDoesNotExist($newUri);

    $group = $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $new, 'heading', 'Test Serif', 400, 'normal');
    self::assertFileExists($oldUri);
    self::assertFileExists($newUri);
    $admin = $this->createUser();
    assert($admin instanceof UserInterface);
    $admin->addRole('department_admin')->save();
    $group->addMember($admin, ['group_roles' => ['jur-admin']]);

    $assignments = $this->fonts->assignments($group);
    unset($assignments['body']);
    $favicon = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
    $patch = Request::create($this->adminPath(), 'PATCH', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
      'data' => ['fonts' => $assignments, 'faviconDataUrl' => $favicon],
    ], JSON_THROW_ON_ERROR));
    $response = $this->handle($patch, $admin);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame($favicon, self::json($response)['data']['faviconDataUrl']);
    self::assertFileDoesNotExist($oldUri);
    self::assertFileExists($newUri);

    $final = 'wOF2sole replacement';
    $finalUri = $this->uri($this->jurisdiction, hash('sha256', $final));
    $group = $this->fonts->assign($group, 'fixture.woff2', $final, 'heading', 'Test Serif', 400, 'normal');
    self::assertFileDoesNotExist($newUri);
    self::assertFileExists($finalUri);
    $group->delete();
    self::assertFileDoesNotExist($finalUri);
    self::assertDirectoryDoesNotExist(dirname($finalUri));
  }

  /**
   * Historical revisions keep referenced bytes until the revision is deleted.
   */
  public function testRevisionReferencesArePreserved(): void {
    $old = 'wOF2previous revision';
    $new = 'wOF2current revision';
    $oldUri = $this->uri($this->jurisdiction, hash('sha256', $old));
    $newUri = $this->uri($this->jurisdiction, hash('sha256', $new));
    $group = $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $old, 'heading', 'Test Serif', 400, 'normal');
    $oldRevision = $group->getRevisionId();
    $group->setNewRevision(TRUE);
    $group->save();

    $group = $this->fonts->assign($group, 'fixture.woff2', $new, 'heading', 'Test Serif', 400, 'normal');
    self::assertFileExists($oldUri);
    self::assertFileExists($newUri);
    $this->assertNotFound('/api/v1/jurisdictions/branding-fixture/fonts/' . hash('sha256', $old) . '.woff2');

    $this->container->get('entity_type.manager')->getStorage('group')->deleteRevision($oldRevision);
    self::assertFileDoesNotExist($oldUri);
    self::assertFileExists($newUri);
    $group->delete();
    self::assertFileDoesNotExist($newUri);
  }

  /**
   * Direct configuration writes need a file in the same jurisdiction.
   */
  public function testDirectConfigCannotReferenceForeignFont(): void {
    $other = $this->createGroup(['type' => 'jur', 'field_slug' => 'other-fixture']);
    $other = $this->fonts->assign($other, 'fixture.woff2', 'wOF2other', 'heading', 'Test Serif', 400, 'normal');
    $theme = ['fonts' => $this->fonts->assignments($other)];
    $this->jurisdiction->set('field_jur_config', json_encode(['theme' => $theme], JSON_THROW_ON_ERROR));

    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('A jurisdiction font referenced by this configuration is missing or invalid.');
    $this->jurisdiction->save();
  }

  /**
   * Restored groups can keep missing references but cannot add new ones.
   */
  public function testMissingFontDoesNotBlockGeneralPatch(): void {
    $bytes = 'wOF2restored';
    $hash = hash('sha256', $bytes);
    $group = $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $bytes, 'body', 'Test Sans', 400, 'normal');
    $uri = $this->uri($group, $hash);
    self::assertTrue(unlink($uri));

    $admin = $this->createUser();
    assert($admin instanceof UserInterface);
    $admin->addRole('department_admin')->save();
    $group->addMember($admin, ['group_roles' => ['jur-admin']]);
    $id = $group->id();
    $response = $this->handle(Request::create(
      "/api/admin/jurisdictions/$id/settings/general",
      'PATCH',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: '{"data":{"platformName":"Restored jurisdiction"}}',
    ), $admin);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame('Restored jurisdiction', self::json($response)['data']['platformName']);

    $group = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($id);
    self::assertSame([$hash], $this->fonts->hashes($group));
    $fonts = $this->fonts->assignments($group);
    $fonts['body']['faces'][] = ['hash' => str_repeat('a', 64), 'weight' => 700, 'style' => 'normal'];
    $group->set('field_jur_config', json_encode(['theme' => ['fonts' => $fonts]], JSON_THROW_ON_ERROR));
    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('A jurisdiction font referenced by this configuration is missing or invalid.');
    $group->save();
  }

  /**
   * Restoring the private file makes it available immediately after a miss.
   */
  public function testMissingFontIsNotCached(): void {
    $this->setSetting('cache_ttl_4xx', 3600);
    $bytes = 'wOF2restored';
    $hash = hash('sha256', $bytes);
    $group = $this->fonts->assign($this->jurisdiction, 'fixture.woff2', $bytes, 'body', 'Test Sans', 400, 'normal');
    $uri = $this->uri($group, $hash);
    $url = '/api/v1/jurisdictions/branding-fixture/fonts/' . $hash . '.woff2';
    self::assertTrue(unlink($uri));

    $missing = $this->handle(Request::create($url));
    self::assertSame(404, $missing->getStatusCode());
    self::assertNotInstanceOf(CacheableResponseInterface::class, $missing);
    self::assertTrue($missing->headers->hasCacheControlDirective('private'));
    self::assertTrue($missing->headers->hasCacheControlDirective('no-store'));
    self::assertSame([
      'error' => ['code' => 'jurisdiction.not_found', 'message' => 'Jurisdiction not found.'],
      'meta' => ['apiVersion' => '1.0'],
    ], self::json($missing));

    self::assertSame(strlen($bytes), file_put_contents($uri, $bytes));
    $restored = $this->handle(Request::create($url));
    self::assertSame(200, $restored->getStatusCode());
    self::assertSame($bytes, $restored->getContent());
  }

  /**
   * The multipart endpoint uses the same scoped role and CSRF as Branding.
   */
  public function testUploadUsesBrandingAccessAndPersistsOneFace(): void {
    $admin = $this->createUser();
    assert($admin instanceof UserInterface);
    $admin->addRole('department_admin')->save();
    $other = $this->createGroup(['type' => 'jur', 'field_slug' => 'other-fixture']);
    $other->addMember($admin, ['group_roles' => ['jur-admin']]);

    $bytes = 'wOF2authorized';
    $path = $this->privateDirectory . '/upload.woff2';
    file_put_contents($path, $bytes);
    $makeRequest = fn(array $files, array $fields = []): Request => Request::create($this->adminPath() . '/fonts', 'POST', $fields + [
      'role' => 'body',
      'family' => 'Test Sans',
      'weight' => '400',
      'style' => 'normal',
    ], files: $files, server: ['CONTENT_TYPE' => 'multipart/form-data']);
    $file = new UploadedFile($path, "<Original>\u{202E}.woff2", 'font/woff2', UPLOAD_ERR_OK, TRUE);

    $provider = $this->container->get('router.route_provider');
    $route = $provider->getRouteByName('beantragt_group.jurisdiction_font_upload');
    $branding = $provider->getRouteByName('beantragt_group.jurisdiction_settings_patch');
    self::assertSame($branding->getRequirement('_custom_access'), $route->getRequirement('_custom_access'));
    self::assertSame('branding', $route->getDefault('section'));
    self::assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
    self::assertSame(['cookie'], $route->getOption('_auth'));
    self::assertSame(403, $this->handle($makeRequest(['file' => $file]))->getStatusCode());
    self::assertSame(403, $this->handle($makeRequest(['file' => $file]), $admin)->getStatusCode());
    $this->jurisdiction->addMember($admin, ['group_roles' => ['jur-admin']]);
    self::assertSame(403, $this->handle($makeRequest(['file' => $file]), $admin, csrf: FALSE)->getStatusCode());
    self::assertFileDoesNotExist($this->uri($this->jurisdiction, hash('sha256', $bytes)));

    $response = $this->handle($makeRequest(['file' => [$file, $file]]), $admin);
    self::assertSame(400, $response->getStatusCode());
    self::assertSame('errors.admin.branding.fonts.singleFileRequired', self::json($response)['error']['code']);
    self::assertSame('fonts.body.faces', self::json($response)['error']['field']);
    $response = $this->handle($makeRequest(['file' => $file], ['family' => 'Invalid!']), $admin);
    self::assertSame(400, $response->getStatusCode());
    self::assertSame('errors.admin.branding.fonts.invalidFamily', self::json($response)['error']['code']);
    self::assertSame('fonts.body.family', self::json($response)['error']['field']);
    foreach ([
      ['upload.ttf', $bytes, 'invalidType', 400],
      ['upload.woff2', 'wOFFfixture', 'invalidHeader', 400],
      ['upload.woff2', str_pad($bytes, BrandingFontValidator::MAX_BYTES + 1), 'tooLarge', 413],
    ] as [$filename, $contents, $reason, $status]) {
      file_put_contents($path, $contents);
      $invalidFile = new UploadedFile($path, $filename, 'font/woff2', UPLOAD_ERR_OK, TRUE);
      $response = $this->handle($makeRequest(['file' => $invalidFile]), $admin);
      self::assertSame($status, $response->getStatusCode());
      self::assertSame('errors.admin.branding.fonts.' . $reason, self::json($response)['error']['code']);
      self::assertSame('fonts.body.faces', self::json($response)['error']['field']);
    }
    file_put_contents($path, $bytes);
    $response = $this->handle($makeRequest(['file' => $file]), $admin);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $hash = hash('sha256', $bytes);
    $face = self::json($response)['data']['fonts']['body']['faces'][0];
    self::assertSame($hash, $face['hash']);
    self::assertSame('Original.woff2', $face['originalName']);
    self::assertSame(strlen($bytes), $face['size']);
    self::assertFileExists($this->uri($this->jurisdiction, $hash));

    $response = $this->handle(Request::create($this->adminPath()), $admin);
    self::assertSame(200, $response->getStatusCode());
    self::assertSame($face, self::json($response)['data']['fonts']['body']['faces'][0]);

    $aliasFile = new UploadedFile($path, 'Alias.woff2', 'font/woff2', UPLOAD_ERR_OK, TRUE);
    $response = $this->handle($makeRequest(['file' => $aliasFile], ['weight' => '700']), $admin);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $alias = self::json($response)['data']['fonts']['body']['faces'][1];
    self::assertSame($hash, $alias['hash']);
    self::assertSame('Alias.woff2', $alias['originalName']);

    $updated = [
      'family' => 'Renamed Sans',
      'faces' => [$face, array_replace($alias, ['weight' => 800, 'originalName' => 'spoofed.woff2', 'size' => 999])],
    ];
    $response = $this->patchBranding($admin, ['fonts' => ['body' => $updated]]);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $alias['weight'] = 800;
    self::assertSame([$face, $alias], self::json($response)['data']['fonts']['body']['faces']);
    $group = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($this->jurisdiction->id());
    self::assertSame([$face, $alias], $this->fonts->assignments($group)['body']['faces']);
  }

  /**
   * Keeps older fonts editable and returns paths for branding validation.
   */
  public function testLegacyMetadataAndValidationFields(): void {
    $bytes = 'wOF2legacy';
    $hash = hash('sha256', $bytes);
    $group = $this->fonts->assign($this->jurisdiction, 'legacy.woff2', $bytes, 'heading', 'Test Serif', 400, 'normal');
    $face = ['hash' => $hash, 'weight' => 400, 'style' => 'normal'];
    $assignment = ['family' => 'Test Serif', 'faces' => [$face]];
    $config = $this->container->get('beantragt_group.jurisdiction_config');
    $config->mergeSection($group, 'theme', ['fonts' => ['heading' => $assignment]]);
    $admin = $this->createUser();
    assert($admin instanceof UserInterface);
    $admin->addRole('department_admin')->save();
    $group->addMember($admin, ['group_roles' => ['jur-admin']]);

    $response = $this->handle(Request::create($this->adminPath()), $admin);
    self::assertSame(200, $response->getStatusCode());
    $expectedFace = $face + ['originalName' => "$hash.woff2", 'size' => strlen($bytes)];
    self::assertSame($expectedFace, self::json($response)['data']['fonts']['heading']['faces'][0]);
    $response = $this->patchBranding($admin, ['fonts' => ['heading' => $assignment]]);
    self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame($expectedFace, self::json($response)['data']['fonts']['heading']['faces'][0]);

    $group = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($group->id());
    $changedSize = ['faces' => [array_replace($expectedFace, ['size' => 999])]] + $assignment;
    $config->mergeSection($group, 'theme', ['fonts' => ['heading' => $changedSize]]);
    $response = $this->handle(Request::create($this->adminPath()), $admin);
    self::assertSame(200, $response->getStatusCode());
    self::assertSame($expectedFace, self::json($response)['data']['fonts']['heading']['faces'][0]);

    $unknownFace = ['hash' => str_repeat('0', 64), 'weight' => 700] + $face;
    $cases = [
      [
        ['fonts' => ['heading' => ['family' => 'Invalid!'] + $assignment]],
        'fonts.invalidFamily',
        'fonts.heading.family',
      ],
      [
        ['fonts' => ['heading' => ['faces' => [$face, $face]] + $assignment]],
        'fonts.duplicateFace',
        'fonts.heading.faces.1',
      ],
      [
        ['fonts' => ['heading' => ['faces' => [$face, $unknownFace]] + $assignment]],
        'fonts.unknownHash',
        'fonts.heading.faces.1',
      ],
      [['faviconDataUrl' => 'data:image/png;base64,invalid'], 'invalidFavicon', 'faviconDataUrl'],
    ];
    foreach ($cases as [$payload, $code, $field]) {
      $response = $this->patchBranding($admin, $payload);
      self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
      $error = self::json($response)['error'];
      self::assertSame('errors.admin.branding.' . $code, $error['code']);
      self::assertSame($field, $error['field']);
    }
  }

  /**
   * Drush validates the same bytes and assigns fonts to draft jurisdictions.
   */
  public function testDrushSeedUsesFontService(): void {
    $this->jurisdiction->set('status', 0)->save();
    $commands = new JurisdictionFontCommands($this->fonts, $this->container->get('entity_type.manager'));
    $lastLog = '';
    $logger = $this->createMock(DrushLoggerManager::class);
    $logger->method('error')->willReturnCallback(static function ($message) use (&$lastLog): void {
      $lastLog = (string) $message;
    });
    $commands->setLogger($logger);
    $path = $this->privateDirectory . '/seed.woff2';
    file_put_contents($path, 'wOFFfixture');
    self::assertSame(1, $commands->assign('branding-fixture', 'body', 'Test Sans', '400', 'normal', $path));
    self::assertSame('errors.admin.branding.fonts.invalidHeader', $lastLog);
    file_put_contents($path, 'wOF2seed');
    self::assertSame(1, $commands->assign('branding-fixture', 'body', 'Test Sans', '401', 'normal', $path));
    self::assertSame(1, $commands->assign('missing-fixture', 'body', 'Test Sans', '400', 'normal', $path));
    self::assertSame(0, $commands->assign('branding-fixture', 'body', 'Test Sans', '400', 'normal', $path), $lastLog);
    $hash = hash('sha256', 'wOF2seed');
    self::assertFileExists($this->uri($this->jurisdiction, $hash));
    $group = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($this->jurisdiction->id());
    self::assertSame([$hash], $this->fonts->hashes($group));
    $this->assertNotFound('/api/v1/jurisdictions/branding-fixture/fonts/' . $hash . '.woff2');
  }

  /**
   * Checks that rejected font requests use the same v1 error envelope.
   */
  private function assertNotFound(string $url): void {
    $response = $this->handle(Request::create($url));
    self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    self::assertSame('jurisdiction.not_found', self::json($response)['error']['code']);
  }

  /**
   * Returns the admin Branding section path.
   */
  private function adminPath(): string {
    return '/api/admin/jurisdictions/' . $this->jurisdiction->id() . '/settings/branding';
  }

  /**
   * Sends a JSON Branding PATCH as a jurisdiction admin.
   */
  private function patchBranding(UserInterface $admin, array $data): Response {
    return $this->handle(Request::create(
      $this->adminPath(),
      'PATCH',
      server: ['CONTENT_TYPE' => 'application/json'],
      content: json_encode(['data' => $data], JSON_THROW_ON_ERROR),
    ), $admin);
  }

  /**
   * Computes the private fixture URI.
   */
  private function uri(GroupInterface $group, string $hash): string {
    return JurisdictionFontStorage::DIRECTORY . '/' . $group->uuid() . '/' . $hash . '.woff2';
  }

  /**
   * Routes a request with an optional real account and mock cookie session.
   */
  private function handle(Request $request, ?UserInterface $account = NULL, bool $csrf = TRUE): Response {
    $request->headers->set('Accept', 'application/json');
    if ($account !== NULL) {
      $session = new Session(new MockArraySessionStorage());
      $session->set('uid', $account->id());
      $request->setSession($session);
      $options = $this->container->get('session_configuration')->getOptions($request);
      $request->cookies->set($options['name'], $session->getId());
      if ($csrf) {
        $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
      }
    }
    while ($this->container->get('request_stack')->getCurrentRequest()) {
      $this->container->get('request_stack')->pop();
    }
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    // Error subrequests can replace the router's context in this shared kernel.
    $this->container->get('router')->getContext()->fromRequest($request);
    $this->container->get('router.route_provider')->reset();
    // DrupalKernel prepares the response after the inner kernel has run.
    return $this->container->get('http_kernel')->handle($request)->prepare($request);
  }

  /**
   * Decodes a JSON response.
   */
  private static function json(Response $response): array {
    return json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
  }

}
