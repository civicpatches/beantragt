<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Entity\ApplicationInterface;
use Drupal\beantragt_application\Exception\ApplicationDataValidationException;
use Drupal\beantragt_application\PublicSubmission;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Checks the final answer map before encryption, including direct saves.
 */
final class ApplicationWriteValidator {

  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly ApplicationDataProtectionService $protection,
    private readonly ApplicationDataEditValidator $validator,
  ) {}

  /**
   * Returns the first refusal without including the submitted value.
   */
  public function refusal(ApplicationInterface $application): ?ApplicationDataValidationException {
    $original = NULL;
    if (!$application->isNew()) {
      // Entity validation can run before storage has populated getOriginal().
      $original = $application->getOriginal() ?? $this->manager->getStorage('application')->loadUnchanged($application->id());
      if (!$original instanceof ApplicationInterface) {
        return $this->invalid('original');
      }
      if ($original->getData() === $application->getData()) {
        return NULL;
      }
    }

    $json = $application->getData() ?? '';
    if (!(json_decode($json) instanceof \stdClass)) {
      return $this->invalid('object');
    }
    $data = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    $form = PublicSubmission::protectedSchema($original ?? $application, $this->manager);
    if (!$form instanceof FormSchemaInterface) {
      return $this->invalid('schema');
    }

    $stored = $original === NULL ? NULL : $this->protection->revealDataJson($original->getData());
    if ($original !== NULL) {
      // A proof correction can retain encrypted siblings. Compare plaintext
      // so re-encryption never turns an unchanged legacy answer into an edit.
      $data = $this->protection->revealData($data);
    }
    try {
      $this->validator->validateWrite(
        $form, $data, $stored, ($original ?? $application)->getOrigin(),
        $application->getSupplementalIdentityFields(), $application->bulkProofsDeferred(), $application->getAttachmentClaims(),
      );
    }
    catch (ApplicationDataValidationException $exception) {
      return $exception;
    }
    catch (UnprocessableEntityHttpException) {
      return $this->invalid('schema');
    }
    return NULL;
  }

  /**
   * Refuses an unreadable map or schema without exposing its contents.
   */
  private function invalid(string $reason): ApplicationDataValidationException {
    return new ApplicationDataValidationException('Invalid application data.', '', NULL, NULL, $reason);
  }

}
