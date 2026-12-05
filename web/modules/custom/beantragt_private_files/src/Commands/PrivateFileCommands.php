<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files\Commands;

use Symfony\Component\Console\Output\OutputInterface;
use Drupal\beantragt_private_files\Migration;
use Drupal\beantragt_private_files\PrivateFileException;
use Drush\Commands\DrushCommands;

/**
 * Restricted operator commands for the private volume.
 */
final class PrivateFileCommands extends DrushCommands {

  public function __construct(private readonly Migration $migration) {
    parent::__construct();
  }

  /**
   * Encrypts and verifies case payloads for the bootstrapped Drupal site.
   *
   * @command beantragt:private-files-encrypt
   * @option dry-run Inspect only, without persisting status.
   * @option check Verify files and metadata and record status.
   * @option backup-verified Confirm a coherent backup was separately restored.
   */
  public function encrypt(array $options = ['dry-run' => FALSE, 'check' => FALSE, 'backup-verified' => FALSE]): int {
    if ($options['dry-run'] && $options['check']) {
      $this->io()->error('Choose one of --dry-run or --check.');
      return 1;
    }
    $mode = $options['dry-run'] ? 'dry-run' : ($options['check'] ? 'check' : 'run');
    try {
      $result = $this->migration->execute($mode, (bool) $options['backup-verified'], function (string $message): void {
        // Console only. Do not send file URIs through Drupal or Drush loggers.
        $this->output()->writeln($message, OutputInterface::OUTPUT_RAW);
      });
      $this->output()->writeln(json_encode($result, JSON_THROW_ON_ERROR));
      return $result['ok'] ? 0 : 1;
    }
    catch (PrivateFileException $e) {
      $this->io()->error($e->getMessage());
      return 1;
    }
  }

}
