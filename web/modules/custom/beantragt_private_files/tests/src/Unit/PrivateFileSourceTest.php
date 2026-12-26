<?php

declare(strict_types=1);

namespace Drupal\Tests\beantragt_private_files\Unit;

use Drupal\beantragt_private_files\Paths;
use Drupal\Tests\UnitTestCase;
use PhpParser\Node;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks private file byte operations in product PHP and executable fixtures.
 */
#[Group('beantragt_private_files')]
final class PrivateFileSourceTest extends UnitTestCase {

  private const SINKS = [
    'file_get_contents' => [0],
    'file_put_contents' => [0],
    'readfile' => [0],
    'filesize' => [0],
    'hash_file' => [1],
    'fopen' => [0],
    'copy' => [0, 1],
    'rename' => [0, 1],
    'move_uploaded_file' => [0, 1],
    'mime_content_type' => [0],
    'finfo_file' => [1],
    'file' => [0],
    'binaryfileresponse' => [0],
    'savedata' => [1],
    'writedata' => [1],
    'move' => [0, 1],
    'generatestring' => [0],
    'generateabsolute' => [0],
    'getexternalurl' => [],
    'getsize' => [],
  ];

  /**
   * Operations permitted only for the stated destination and use.
   */
  private const ALLOW = [
    'beantragt_content.install' => [
      '_beantragt_content_migrate_public_document_files_to_private|file_get_contents|$uri' => 'Copies an explicitly checked public://public_documents source.',
      "_beantragt_content_migrate_public_document_files_to_private|writeData|\$directory . '/' . \$filename" => 'The copier rebuilds the destination under private://public_documents after checking the source.',
    ],
    'AdminPublicDocumentController.php' => [
      'downloadDocumentFile|BinaryFileResponse|$path' => 'The admin route verifies the resolved parent is public_documents.',
      'serializeDocument|getSize|$file' => 'Public leaflet list metadata.',
    ],
    'PublicDocumentController.php' => [
      'downloadDocument|BinaryFileResponse|$uri' => 'The route checks isAllowedPublicDocumentFile before serving public_documents.',
      'documentPayload|getSize|$file' => 'Public leaflet list metadata.',
    ],
    'ContextSourceResolver.php' => [
      'resolveSelection|getSize|$file' => 'Public leaflet source, checked by PublicDocumentPathResolver.',
      'resolveSelection|hash_file|$path' => 'Resolved public leaflet path.',
    ],
    'DocgenControllerBase.php' => [
      'download|BinaryFileResponse|$file->getFileUri()' => 'Template-only download; case downloads use authenticated bytes.',
    ],
    'TemplateCatalog.php' => [
      'bytes|file_get_contents|$file->getFileUri()' => 'Template bytes checked against the template directory and digest.',
    ],
    'seed-product-smoke.php' => [
      'beantragt_product_smoke_verify|file_get_contents|$file->getFileUri()' => 'Public leaflet verification.',
    ],
  ];

  /**
   * Project-relative directories inspected for raw protected byte operations.
   *
   * Optional directories such as scripts/ may be absent in minimal public
   * distributions and are skipped when missing; required directories must
   * remain present so a wrong project root cannot pass silently.
   */
  private const SCAN_DIRECTORIES = ['web/modules/custom', 'scripts', 'deploy/selfhost'];

  private const REQUIRED_SCAN_DIRECTORIES = ['web/modules/custom', 'deploy/selfhost'];

  /**
   * Walks sources and resolves protected URI aliases in each PHP scope.
   */
  public function testNoRawProtectedByteOperation(): void {
    $project = dirname(__DIR__, 7);
    foreach (self::REQUIRED_SCAN_DIRECTORIES as $required) {
      self::assertDirectoryExists($project . '/' . $required);
    }
    $violations = $this->projectViolations($project, self::SCAN_DIRECTORIES);
    self::assertSame([], $violations, implode("\n", $violations));
  }

  /**
   * Skips missing optional directories while still scanning present ones.
   */
  public function testMissingOptionalDirectoryIsSkippedWhilePresentDirectoriesAreScanned(): void {
    $root = sys_get_temp_dir() . '/pfe-project-' . bin2hex(random_bytes(8));
    mkdir($root . '/web/modules/custom/example_mod', 0700, TRUE);
    mkdir($root . '/deploy/selfhost', 0700, TRUE);
    $badModuleFile = $root . '/web/modules/custom/example_mod/leak.php';
    $badSelfhostScript = $root . '/deploy/selfhost/leak.sh';
    $badScriptsFile = $root . '/scripts/leak-script.php';
    $nonDirScripts = $root . '/scripts';
    try {
      file_put_contents($badModuleFile, "<?php\n\$uri = 'private://application_attachments/case/proof.pdf';\nfile_get_contents(\$uri);\n");
      file_put_contents($badSelfhostScript, "#!/bin/sh\ncat 'private://application_attachments/case/proof.pdf'\n");
      self::assertDirectoryDoesNotExist($root . '/scripts');
      self::assertSame([
        'leak.php:3 file_get_contents $uri',
        'leak.sh:2 protected path in executable shell source',
      ], $this->projectViolations($root, self::SCAN_DIRECTORIES));

      // A non-directory at an optional path must fail instead of skipping.
      file_put_contents($nonDirScripts, "not a directory\n");
      try {
        $this->projectViolations($root, self::SCAN_DIRECTORIES);
        self::fail('Expected non-directory optional path to fail.');
      }
      catch (\RuntimeException $exception) {
        self::assertStringContainsString('Expected directory', $exception->getMessage());
      }
      unlink($nonDirScripts);

      // When scripts/ exists as a directory, violations inside it are reported.
      mkdir($root . '/scripts', 0700, TRUE);
      file_put_contents($badScriptsFile, "<?php\n\$uri = 'private://application_attachments/case/proof.pdf';\nreadfile(\$uri);\n");
      self::assertSame([
        'leak.php:3 file_get_contents $uri',
        'leak-script.php:3 readfile $uri',
        'leak.sh:2 protected path in executable shell source',
      ], $this->projectViolations($root, self::SCAN_DIRECTORIES));
    }
    finally {
      @unlink($badModuleFile);
      @unlink($badSelfhostScript);
      @unlink($badScriptsFile);
      if (is_file($nonDirScripts) || is_link($nonDirScripts)) {
        @unlink($nonDirScripts);
      }
      @rmdir($root . '/scripts');
      @rmdir($root . '/web/modules/custom/example_mod');
      @rmdir($root . '/web/modules/custom');
      @rmdir($root . '/web/modules');
      @rmdir($root . '/web');
      @rmdir($root . '/deploy/selfhost');
      @rmdir($root . '/deploy');
      @rmdir($root);
    }
  }

  /**
   * Scans present directories below a project root and returns violations.
   *
   * @param string $project
   *   The project root directory.
   * @param list<string> $directories
   *   Relative directory paths to scan when present.
   *
   * @return list<string>
   *   Unique raw protected byte-operation violations.
   */
  private function projectViolations(string $project, array $directories): array {
    $violations = [];
    foreach ($directories as $directory) {
      $target = $project . '/' . $directory;
      if (!file_exists($target) && !is_link($target)) {
        continue;
      }
      if (!is_dir($target)) {
        throw new \RuntimeException(sprintf('Expected directory at %s.', $target));
      }
      foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($target, \FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = $file->getPathname();
        if (str_contains($path, '/tests/')
          || preg_match('~/beantragt_private_files/src/(PrivateFileStore|Migration|Volume|Scratch)\.php$~', $path)) {
          continue;
        }
        foreach ($this->fileViolations($file) as $violation) {
          $violations[] = $violation;
        }
      }
    }
    return array_values(array_unique($violations));
  }

  /**
   * Proves that the gate follows aliased case paths into native operations.
   */
  public function testAliasedBypassIsDetected(): void {
    $violations = $this->sourceViolations('example.php', <<<'PHP'
<?php
$uri = 'private://staff_message_attachments/pending/receipt.pdf';
$path = $filesystem->realpath($uri);
file_put_contents($path, $bytes);
return new BinaryFileResponse($path);
PHP);
    self::assertSame([
      'example.php:4 file_put_contents $path',
      'example.php:5 BinaryFileResponse $path',
    ], $violations);
  }

  /**
   * Flags downloads passed through local helpers, including named arguments.
   */
  public function testReadfileAndHelperArgumentsAreDetected(): void {
    $violations = $this->sourceViolations('example.php', <<<'PHP'
<?php
function transfer(string $source): void {
  download(target: $source);
}
function download(string $target): void {
  readfile($target);
  file_get_contents($target);
}
$uri = 'private://application_attachments/case/proof.pdf';
readfile($uri);
transfer($uri);
PHP);
    self::assertSame([
      'example.php:6 readfile $target',
      'example.php:7 file_get_contents $target',
      'example.php:10 readfile $uri',
    ], $violations);
  }

  /**
   * Includes shell examples and catches a protected URI before aliasing.
   */
  public function testExecutableShellExamplesAreScanned(): void {
    $shell = "#!/bin/sh\n# private://bulk/incoming/example.zip\npath='private://bulk/incoming/example.zip'\ncat \"\$path\"\n";
    $script = tempnam(sys_get_temp_dir(), 'pfe-source-');
    $namedScript = $script . '.sh';
    try {
      file_put_contents($namedScript, $shell);
      file_put_contents($script, $shell);
      chmod($script, 0700);
      foreach ([$namedScript, $script] as $path) {
        $expected = [basename($path) . ':3 protected path in executable shell source'];
        self::assertSame($expected, $this->fileViolations(new \SplFileInfo($path)));
      }
    }
    finally {
      unlink($namedScript);
      unlink($script);
    }
  }

  /**
   * Selects executable sources and Drupal PHP entry points.
   */
  private function fileViolations(\SplFileInfo $file): array {
    $extensions = ['php', 'inc', 'install', 'module', 'profile', 'sh', 'bash', 'zsh'];
    if (!in_array($file->getExtension(), $extensions, TRUE) && !$file->isExecutable()) {
      return [];
    }
    $path = $file->getPathname();
    return $this->sourceViolations($path, file_get_contents($path));
  }

  /**
   * The plaintext exception belongs to the branch that proves the scope.
   */
  public function testPublicLeafletExceptionRequiresCheckedBranch(): void {
    $violations = $this->sourceViolations('seed-product-smoke.php', <<<'PHP'
<?php
function beantragt_product_smoke_file($storage, $uri, $bytes) {
  if (\Drupal\beantragt_private_files\Paths::scope($uri) === 'public_documents') {
    $storage->writeData($bytes, $uri);
  }
  $storage->writeData($bytes, $uri);
  if (\Drupal\beantragt_private_files\Paths::scope($uri) === 'public_documents') {
    $uri = 'private://application_attachments/case/proof.pdf';
    $storage->writeData($bytes, $uri);
  }
}
beantragt_product_smoke_file($storage, 'private://application_attachments/case/proof.pdf', $bytes);
PHP);
    self::assertSame([
      'seed-product-smoke.php:6 writeData $uri',
      'seed-product-smoke.php:9 writeData $uri',
    ], $violations);
  }

  /**
   * Scans PHP scopes or rejects protected paths in executable shell source.
   */
  private function sourceViolations(string $path, string $source): array {
    if (in_array(pathinfo($path, PATHINFO_EXTENSION), ['sh', 'bash', 'zsh'], TRUE)
      || preg_match('~\A\#![^\r\n]*\b(?:ba|da|z)?sh\b~', $source)) {
      $violations = [];
      foreach (explode("\n", $source) as $index => $line) {
        if (str_starts_with(ltrim($line), '#')) {
          continue;
        }
        foreach (Paths::ROOTS as $prefix) {
          if (preg_match('~(?:private://|/private/(?:[a-zA-Z0-9_-]+/)?)(?:' . preg_quote($prefix, '~') . ')(?=/|["\x27\s]|$)~', $line)) {
            $violations[] = basename($path) . ':' . ($index + 1) . ' protected path in executable shell source';
            break;
          }
        }
      }
      return $violations;
    }

    $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
    $finder = new NodeFinder();
    $printer = new Standard();
    $constants = [];
    foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof Const_) as $constant) {
      if ($this->tainted($constant->value, [], $finder)) {
        $constants['::' . $constant->name] = TRUE;
      }
    }
    $scopes = [];
    $helpers = [];
    foreach ($finder->find($nodes, static fn (Node $node): bool => $node instanceof FunctionLike) as $function) {
      if ($function->getStmts() === NULL) {
        continue;
      }
      $name = $function instanceof Function_ || $function instanceof ClassMethod ? (string) $function->name : '';
      $aliases = $constants;
      $params = [];
      foreach ($function->getParams() as $parameter) {
        $variable = (string) $parameter->var->name;
        $params[] = $variable;
        if ($parameter->type instanceof Name && $parameter->type->getLast() === 'FileInterface') {
          $aliases[$variable] = TRUE;
        }
      }
      $index = count($scopes);
      if ($name !== '') {
        $helpers[($function instanceof ClassMethod ? 'method:' : 'function:') . strtolower($name)][] = $index;
      }
      $scopes[] = $this->scope($function->getStmts(), $name, $aliases, $params, $printer);
    }
    $scopes[] = $this->scope($nodes, '', $constants, [], $printer);
    do {
      $changed = FALSE;
      foreach ($scopes as $index => $scope) {
        foreach ($scope['nodes'] as $node) {
          if ($node instanceof Assign && $node->var instanceof Variable && is_string($node->var->name)
            && !isset($scopes[$index]['aliases'][$node->var->name])
            && $this->tainted($node->expr, $scope['aliases'], $finder)) {
            $scopes[$index]['aliases'][$node->var->name] = $changed = TRUE;
          }
          if (!$node instanceof CallLike || $node->isFirstClassCallable()) {
            continue;
          }
          foreach ($helpers[$this->localCallee($node)] ?? [] as $callee) {
            foreach ($node->getArgs() as $position => $argument) {
              $params = $scopes[$callee]['params'];
              $parameter = $argument->name?->toString() ?? ($params[$position] ?? NULL);
              if (in_array($parameter, $params, TRUE) && !isset($scopes[$callee]['aliases'][$parameter])
                && $this->tainted($argument->value, $scope['aliases'], $finder)) {
                $scopes[$callee]['aliases'][$parameter] = $changed = TRUE;
              }
            }
          }
        }
      }
    } while ($changed);

    $violations = [];
    foreach ($scopes as $scope) {
      $this->checkSinks($scope, $finder, $printer, $path, $violations);
    }
    return $violations;
  }

  /**
   * Identifies direct calls to functions and methods in the same file.
   */
  private function localCallee(CallLike $node): string {
    if ($node instanceof FuncCall && $node->name instanceof Name) {
      return 'function:' . strtolower($node->name->getLast());
    }
    if ($node instanceof MethodCall && $node->name instanceof Identifier
      && $node->var instanceof Variable && $node->var->name === 'this') {
      return 'method:' . strtolower($node->name->toString());
    }
    if ($node instanceof StaticCall && $node->name instanceof Identifier
      && $node->class instanceof Name && in_array(strtolower($node->class->toString()), ['self', 'static'], TRUE)) {
      return 'method:' . strtolower($node->name->toString());
    }
    return '';
  }

  /**
   * Collects operations and records the branch that proves a public target.
   */
  private function scope(array $statements, string $name, array $aliases, array $params, Standard $printer): array {
    $direct = [];
    $this->collect($statements, $direct);
    $public = [];
    foreach ($direct as $node) {
      if (($node instanceof If_ || $node instanceof ElseIf_)
        && $printer->prettyPrintExpr($node->cond) === "\\Drupal\\beantragt_private_files\\Paths::scope(\$uri) === 'public_documents'") {
        $verified = [];
        $this->collect($node->stmts, $verified);
        foreach ($verified as $operation) {
          if (($operation instanceof Assign || $operation instanceof AssignOp || $operation instanceof AssignRef)
            && $operation->var instanceof Variable && $operation->var->name === 'uri') {
            continue 2;
          }
        }
        foreach ($verified as $operation) {
          $public[spl_object_id($operation)] = TRUE;
        }
      }
    }
    return [
      'name' => $name,
      'nodes' => $direct,
      'aliases' => $aliases,
      'params' => $params,
      'public' => $public,
    ];
  }

  /**
   * Rejects raw byte operations on aliases of protected paths.
   */
  private function checkSinks(array $scope, NodeFinder $finder, Standard $printer, string $path, array &$violations): void {
    foreach ($scope['nodes'] as $node) {
      if (!$node instanceof CallLike || !($node->name ?? $node->class ?? NULL) instanceof \Stringable) {
        continue;
      }
      $identifier = $node->name ?? $node->class;
      $name = $identifier instanceof Name ? $identifier->getLast() : (string) $identifier;
      $positions = self::SINKS[strtolower($name)] ?? NULL;
      if (strtolower($name) === 'file' && !$node instanceof FuncCall) {
        // File() is also the name of the catalogue's safe Store wrapper. The
        // finfo::file() MIME probe is path-based and remains a sink.
        if (!$node instanceof MethodCall || !$node->var instanceof Variable || $node->var->name !== 'finfo') {
          $positions = NULL;
        }
      }
      if ($node instanceof StaticCall && $node->class instanceof Name && $node->class->getLast() === 'BinaryFileResponse') {
        $positions = [0];
      }
      if ($positions === NULL || $node->isFirstClassCallable()) {
        continue;
      }
      $values = [];
      foreach ($positions as $position) {
        if (isset($node->getArgs()[$position])) {
          $values[] = $node->getArgs()[$position]->value;
        }
      }
      if ($positions === [] && $node instanceof MethodCall) {
        $values[] = $node->var;
      }
      foreach ($values as $value) {
        $expression = $printer->prettyPrintExpr($value);
        if (basename($path) === 'seed-product-smoke.php' && $scope['name'] === 'beantragt_product_smoke_file'
          && $expression === '$uri' && isset($scope['public'][spl_object_id($node)])
          && in_array($name, ['file_get_contents', 'writeData'], TRUE)) {
          continue;
        }
        $operation = $scope['name'] . '|' . $name . '|' . $expression;
        if ($this->tainted($value, $scope['aliases'], $finder) && !isset(self::ALLOW[basename($path)][$operation])) {
          $violations[] = basename($path) . ':' . $node->getStartLine() . ' ' . $name . ' ' . $expression;
        }
      }
    }
  }

  /**
   * Collects nodes without merging independent functions or closures.
   */
  private function collect(mixed $value, array &$nodes): void {
    if (is_array($value)) {
      foreach ($value as $element) {
        $this->collect($element, $nodes);
      }
    }
    elseif ($value instanceof Node && !$value instanceof FunctionLike) {
      $nodes[] = $value;
      foreach ($value->getSubNodeNames() as $name) {
        $this->collect($value->$name, $nodes);
      }
    }
  }

  /**
   * Identifies protected roots, managed file URIs and aliases of those paths.
   */
  private function tainted(Node $node, array $aliases, NodeFinder $finder): bool {
    return $finder->findFirst([$node], static function (Node $part) use ($aliases): bool {
      if ($part instanceof String_) {
        foreach (Paths::ROOTS as $prefix) {
          if (preg_match('~(?:^|/)private://' . preg_quote($prefix, '~') . '(?:/|$)~', $part->value)) {
            return TRUE;
          }
        }
      }
      if ($part instanceof Variable && is_string($part->name) && isset($aliases[$part->name])) {
        return TRUE;
      }
      if ($part instanceof ClassConstFetch && $part->class instanceof Name) {
        $name = (string) $part->name;
        return isset($aliases['::' . $name]) || ($part->class->getLast() === 'DocumentService' && $name === 'DIRECTORY');
      }
      if ($part instanceof PropertyFetch && $part->name instanceof Identifier
        && $part->name->toString() === 'entity' && $part->var instanceof MethodCall) {
        $field = $part->var->getArgs()[0]->value ?? NULL;
        $file_fields = ['field_file', 'field_attachments', 'field_guard_derivative'];
        if ($field instanceof String_ && in_array($field->value, $file_fields, TRUE)) {
          return TRUE;
        }
      }
      return $part instanceof MethodCall && $part->name instanceof Identifier && strtolower($part->name->toString()) === 'getfileuri';
    }) !== NULL;
  }

}
