<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_delivery\Unit\Gateway;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Entity\ApplicationAttachmentInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\file\FileInterface;
use Drupal\beantragt_application\Service\ApplicationDataProtectionService;
use Drupal\beantragt_delivery\Exception\IntegrationException;
use Drupal\beantragt_delivery\Gateway\FitConnectDeliveryGateway;
use Drupal\beantragt_private_files\PrivateFileException;
use Drupal\beantragt_private_files\PrivateFileStore;
use Drupal\beantragt_delivery\Service\DeliveryLogRepository;
use Drupal\beantragt_delivery\Service\FitConnectAccessTokenClient;
use Drupal\beantragt_delivery\Service\FitConnectJose;
use Drupal\beantragt_delivery\Service\FitConnectJweEncrypter;
use Drupal\beantragt_delivery\Service\FitConnectMetadataDocumentBuilder;
use Drupal\beantragt_delivery\Service\FitConnectSubmissionApiClient;
use Drupal\beantragt_delivery\Service\FitConnectSubmissionMetadataBuilder;
use Drupal\beantragt_delivery\Value\DeliveryEnvelope;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Php;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Database\StatementInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\RSAOAEP256;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer;

/**
 * Tests encrypted dispatch and crash-safe outbox guards without real HTTP.
 */
#[Group('beantragt_delivery')]
final class FitConnectDeliveryGatewayTest extends UnitTestCase {

  private const APPLICATION_UUID = '6f9719b8-b31e-4b3f-a972-5b18fdcfa0ce';
  private const SUBMISSION_ID = 'c7c83388-6eea-4186-bcdb-e5f9feaa9703';
  private const CASE_ID = 'febbf346-86c5-42bb-9e8b-6b11c4841f2f';
  private const ATTACHMENT_ID = '11d08429-f6e6-483e-85a5-cb09d31a7f12';
  private const ATTACHMENT_BYTES = "%PDF-1.7\nsynthetic-private-attachment\0\xff";
  private const DATA = '{"field":"private-test-value"}';

  /**
   * Runtime-only receiver key used to verify the gateway's encrypted bytes.
   */
  private static ?JWK $receiverKey = NULL;

  /**
   * The persisted application JSON, optionally protected at rest.
   */
  private string $storedData = self::DATA;

  /**
   * Saved environment, never printed.
   *
   * @var array<string, string|false>
   */
  private array $environment = [];

  /**
   * Mutable database row used by the real repository.
   *
   * @var array<string, mixed>
   */
  private array $row = [];

  /**
   * Requests observed by the offline HTTP handler.
   *
   * @var list<\Psr\Http\Message\RequestInterface>
   */
  private array $requests = [];

  /**
   * Outbox phases observed when requests actually execute.
   *
   * @var list<string>
   */
  private array $requestPhases = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'CLIENT_ID', 'CLIENT_SECRET', 'DESTINATION_ID', 'SERVICE_URN', 'ARS',
      'SCHEMA_URI', 'ENVIRONMENT', 'TOKEN_URL', 'SUBMISSION_API_BASE',
    ] as $suffix) {
      $name = 'FIT_CONNECT_' . $suffix;
      $this->environment[$name] = getenv($name);
      putenv($name);
    }
    putenv('FIT_CONNECT_CLIENT_SECRET=synthetic-test-secret');
    $this->row = [
      'id' => 8,
      'application_id' => 10,
      'application_uuid' => self::APPLICATION_UUID,
      'adapter' => 'fit_connect',
      'legacy_eligible' => 1,
      'status' => DeliveryLogRepository::STATUS_PROCESSING,
      'metadata' => '{}',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->environment as $name => $value) {
      putenv($value === FALSE ? $name : $name . '=' . $value);
    }
    parent::tearDown();
  }

  /**
   * Missing configuration fails before application or network access.
   */
  public function testMissingConfigurationFailsClosed(): void {
    $result = $this->gateway([], [])->deliver($this->envelope(), 8);
    $this->assertSame('fit_connect.missing_configuration', $result->errorCode);
    $this->assertContains('client_id', $result->metadata['missing']);
    $this->assertContains('destination_id', $result->metadata['missing']);
    $this->assertSame([], $this->requests);
    $this->assertSafe($result->metadata);
  }

  /**
   * Production is blocked before even a token request.
   */
  public function testProductionGuard(): void {
    $config = $this->completeConfig();
    $config['submission_api_base'] = 'https://prod.fit-connect.fitko.net/submission-api';
    $result = $this->gateway([], $config)->deliver($this->envelope(), 8);
    $this->assertSame('fit_connect.test_only', $result->errorCode);
    $this->assertSame([], $this->requests);
  }

  /**
   * Delivery cannot bypass its durable outbox context.
   */
  public function testLogContextRequired(): void {
    $result = $this->gateway([])->deliver($this->envelope());
    $this->assertSame('fit_connect.log_context_required', $result->errorCode);
    $this->assertSame([], $this->requests);
  }

  /**
   * Inactive destinations and invalid keys never create a submission.
   */
  #[DataProvider('rejectedDestinationProvider')]
  public function testDestinationValidation(array $destination, ?array $key, string $error): void {
    $responses = [$this->tokenResponse(), $this->jsonResponse($destination)];
    if ($key !== NULL) {
      $responses[] = $this->jsonResponse($key);
    }
    $result = $this->gateway($responses)->deliver($this->envelope(), 8);
    $this->assertSame($error, $result->errorCode);
    foreach ($this->requests as $request) {
      $this->assertFalse($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/submissions'));
    }
    $this->assertSame('{}', $this->row['metadata']);
  }

  /**
   * Destination and key guard cases.
   */
  public static function rejectedDestinationProvider(): array {
    $destination = ['status' => 'active', 'metadataVersions' => ['2.1.0'], 'encryptionKid' => 'test-key'];
    $key = [
      'kty' => 'RSA',
      'alg' => 'RSA-OAEP-256',
      'key_ops' => ['wrapKey'],
      'kid' => 'test-key',
      'e' => 'AQAB',
      'n' => rtrim(strtr(base64_encode(str_repeat("\xff", 512)), '+/', '-_'), '='),
    ];
    return [
      'inactive' => [array_replace($destination, ['status' => 'inactive']), NULL, 'fit_connect.destination_inactive'],
      'version' => [
        array_replace($destination, ['metadataVersions' => ['2.0.0']]),
        NULL, 'fit_connect.metadata_version_unsupported',
      ],
      'algorithm' => [$destination, array_replace($key, ['alg' => 'RSA-OAEP']), 'fit_connect.invalid_encryption_key'],
      'operation' => [
        $destination, array_replace($key, ['key_ops' => ['verify']]),
        'fit_connect.invalid_encryption_key',
      ],
      'size' => [$destination, array_replace($key, ['n' => 'AQAB']), 'fit_connect.encryption_key_too_small'],
    ];
  }

  /**
   * A complete offline exchange encrypts payloads and checkpoints before PUT.
   */
  public function testEncryptedDispatchCheckpointsAndSafeResult(): void {
    $responses = [
      ...$this->preparationResponses(), $this->createdResponse(),
      $this->jsonResponse([]), $this->jsonResponse(['eventLog' => []]),
    ];
    $result = $this->gateway($responses)->deliver($this->envelope(), 8);
    $this->assertSame('accepted', $result->status, $result->errorCode);
    $this->assertSame(self::SUBMISSION_ID, $result->externalId);
    $this->assertSame(self::CASE_ID, $result->receipt);
    $this->assertSame(['', '', '', 'creating', 'created', 'submitted'], $this->requestPhases);
    $created = json_decode((string) $this->requests[3]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('destination-123', $created['destinationId']);
    $this->assertSame([], $created['announcedAttachments']);
    $finalized = json_decode((string) $this->requests[4]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    foreach (['encryptedMetadata', 'encryptedData'] as $field) {
      $parts = explode('.', $finalized[$field]);
      $this->assertCount(5, $parts);
      $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), TRUE, flags: JSON_THROW_ON_ERROR);
      $this->assertSame(['alg' => 'RSA-OAEP-256', 'enc' => 'A256GCM', 'kid' => 'test-key', 'cty' => 'application/json'], $header);
    }
    $persisted = json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame(self::SUBMISSION_ID, $persisted['fitConnect']['submissionId']);
    $this->assertSame(self::CASE_ID, $persisted['fitConnect']['caseId']);
    $this->assertSame('submitted', $persisted['fitConnect']['phase']);
    $this->assertSafe($persisted);
    $this->assertSafe($result->metadata);
    $this->assertSafe($finalized);
  }

  /**
   * Claimed clean private attachments are encrypted and announced consistently.
   */
  public function testAttachmentDispatch(): void {
    $envelope = $this->envelope(TRUE);
    $this->row['metadata'] = json_encode($envelope->toLogMetadata(), JSON_THROW_ON_ERROR);
    $responses = [
      ...$this->preparationResponses(), $this->createdResponse(),
      new Response(204), $this->jsonResponse([]), $this->jsonResponse(['eventLog' => []]),
    ];
    $result = $this->gateway($responses, attachment: [])->deliver($envelope, 8);
    $this->assertSame('accepted', $result->status, $result->errorCode);
    $this->assertSame(['', '', '', 'creating', 'created', 'created', 'submitted'], $this->requestPhases);
    $created = json_decode((string) $this->requests[3]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertCount(1, $created['announcedAttachments']);
    $transport_id = $created['announcedAttachments'][0];
    $this->assertNotSame(self::ATTACHMENT_ID, $transport_id);
    $upload = $this->requests[4];
    $this->assertSame('PUT', $upload->getMethod());
    $this->assertStringEndsWith('/attachments/' . $transport_id, $upload->getUri()->getPath());
    $this->assertSame('application/jose', $upload->getHeaderLine('Content-Type'));
    $decrypter = new JWEDecrypter(new AlgorithmManager([new RSAOAEP256(), new A256GCM()]));
    $encrypted = (new CompactSerializer())->unserialize((string) $upload->getBody());
    $this->assertSame('application/pdf', $encrypted->getSharedProtectedHeaderParameter('cty'));
    $this->assertFalse($encrypted->hasSharedProtectedHeaderParameter('zip'));
    $this->assertTrue(FitConnectJose::decrypt($decrypter, $encrypted, self::$receiverKey));
    $this->assertSame(self::ATTACHMENT_BYTES, $encrypted->getPayload());
    $body = json_decode((string) $this->requests[5]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $metadata = (new CompactSerializer())->unserialize($body['encryptedMetadata']);
    $this->assertTrue(FitConnectJose::decrypt($decrypter, $metadata, self::$receiverKey));
    $document = json_decode($metadata->getPayload(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame([
      'attachmentId' => $transport_id,
      'hash' => ['type' => 'sha512', 'content' => hash('sha512', self::ATTACHMENT_BYTES)],
      'purpose' => 'attachment',
      'mimeType' => 'application/pdf',
      'filename' => 'proof.pdf',
    ], $document['contentStructure']['attachments'][0]);
    $this->assertSafe($result->metadata);
    $persisted = json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame([self::ATTACHMENT_ID => $transport_id], $persisted['attachmentTransportIds']);
    $this->assertSame($envelope->attachmentManifest, $persisted['attachmentManifest']);
    $this->assertSafe($persisted);

    $this->row['id'] = 9;
    $second_id = (new Php())->generate();
    $this->row['metadata'] = json_encode($envelope->toLogMetadata() + [
      'attachmentTransportIds' => [self::ATTACHMENT_ID => $second_id],
    ], JSON_THROW_ON_ERROR);
    $this->requests = [];
    $result = $this->gateway([
      ...$this->preparationResponses(), $this->createdResponse('e4ffd482-3c2a-4683-96a1-82fe8d876d1e'),
      new Response(204), $this->jsonResponse([]), $this->jsonResponse(['eventLog' => []]),
    ], attachment: [])->deliver($envelope, 9);
    $this->assertSame('accepted', $result->status, $result->errorCode);
    $this->assertNotSame(self::SUBMISSION_ID, $result->externalId);
    $second = json_decode((string) $this->requests[3]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertNotSame($transport_id, $second_id);
    $this->assertSame([$second_id], $second['announcedAttachments']);
  }

  /**
   * Upload bytes and metadata hashes follow the UUID mapping, not its order.
   */
  public function testAttachmentDispatchWithReversedMapping(): void {
    $second_local_id = '4a3eec61-4d38-4920-9faf-fe4f155bd468';
    $bytes = [
      self::ATTACHMENT_ID => self::ATTACHMENT_BYTES,
      $second_local_id => "%PDF-1.7\nsecond synthetic attachment",
    ];
    $first_transport_id = '0b1487f6-d17d-4c86-bbc3-1d6b7b568e9d';
    $second_transport_id = '44acd9d0-4087-4817-b4b2-d25140798f6f';
    $envelope = $this->envelope(TRUE, $bytes);
    $this->row['metadata'] = json_encode($envelope->toLogMetadata() + [
      'attachmentTransportIds' => [
        $second_local_id => $second_transport_id,
        self::ATTACHMENT_ID => $first_transport_id,
      ],
    ], JSON_THROW_ON_ERROR);
    $responses = [
      ...$this->preparationResponses(), $this->createdResponse(),
      new Response(204), new Response(204), $this->jsonResponse([]), $this->jsonResponse(['eventLog' => []]),
    ];
    $result = $this->gateway($responses, attachment: ['bytesById' => $bytes])->deliver($envelope, 8);
    $this->assertSame('accepted', $result->status, $result->errorCode);
    $this->assertCount(8, $this->requests);

    $created = json_decode((string) $this->requests[3]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertEqualsCanonicalizing([$first_transport_id, $second_transport_id], $created['announcedAttachments']);
    $expected_bytes = [
      $first_transport_id => $bytes[self::ATTACHMENT_ID],
      $second_transport_id => $bytes[$second_local_id],
    ];
    $decrypter = new JWEDecrypter(new AlgorithmManager([new RSAOAEP256(), new A256GCM()]));
    $serializer = new CompactSerializer();
    $uploaded_bytes = [];
    foreach (array_slice($this->requests, 4, 2) as $upload) {
      $this->assertSame('PUT', $upload->getMethod());
      $transport_id = basename($upload->getUri()->getPath());
      $this->assertSame('/submission-api/v2/submissions/' . self::SUBMISSION_ID . '/attachments/' . $transport_id, $upload->getUri()->getPath());
      $encrypted = $serializer->unserialize((string) $upload->getBody());
      $this->assertTrue(FitConnectJose::decrypt($decrypter, $encrypted, self::$receiverKey));
      $uploaded_bytes[$transport_id] = $encrypted->getPayload();
    }
    ksort($expected_bytes);
    ksort($uploaded_bytes);
    $this->assertSame($expected_bytes, $uploaded_bytes);

    $finalized = json_decode((string) $this->requests[6]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $metadata = $serializer->unserialize($finalized['encryptedMetadata']);
    $this->assertTrue(FitConnectJose::decrypt($decrypter, $metadata, self::$receiverKey));
    $document = json_decode($metadata->getPayload(), TRUE, flags: JSON_THROW_ON_ERROR);
    $attachments = $document['contentStructure']['attachments'];
    $this->assertCount(2, $attachments);
    $hashes = array_column($attachments, 'hash', 'attachmentId');
    ksort($hashes);
    $this->assertSame(array_map(
      static fn(string $bytes): array => ['type' => 'sha512', 'content' => hash('sha512', $bytes)],
      $expected_bytes,
    ), $hashes);
  }

  /**
   * A creating checkpoint can bind only attachments from its own manifest.
   */
  public function testCreatingCheckpointRejectsUnrelatedAttachmentMapping(): void {
    $snapshot = json_encode($this->envelope(TRUE)->toLogMetadata(), JSON_THROW_ON_ERROR);
    $this->row['metadata'] = $snapshot;
    try {
      $this->repository()->checkpointFitConnect(8, 'creating', 'destination-123', attachment_transport_ids: [
        self::APPLICATION_UUID => (new Php())->generate(),
      ]);
      $this->fail('A foreign attachment ID must not be checkpointed.');
    }
    catch (IntegrationException $exception) {
      $this->assertSame('integration.binding_invalid', $exception->errorCode);
      $this->assertSame($snapshot, $this->row['metadata']);
    }
  }

  /**
   * Foreign or unscanned attachments abort before credentials or network use.
   */
  public function testAttachmentOwnershipAndScanGuards(): void {
    foreach ([['applicationId' => 999], ['scanStatus' => 'pending']] as $attachment) {
      $result = $this->gateway([], attachment: $attachment)->deliver($this->envelope(TRUE), 8);
      $this->assertSame('fit_connect.attachment_unavailable', $result->errorCode);
      $this->assertSame([], $this->requests);
      $this->assertSame('{}', $this->row['metadata']);
    }
  }

  /**
   * A failed store authentication prevents any external request.
   */
  public function testInvalidAttachmentMacStopsDispatch(): void {
    $result = $this->gateway([], attachment: ['authenticationFails' => TRUE])->deliver($this->envelope(TRUE), 8);
    self::assertSame('fit_connect.attachment_changed', $result->errorCode);
    self::assertSame([], $this->requests);
    self::assertSame('{}', $this->row['metadata']);
  }

  /**
   * Protected field storage is revealed only inside the encrypted transport.
   */
  public function testAtRestEncryptionIsRemovedBeforeDelivery(): void {
    $name = 'BEANTRAGT_APPLICATION_DATA_ENCRYPTION_KEY';
    $this->environment[$name] = getenv($name);
    putenv($name . '=' . base64_encode(random_bytes(48)));
    $protection = new ApplicationDataProtectionService(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(LoggerInterface::class),
    );
    $schema = ['sections' => [['fields' => [['id' => 'field', 'sensitive' => TRUE]]]]];
    $this->storedData = $protection->protectDataJson(self::DATA, json_encode($schema, JSON_THROW_ON_ERROR));
    $this->assertStringNotContainsString('private-test-value', $this->storedData);
    $gateway = $this->gateway([
      ...$this->preparationResponses(), $this->createdResponse(),
      $this->jsonResponse([]), $this->jsonResponse(['eventLog' => []]),
    ]);
    $result = $gateway->deliver($this->envelope(), 8);
    $this->assertSame('accepted', $result->status, $result->errorCode);
    $body = json_decode((string) $this->requests[4]->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    $decrypter = new JWEDecrypter(new AlgorithmManager([new RSAOAEP256(), new A256GCM()]));
    $data = (new CompactSerializer())->unserialize($body['encryptedData']);
    $this->assertTrue(FitConnectJose::decrypt($decrypter, $data, self::$receiverKey));
    $this->assertSame(self::DATA, $data->getPayload());
    $metadata = (new CompactSerializer())->unserialize($body['encryptedMetadata']);
    $this->assertTrue(FitConnectJose::decrypt($decrypter, $metadata, self::$receiverKey));
    $document = json_decode($metadata->getPayload(), TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame(hash('sha512', self::DATA), $document['contentStructure']['data']['hash']['content']);
    $this->assertSafe(json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR));
  }

  /**
   * Unknown POST outcomes fail closed on retry, without another network call.
   */
  public function testCreateFailureThenRetryNeverRepeatsPost(): void {
    $failure = $this->jsonResponse([
      'title' => 'Rejected applicant Erika Mustermann',
      'detail' => 'Contact erika@example.test.',
      'status' => 422,
      'violations' => [
        ['field' => 'destinationId', 'value' => 'sensitive-remote-error'],
        ['field' => 'applicantName'],
      ],
    ], 422);
    $gateway = $this->gateway([...$this->preparationResponses(), $failure], attachment: []);
    $envelope = $this->envelope(TRUE);
    $this->row['metadata'] = json_encode($envelope->toLogMetadata(), JSON_THROW_ON_ERROR);
    $first = $gateway->deliver($envelope, 8);
    $this->assertSame('fit_connect.api_rejected', $first->errorCode);
    $repository = $this->repository();
    $repository->markResult(8, $first);
    $metadata = json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame(['status' => 422, 'fields' => ['destinationId']], $metadata['result']['apiProblem']);
    $this->assertSame('fit_connect.api_rejected: FIT-Connect API returned an unexpected status.', $this->row['last_error']);
    $repository->markProcessing(8, 2);
    $second = $gateway->deliver($envelope, 8);
    $this->assertSame('fit_connect.submission_already_started', $second->errorCode);
    $this->assertCount(4, $this->requests);
    $this->assertSame('creating', json_decode($this->row['metadata'], TRUE)['fitConnect']['phase']);
    $this->assertSame($metadata['attachmentTransportIds'], json_decode($this->row['metadata'], TRUE)['attachmentTransportIds']);
    $this->assertSafe($first->metadata);
    $this->assertStringNotContainsString('sensitive-remote-error', $first->errorMessage);
  }

  /**
   * Failures after create preserve IDs for reconciliation and suppress retries.
   */
  public function testAttachmentUploadFailureRetainsCreatedIdsAndSuppressesRetry(): void {
    $gateway = $this->gateway([
      ...$this->preparationResponses(),
      $this->createdResponse(),
      $this->jsonResponse(['status' => 500], 500),
    ], attachment: []);
    $envelope = $this->envelope(TRUE);
    $this->row['metadata'] = json_encode($envelope->toLogMetadata(), JSON_THROW_ON_ERROR);
    $first = $gateway->deliver($envelope, 8);
    $this->assertSame('fit_connect.api_rejected', $first->errorCode);
    $this->assertSame(['status' => 500], $first->metadata['apiProblem']);
    $repository = $this->repository();
    $repository->markResult(8, $first);
    $metadata = json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('created', $metadata['fitConnect']['phase']);
    $this->assertStringEndsWith('/attachments/' . $metadata['attachmentTransportIds'][self::ATTACHMENT_ID], $this->requests[4]->getUri()->getPath());
    $repository->markProcessing(8, 2);
    $second = $gateway->deliver($envelope, 8);
    $this->assertSame('fit_connect.submission_already_started', $second->errorCode);
    $this->assertSame(self::SUBMISSION_ID, $second->metadata['submissionId']);
    $this->assertSame(self::CASE_ID, $second->metadata['caseId']);
    $this->assertCount(5, $this->requests);
    $this->assertSame($metadata['attachmentTransportIds'], json_decode($this->row['metadata'], TRUE)['attachmentTransportIds']);
  }

  /**
   * Event lookup failure cannot erase a finalized transport acceptance.
   */
  public function testEventsFailurePreservesAcceptance(): void {
    $gateway = $this->gateway([
      ...$this->preparationResponses(), $this->createdResponse(),
      $this->jsonResponse([]),
      $this->jsonResponse([
        'title' => 'Events unavailable',
        'instance' => 'sensitive-remote-error',
      ], 503),
    ]);
    $result = $gateway->deliver($this->envelope(), 8);
    $this->assertSame('accepted', $result->status);
    $this->assertSame(self::SUBMISSION_ID, $result->externalId);
    $this->assertSame(self::CASE_ID, $result->receipt);
    $this->assertSame('fit_connect.api_rejected', $result->metadata['events']['errorCode']);
    $this->assertSame(503, $result->metadata['events']['statusCode']);
    $this->repository()->markResult(8, $result);
    $metadata = json_decode($this->row['metadata'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('apiProblem', $metadata['result']);
    $this->assertSame('submitted', json_decode($this->row['metadata'], TRUE)['fitConnect']['phase']);
    $this->assertSafe($result->metadata);
    $this->assertStringNotContainsString('sensitive-remote-error', json_encode($result->metadata, JSON_THROW_ON_ERROR));
  }

  /**
   * Preflight reports supported TEST capability without fetching credentials.
   */
  public function testPreflight(): void {
    $preflight = $this->gateway([])->preflight();
    $this->assertTrue($preflight['transportConfigReady']);
    $this->assertTrue($preflight['encryptedSubmissionPackageReady']);
    $this->assertSame([], $preflight['missing']);
    $this->assertSame([], $this->requests);
    $this->assertSafe($preflight);
  }

  /**
   * Builds all real services with mocked database, entities and HTTP only.
   */
  private function gateway(array $responses, ?array $config_values = NULL, ?array $attachment = NULL): FitConnectDeliveryGateway {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('fit_connect')->willReturn($config_values ?? $this->completeConfig());
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('beantragt_delivery.settings')->willReturn($config);
    $mock = new MockHandler($responses);
    $handler = function (RequestInterface $request, array $options) use ($mock) {
      $this->requests[] = $request;
      $metadata = json_decode($this->row['metadata'], TRUE);
      $this->requestPhases[] = $metadata['fitConnect']['phase'] ?? '';
      if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/v2/submissions')) {
        $body = json_decode((string) $request->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
        $this->assertEqualsCanonicalizing(array_values($metadata['attachmentTransportIds'] ?? []), $body['announcedAttachments']);
      }
      return $mock($request, $options);
    };
    $http = new Client(['handler' => HandlerStack::create($handler)]);
    $application = $this->createMock(ApplicationInterface::class);
    $application->method('id')->willReturn(10);
    $application->method('uuid')->willReturn(self::APPLICATION_UUID);
    $application->method('isEmailConfirmed')->willReturn(TRUE);
    $application->method('getData')->willReturn($this->storedData);
    $application->method('getCreatedTime')->willReturn(1789689600);
    $storage = $this->createMock(RevisionableStorageInterface::class);
    $storage->method('load')->with(10)->willReturn($application);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $bytes_by_uri = [];
    if ($attachment === NULL) {
      $manager->method('getStorage')->with('application')->willReturn($storage);
    }
    else {
      $application_fields = [
        'field_schema_revision_id' => ['value' => 7],
        'field_schema' => ['target_id' => 21],
      ];
      $application->method('hasField')->willReturnCallback(static fn(string $name): bool => $name === 'field_schema_revision_id');
      $application->method('get')->willReturnCallback(fn(string $name) => $this->field($application_fields[$name] ?? []));
      $submitted = $this->createMock(ApplicationInterface::class);
      $submitted->method('uuid')->willReturn(self::APPLICATION_UUID);
      $submitted->method('get')->willReturnCallback(fn(string $name) => $this->field($application_fields[$name] ?? []));
      $bytes_by_id = $attachment['bytesById'] ?? [self::ATTACHMENT_ID => self::ATTACHMENT_BYTES];
      $references = array_map(static fn(string $id): array => ['attachmentId' => $id], array_keys($bytes_by_id));
      $submitted->method('getData')->willReturn(json_encode(['proof' => $references], JSON_THROW_ON_ERROR));
      $storage->method('loadRevision')->with(12)->willReturn($submitted);
      $form = $this->createMock(FormSchemaInterface::class);
      $form->method('id')->willReturn(21);
      $form->method('getRevisionId')->willReturn(7);
      $form_storage = $this->createMock(RevisionableStorageInterface::class);
      $form_storage->method('loadRevision')->with(7)->willReturn($form);

      $entities = [];
      $attachments_by_uuid = [];
      $files = [];
      foreach ($bytes_by_id as $id => $bytes) {
        $index = count($entities);
        $file_id = 23 + $index;
        $filename = $index === 0 ? 'proof.pdf' : "proof-$index.pdf";
        $attachment_entity = $this->createMock(ApplicationAttachmentInterface::class);
        $attachment_entity->method('uuid')->willReturn($id);
        $attachment_entity->method('getFieldId')->willReturn('proof');
        $values = [
          'field_application' => ['target_id' => $attachment['applicationId'] ?? 10],
          'field_schema' => ['target_id' => 21],
          'field_submission_revision_id' => ['value' => 12],
          'field_upload_status' => ['value' => 'claimed'],
          'field_scan_status' => ['value' => $attachment['scanStatus'] ?? 'clean'],
          'field_file' => ['target_id' => $file_id],
          'field_original_filename' => ['value' => $filename],
          'field_mime_type' => ['value' => 'application/pdf'],
        ];
        $attachment_entity->method('get')->willReturnCallback(fn(string $name) => $this->field($values[$name] ?? []));
        $entities[36 + $index] = $attachment_entity;
        $attachments_by_uuid[] = [['uuid' => $id, 'field_application' => 10], [$attachment_entity]];
        $file = $this->createMock(FileInterface::class);
        $uri = 'private://application_attachments/' . $filename;
        $file->method('getFileUri')->willReturn($uri);
        $files[] = [$file_id, $file];
        $bytes_by_uri[$uri] = $bytes;
      }
      $query = $this->createMock(QueryInterface::class);
      $query->method('accessCheck')->willReturnSelf();
      $query->method('condition')->willReturnSelf();
      $query->method('sort')->willReturnSelf();
      $query->method('execute')->willReturn(array_keys($entities));
      $attachment_storage = $this->createMock(EntityStorageInterface::class);
      $attachment_storage->method('getQuery')->willReturn($query);
      $attachment_storage->method('loadMultiple')->with(array_keys($entities))->willReturn($entities);
      $same_application = ($attachment['applicationId'] ?? 10) === 10;
      $attachment_storage->expects($this->exactly($same_application ? count($entities) : 0))
        ->method('loadByProperties')->willReturnMap($attachments_by_uuid);
      $file_storage = $this->createMock(EntityStorageInterface::class);
      $valid = $same_application && ($attachment['scanStatus'] ?? 'clean') === 'clean';
      $file_storage->expects($this->exactly($valid ? count($entities) : 0))
        ->method('load')->willReturnMap($files);
      $manager->method('getStorage')->willReturnMap([
        ['application', $storage], ['form_schema', $form_storage],
        ['application_attachment', $attachment_storage], ['file', $file_storage],
      ]);
      $manager->method('hasDefinition')->with('application_attachment')->willReturn(TRUE);
    }
    $store = $this->createMock(PrivateFileStore::class);
    $store->method('exists')->willReturn(TRUE);
    if ($attachment['authenticationFails'] ?? FALSE) {
      $store->method('read')->willThrowException(new PrivateFileException('Invalid fixture MAC.'));
    }
    else {
      $store->method('read')->with(self::isInstanceOf(FileInterface::class), 10485760)->willReturnCallback(static fn(FileInterface $file): string => $bytes_by_uri[$file->getFileUri()]);
    }
    return new FitConnectDeliveryGateway($factory, new FitConnectAccessTokenClient($http), new FitConnectSubmissionMetadataBuilder(), new FitConnectSubmissionApiClient($http), new FitConnectMetadataDocumentBuilder(), new FitConnectJweEncrypter(), $manager, $this->repository(), new ApplicationDataProtectionService($manager, $this->createMock(LoggerInterface::class)), $store);
  }

  /**
   * An unexpected exception is logged by class and location, never by message.
   */
  public function testUnexpectedExceptionIsLoggedWithoutItsMessage(): void {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->with('fit_connect')->willReturn($this->completeConfig());
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')->with('beantragt_delivery.settings')->willReturn($config);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willThrowException(new \RuntimeException('Erika Mustermann, Hauptstrasse 5'));
    $logged = [];
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('error')->willReturnCallback(function (string $message, array $context) use (&$logged): void {
      $logged = [$message, $context];
    });
    $http = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);
    $gateway = new FitConnectDeliveryGateway($factory, new FitConnectAccessTokenClient($http), new FitConnectSubmissionMetadataBuilder(), new FitConnectSubmissionApiClient($http), new FitConnectMetadataDocumentBuilder(), new FitConnectJweEncrypter(), $manager, $this->repository(), new ApplicationDataProtectionService($manager, $this->createMock(LoggerInterface::class)), NULL, logger: $logger);

    $result = $gateway->deliver($this->envelope(), 8);

    $this->assertSame('fit_connect.package_failed', $result->errorCode);
    $this->assertSame(\RuntimeException::class, $result->metadata['exceptionClass']);
    $this->assertMatchesRegularExpression('/^[A-Za-z]+\.php:\d+$/', $result->metadata['exceptionAt']);
    $this->assertSame(\RuntimeException::class, $logged[1]['@class']);
    $this->assertSame(8, $logged[1]['@log']);
    $flat = json_encode([$logged, $result->metadata], JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('Erika', $flat);
    $this->assertStringNotContainsString('Hauptstrasse', $flat);
  }

  /**
   * Mocks the scalar and target values used by attachment provenance.
   */
  private function field(array $values): FieldItemListInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($values === []);
    $field->method('__isset')->willReturnCallback(static fn(string $key): bool => isset($values[$key]));
    $field->method('__get')->willReturnCallback(static fn(string $key) => $values[$key] ?? NULL);
    return $field;
  }

  /**
   * In-memory query doubles exercise the real persistence implementation.
   */
  private function repository(): DeliveryLogRepository {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAssoc')->willReturnCallback(fn(): array => $this->row);
    $select = $this->createMock(SelectInterface::class);
    foreach (['fields', 'condition', 'range'] as $method) {
      $select->method($method)->willReturnSelf();
    }
    $select->method('execute')->willReturn($statement);
    $update = $this->createMock(Update::class);
    $update->method('condition')->willReturnSelf();
    $update->method('fields')->willReturnCallback(function (array $fields) use ($update) {
      $this->row = array_replace($this->row, $fields);
      return $update;
    });
    $update->method('execute')->willReturn(1);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($select);
    $database->method('update')->willReturn($update);
    return new DeliveryLogRepository($database, new Php(), $this->createMock(TimeInterface::class), $this->createMock(LoggerInterface::class));
  }

  /**
   * Returns a public RSA key generated only for this offline test process.
   */
  private function preparationResponses(): array {
    self::$receiverKey ??= FitConnectJose::rsa(4096, ['kid' => 'test-key', 'alg' => 'RSA-OAEP-256']);
    $jwk = self::$receiverKey->toPublic()->all();
    $jwk['key_ops'] = ['wrapKey'];
    return [
      $this->tokenResponse(),
      $this->jsonResponse([
        'status' => 'active',
        'metadataVersions' => ['2.1.0'],
        'encryptionKid' => 'test-key',
      ]),
      $this->jsonResponse($jwk),
    ];
  }

  /**
   * Builds a mock OAuth response.
   */
  private function tokenResponse(): Response {
    return $this->jsonResponse([
      'access_token' => 'synthetic-test-token',
      'expires_in' => 1800,
      'token_type' => 'Bearer',
    ]);
  }

  /**
   * Builds a mock create response.
   */
  private function createdResponse(string $submission_id = self::SUBMISSION_ID): Response {
    return $this->jsonResponse(['submissionId' => $submission_id, 'caseId' => self::CASE_ID], 201);
  }

  /**
   * Builds a mock JSON response.
   */
  private function jsonResponse(array $body, int $status = 200): Response {
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
  }

  /**
   * Ensures transient secrets and payloads never enter a safe projection.
   */
  private function assertSafe(array $value): void {
    $serialized = json_encode($value, JSON_THROW_ON_ERROR);
    foreach ([
      'synthetic-test-secret', 'synthetic-test-token', 'private-test-value',
      'synthetic-private-attachment', 'proof.pdf', 'clientSecret"', 'access_token',
    ] as $forbidden) {
      $this->assertStringNotContainsString($forbidden, $serialized);
    }
  }

  /**
   * Builds complete non-secret TEST configuration.
   */
  private function completeConfig(): array {
    return [
      'environment' => 'TEST',
      'client_id' => 'sender-client',
      'client_secret_env' => 'FIT_CONNECT_CLIENT_SECRET',
      'destination_id' => 'destination-123',
      'service_urn' => 'urn:de:fim:leika:leistung:512431',
      'ars' => '000000000000',
      'schema_uri' => 'urn:beantragt:dev:musterantrag-bescheid:v1',
      'schema_mime_type' => 'application/json',
      'metadata_schema_version' => '2.1.0',
      'use_routing_api' => FALSE,
    ];
  }

  /**
   * Builds the payload-free queued snapshot.
   */
  private function envelope(bool $attachment = FALSE, array $bytes_by_id = [self::ATTACHMENT_ID => self::ATTACHMENT_BYTES]): DeliveryEnvelope {
    $manifest = [];
    if ($attachment) {
      foreach ($bytes_by_id as $id => $bytes) {
        $manifest[] = ['id' => $id, 'size' => strlen($bytes)];
      }
    }
    return new DeliveryEnvelope(
      10, self::APPLICATION_UUID, 'MS-2026-00010',
      'd5974725-034f-4c53-bc44-058de7e31951', 'Hundesteuer', 1,
      hash('sha256', $this->storedData), 1, count($manifest), [], $manifest,
    );
  }

}
