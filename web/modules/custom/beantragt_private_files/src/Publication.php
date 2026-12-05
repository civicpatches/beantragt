<?php

declare(strict_types=1);

namespace Drupal\beantragt_private_files;

/**
 * Holds ownership until reference commit or rollback.
 */
class Publication {

  /**
   * Whether ownership is still active.
   */
  private bool $active = TRUE;

  public function __construct(
    public readonly string $uri,
    private readonly \Closure $complete,
  ) {}

  /**
   * Releases ownership after the reference is durable.
   */
  public function commit(): void {
    $this->finish(TRUE);
  }

  /**
   * Rolls back this generation while retaining exclusive ownership.
   */
  public function rollback(): void {
    $this->finish(FALSE);
  }

  /**
   * Preserves an unresolved generation for reconciliation.
   */
  public function __destruct() {
    if ($this->active) {
      try {
        $this->finish(NULL);
      }
      catch (\Throwable) {
        // Destruction must not hide an application or commit failure.
      }
    }
  }

  /**
   * Completes the owned publication once.
   */
  private function finish(?bool $committed): void {
    if ($this->active) {
      $this->active = FALSE;
      ($this->complete)($committed);
    }
  }

}
