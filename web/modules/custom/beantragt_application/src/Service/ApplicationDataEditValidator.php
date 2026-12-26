<?php

declare(strict_types=1);

namespace Drupal\beantragt_application\Service;

use Drupal\beantragt_application\Exception\ApplicationDataValidationException;
use Drupal\beantragt_compute_api\ComputedFieldEvaluatorInterface;
use Drupal\beantragt_schema\Entity\FormSchemaInterface;
use Drupal\beantragt_schema\Service\PublicFieldContract;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Validates flat answers and repeatable sections on intake and correction.
 */
final class ApplicationDataEditValidator {

  public function __construct(
    private readonly PublicApplicationSubmissionValidator $rules = new PublicApplicationSubmissionValidator(),
    private readonly ?ComputedFieldEvaluatorInterface $evaluator = NULL,
  ) {}

  private const UNSAFE_DATA_KEYS = ['__proto__', 'constructor', 'prototype', '_anonymized'];

  /**
   * Rejects object keys that can mutate prototypes in JavaScript clients.
   *
   * @param array<string, mixed> $data
   *   Submitted application data.
   */
  public function assertSafeDataShape(array $data): void {
    foreach ($data as $key => $value) {
      if (in_array($key, self::UNSAFE_DATA_KEYS, TRUE)) {
        throw new BadRequestHttpException('Application data contains an invalid key.');
      }
      if (is_array($value)) {
        $this->assertSafeNestedValue($value);
      }
    }
  }

  /**
   * Canonicalizes new answers while preserving unchanged legacy values.
   */
  public function normalizeData(FormSchemaInterface $schema_entity, array $data, array $original = []): array {
    $fields = $this->schemaFields($this->decodeSchema($schema_entity));
    foreach ($fields as $id => $field) {
      if (!isset($data[$id]) || $data[$id] === ($original[$id] ?? NULL)
        || !in_array($field['type'], ['address', 'number'], TRUE)) {
        continue;
      }
      if (is_array($data[$id]) && array_is_list($data[$id])) {
        foreach ($data[$id] as $index => $value) {
          if (!is_array($original[$id] ?? NULL) || $value !== ($original[$id][$index] ?? NULL)) {
            $data[$id][$index] = $this->rules->parsedValue($field, $value)['value'];
          }
        }
      }
      else {
        $data[$id] = $this->rules->parsedValue($field, $data[$id])['value'];
      }
    }
    return $data;
  }

  /**
   * Validates submitted data against a form schema.
   *
   * Only changed or newly visible answers are validated. Entry columns of a
   * batch application (see entrySections()) are validated entry by entry:
   * each element as one value of its field, conditions on a sibling inside
   * the entry, the hidden-field rule per element, and the number of entries
   * as stored. Refusals there name the section and the zero-based entry
   * index: 'Section "<id>", entry <i>: <message>'.
   *
   * @param \Drupal\beantragt_schema\Entity\FormSchemaInterface $schema_entity
   *   Schema revision used for this edit.
   * @param array<string, mixed> $data
   *   Submitted application data.
   * @param array<string, mixed> $original_data
   *   Existing stored application data.
   * @param string|null $origin
   *   The application's origin (field_origin, read-only, set at intake).
   *   Only "bulk" has entry columns; NULL validates every field flat.
   */
  public function validate(FormSchemaInterface $schema_entity, array $data, array $original_data, ?string $origin = NULL): void {
    $schema = $this->decodeSchema($schema_entity);
    $fields = $this->schemaFields($schema);
    $this->validateFields($schema, $fields, $data, $original_data, $origin, TRUE);
  }

  /**
   * Checks the persisted shape, including file claims and bulk columns.
   *
   * NULL original data means creation. Use the actual submitted definition,
   * without inferring any additional rules from staff-facing field labels.
   */
  public function validateWrite(FormSchemaInterface $form, array $data, ?array $original, ?string $origin, array $supplemental, bool $defer_proofs, array $claims): void {
    $schema = $this->decodeSchema($form);
    $fields = $this->schemaFields($schema);
    // The public controller can add a supplemental identity outside the form.
    if ($original === NULL) {
      foreach (['applicant_full_name' => 'text', 'applicant_email' => 'email'] as $id => $type) {
        if (!in_array($id, $supplemental, TRUE)) {
          continue;
        }
        $fields[$id] ??= $this->rules->normalizeField(['id' => $id, 'type' => $type]) + ['sectionId' => NULL];
      }
      foreach ($fields as $id => $field) {
        if ($this->isFileField($field) && !FormValueParser::isAbsent($data[$id] ?? NULL)
          && ($claims[$id] ?? NULL) !== $data[$id]) {
          throw $this->fieldRefusal($field, 'read_only', 'File field "%s" requires a verified attachment claim.');
        }
      }
    }
    if ($origin === 'bulk' && $defer_proofs) {
      // Only a trusted intake or reassignment with separate proof review
      // can defer a missing document. Validate all present claims normally.
      foreach ($fields as $id => $field) {
        if ($this->isFileField($field)) {
          $fields[$id]['required'] = FALSE;
        }
      }
    }
    $this->validateFields($schema, $fields, $data, $original, $origin, FALSE);
  }

  /**
   * Shares visibility, changed-value selection and entry shape across writers.
   */
  private function validateFields(array $schema, array $fields, array $data, ?array $original, ?string $origin, bool $staff): void {
    $creating = $original === NULL;
    $original_data = $original ?? [];
    $schema_field_ids = array_fill_keys(array_keys($fields), TRUE);

    $this->assertUnknownKeysPreserved($data, $original_data, $schema_field_ids);
    if ($this->evaluator !== NULL) {
      // Only server-owned values may bypass the hidden answer guard.
      foreach ($this->evaluator->computedFieldIds($schema) as $id) {
        if (isset($fields[$id])) {
          $fields[$id]['serverComputed'] = TRUE;
        }
      }
      $data = $this->rules->computedData($data, $schema, $this->evaluator);
    }

    $entry_field_ids = [];
    // Section of each other member of a section with entries (file fields,
    // fields stored flat): their condition may point at a column.
    $entry_scope = [];
    foreach ($this->entrySections($schema, $fields, $original ?? $data, $origin) as $section) {
      $this->validateEntrySection($section['id'], $section['fields'], $section['length'], $fields, $data, $original_data, $creating, $staff);
      $entry_field_ids += array_fill_keys($section['fields'], TRUE);
      $entry_scope += array_fill_keys(array_diff($section['members'], $section['fields']), $section);
    }

    foreach ($fields as $field_id => $field) {
      if (isset($entry_field_ids[$field_id])) {
        continue;
      }
      $is_visible = $this->sectionFieldIsVisible($field, $data, $entry_scope[$field_id] ?? NULL);
      $was_visible = !$creating && $this->sectionFieldIsVisible($field, $original_data, $entry_scope[$field_id] ?? NULL);
      $has_value = array_key_exists($field_id, $data);

      if (!$is_visible) {
        if (!empty($field['serverComputed'])) {
          continue;
        }
        if (!$has_value) {
          if (!$was_visible && array_key_exists($field_id, $original_data)) {
            throw $this->fieldRefusal($field, 'hidden', 'Hidden field "%s" cannot be removed.');
          }
          continue;
        }
        if (!(!$was_visible
              && array_key_exists($field_id, $original_data)
              && $this->stableJson($data[$field_id]) === $this->stableJson($original_data[$field_id]))
        ) {
          throw $this->fieldRefusal($field, 'hidden', 'Hidden field "%s" cannot be changed.');
        }
        continue;
      }

      if ($staff && $this->isFileField($field)) {
        $this->validateUnchangedFileField($field, $has_value, $data, $original_data, $was_visible);
        continue;
      }

      if ($was_visible && $has_value === array_key_exists($field_id, $original_data)
        && (!$has_value || $data[$field_id] === $original_data[$field_id])) {
        continue;
      }
      $this->validateFieldValue($field, $data[$field_id] ?? NULL, $staff);
    }
  }

  /**
   * A visible file field: the staff data edit never changes attachments.
   *
   * Accepted only when the value equals the stored one (both absent, or the
   * same JSON, order included); anything else is refused. Attachments come
   * from the citizen or the batch intake, never from this path. A required
   * file field that this edit makes visible must already hold its value; one
   * that was visible before keeps whatever it holds, so an incomplete
   * application stays editable.
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   * @param bool $has_value
   *   Whether the request carries the field.
   * @param array<string, mixed> $data
   *   Submitted application data.
   * @param array<string, mixed> $original_data
   *   Existing stored application data.
   * @param bool $was_visible
   *   Whether the field was visible for the stored data.
   */
  private function validateUnchangedFileField(array $field, bool $has_value, array $data, array $original_data, bool $was_visible): void {
    $field_id = (string) ($field['id'] ?? '');
    $stored = array_key_exists($field_id, $original_data);
    $unchanged = $has_value === $stored
      && (!$has_value || $this->stableJson($data[$field_id]) === $this->stableJson($original_data[$field_id]));
    if (!$unchanged) {
      throw $this->fieldRefusal($field, 'read_only', 'File field "%s" cannot be changed by a data edit.');
    }
    if (!$was_visible) {
      $this->validateFieldValue($field, $has_value ? $data[$field_id] : NULL);
    }
  }

  /**
   * Returns the entry columns of a batch application, per section.
   *
   * Batch intake stores one list per non-file field of a repeatable section,
   * one element per entry (BulkIntakeService::create()); a citizen
   * submission stores one value per field. A field is an entry column if and
   * only if the application's origin is "bulk", the field belongs to a
   * section with "repeatable": true, it is no file field, and its stored
   * value is a list. This holds for every field type, a checkbox with
   * options included. For any other origin nothing is a column. The decision
   * reads the stored data only; submitted data cannot create a column.
   *
   * @param array<string, mixed> $schema
   *   Decoded form schema.
   * @param array<string, array<string, mixed>> $fields
   *   Normalized schema fields keyed by id.
   * @param array<string, mixed> $original_data
   *   Existing stored application data.
   * @param string|null $origin
   *   The application's origin.
   *
   * @return list<array{id: ?string, fields: list<string>, members: list<string>, length: int}>
   *   Section id, its entry column ids, all its field ids and the stored
   *   number of entries (the length of its first column).
   */
  private function entrySections(array $schema, array $fields, array $original_data, ?string $origin): array {
    if ($origin !== 'bulk') {
      return [];
    }
    $sections = [];
    foreach (is_array($schema['sections'] ?? NULL) ? $schema['sections'] : [] as $section) {
      if (!is_array($section) || ($section['repeatable'] ?? FALSE) !== TRUE || !is_array($section['fields'] ?? NULL)) {
        continue;
      }
      $ids = [];
      $members = [];
      $length = NULL;
      foreach ($section['fields'] as $raw) {
        $field_id = is_array($raw) ? ($raw['id'] ?? NULL) : NULL;
        if (!is_string($field_id) || !isset($fields[$field_id])) {
          continue;
        }
        $members[] = $field_id;
        // Attachments are shared across the entries of a section.
        if ($this->isFileField($fields[$field_id])) {
          continue;
        }
        $stored = $original_data[$field_id] ?? NULL;
        if (!is_array($stored) || !array_is_list($stored)) {
          continue;
        }
        $ids[] = $field_id;
        $length ??= count($stored);
      }
      if ($length !== NULL) {
        $sections[] = [
          'id' => is_string($section['id'] ?? NULL) ? $section['id'] : NULL,
          'fields' => $ids,
          'members' => $members,
          'length' => $length,
        ];
      }
    }
    return $sections;
  }

  /**
   * Visibility of a section field that is no entry column.
   *
   * A file field (or a field stored flat) of a section with entries whose
   * condition points at a column of that section is visible if and only if
   * at least one entry meets the condition, each element compared as
   * fieldIsVisible() compares a value. That is batch intake's rule: a proof
   * of the section is needed once per member that meets its condition
   * (BulkFormProjection::proofs()). Every other condition is evaluated as
   * before.
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   * @param array<string, mixed> $data
   *   Application data.
   * @param array{id: ?string, fields: list<string>, members: list<string>, length: int}|null $section
   *   The field's section with entries, or NULL.
   */
  private function sectionFieldIsVisible(array $field, array $data, ?array $section): bool {
    $dependency = is_array($field['conditionalOn'] ?? NULL) ? ($field['conditionalOn']['fieldId'] ?? NULL) : NULL;
    if ($section === NULL || !is_string($dependency) || !in_array($dependency, $section['fields'], TRUE)) {
      return $this->fieldIsVisible($field, $data);
    }
    for ($index = 0; $index < $section['length']; $index++) {
      if ($this->fieldIsVisible($field, $this->entryData($data, $section['fields'], $index))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Validates one repeatable section stored as entries.
   *
   * @param string|null $section_id
   *   Section id, for messages.
   * @param list<string> $field_ids
   *   Entry column ids of the section (stored as lists).
   * @param int $length
   *   Stored number of entries.
   * @param array<string, array<string, mixed>> $fields
   *   Normalized schema fields keyed by id.
   * @param array<string, mixed> $data
   *   Submitted application data.
   * @param array<string, mixed> $original_data
   *   Existing stored application data.
   * @param bool $creating
   *   Whether all entries are new.
   * @param bool $staff
   *   Whether to return staff edit diagnostics.
   */
  private function validateEntrySection(?string $section_id, array $field_ids, int $length, array $fields, array $data, array $original_data, bool $creating, bool $staff): void {
    if ($creating && $length === 0) {
      foreach ($field_ids as $id) {
        if ($fields[$id]['required'] && $this->fieldIsVisible($fields[$id], $data)) {
          $this->validateFieldValue($fields[$id], NULL, $staff);
        }
      }
    }
    // Shape first: one value per entry, as many entries as stored.
    foreach ($field_ids as $field_id) {
      $value = $data[$field_id] ?? NULL;
      if (is_array($value) && array_is_list($value)) {
        if (count($value) !== $length) {
          throw new ApplicationDataValidationException(
            sprintf('Section "%s" must keep %d entries; field "%s" has %d.', $section_id, $length, $field_id, count($value)),
            $field_id, $section_id, NULL, 'length',
          );
        }
        continue;
      }
      // A scalar or a missing value would collapse the stored entries.
      throw new ApplicationDataValidationException(
        sprintf('Field "%s" of section "%s" must keep one value per entry.', $field_id, $section_id),
        $field_id, $section_id, NULL, 'type',
      );
    }

    for ($index = 0; $index < $length; $index++) {
      $entry = $this->entryData($data, $field_ids, $index);
      $stored_entry = $this->entryData($original_data, $field_ids, $index);
      foreach ($field_ids as $field_id) {
        try {
          $this->validateEntryElement($fields[$field_id], $entry[$field_id], $stored_entry[$field_id], $entry, $creating ? NULL : $stored_entry, $staff);
        }
        catch (ApplicationDataValidationException $exception) {
          throw new ApplicationDataValidationException(
            sprintf('Section "%s", entry %d: %s', $section_id, $index, $exception->getMessage()),
            $field_id, $section_id, $index, $exception->reason, $exception,
          );
        }
      }
    }
  }

  /**
   * The data one entry sees: top-level values, the section's own elements.
   *
   * @param array<string, mixed> $data
   *   Application data.
   * @param list<string> $field_ids
   *   Field ids of the section.
   * @param int $index
   *   Entry index.
   *
   * @return array<string, mixed>
   *   Data with each section field replaced by its element (NULL when the
   *   field holds no list or no such element).
   */
  private function entryData(array $data, array $field_ids, int $index): array {
    foreach ($field_ids as $field_id) {
      $value = $data[$field_id] ?? NULL;
      $data[$field_id] = is_array($value) && array_is_list($value) ? ($value[$index] ?? NULL) : NULL;
    }
    return $data;
  }

  /**
   * Validates one element of an entry column.
   *
   * The hidden-field rule of validate() per element, with an empty element
   * (NULL) in place of an absent value; a visible element is one value of
   * its field. A checkbox with options also accepts the single option
   * string batch intake stores per entry.
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   * @param mixed $element
   *   Submitted element.
   * @param mixed $stored_element
   *   Stored element.
   * @param array<string, mixed> $entry
   *   Submitted data as the entry sees it.
   * @param array<string, mixed>|null $stored_entry
   *   Stored data as the entry sees it, or NULL on create.
   * @param bool $staff
   *   Whether to return staff edit diagnostics.
   */
  private function validateEntryElement(array $field, mixed $element, mixed $stored_element, array $entry, ?array $stored_entry, bool $staff): void {
    $was_visible = $stored_entry !== NULL && $this->fieldIsVisible($field, $stored_entry);
    if (!$this->fieldIsVisible($field, $entry)) {
      if (!empty($field['serverComputed'])) {
        return;
      }
      if ($element === NULL) {
        if (!$was_visible && $stored_element !== NULL) {
          throw $this->fieldRefusal($field, 'hidden', 'Hidden field "%s" cannot be removed.');
        }
        return;
      }
      if ($was_visible || $stored_element === NULL || $this->stableJson($element) !== $this->stableJson($stored_element)) {
        throw $this->fieldRefusal($field, 'hidden', 'Hidden field "%s" cannot be changed.');
      }
      return;
    }
    if ($was_visible && $element === $stored_element) {
      return;
    }
    if ($this->isCheckboxGroup($field) && is_string($element) && trim($element) !== '') {
      $element = [$element];
    }
    $this->validateFieldValue($field, $element, $staff);
  }

  /**
   * Whether a field is a checkbox with options (its value is a list).
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   */
  private function isCheckboxGroup(array $field): bool {
    return ($field['type'] ?? NULL) === 'checkbox' && !empty($field['options']);
  }

  /**
   * Returns TRUE if a schema entity marks any field sensitive.
   */
  public function schemaHasSensitiveFields(FormSchemaInterface $schema_entity): bool {
    foreach ($this->schemaFields($this->decodeSchema($schema_entity)) as $field) {
      if ($this->isSensitiveSchemaField($field) || self::requiresFinancialProtection($field)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Decodes the referenced form schema JSON.
   *
   * @return array<string, mixed>
   *   Decoded form schema.
   */
  private function decodeSchema(FormSchemaInterface $schema_entity): array {
    $schema_json = $schema_entity->getSchema();
    if ($schema_json === NULL || trim($schema_json) === '') {
      throw new UnprocessableEntityHttpException('Application schema is empty.');
    }

    try {
      $schema = json_decode($schema_json, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new UnprocessableEntityHttpException('Application schema is not valid JSON.', $exception);
    }

    if (!is_array($schema) || array_is_list($schema)) {
      throw new UnprocessableEntityHttpException('Application schema must be a JSON object.');
    }
    return $schema;
  }

  /**
   * Returns TRUE when a schema field is marked sensitive.
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   */
  private function isSensitiveSchemaField(array $field): bool {
    $default_sensitive = $this->isFileField($field);
    if (!array_key_exists('sensitive', $field)) {
      return $default_sensitive;
    }

    $sensitive = $field['sensitive'];
    if (is_bool($sensitive)) {
      return $sensitive;
    }
    if (is_string($sensitive) || is_int($sensitive)) {
      $parsed = filter_var($sensitive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
      return $parsed ?? $default_sensitive;
    }
    return $default_sensitive;
  }

  /**
   * Returns schema fields keyed by safe field id.
   *
   * @param array<string, mixed> $schema
   *   Decoded form schema.
   *
   * @return array<string, array<string, mixed>>
   *   Schema fields.
   */
  private function schemaFields(array $schema): array {
    $fields_by_id = [];
    $public_ids = PublicFieldContract::publicFieldIds($schema['sections'] ?? NULL);
    $sections = $schema['sections'] ?? [];
    if (!is_array($sections)) {
      return $fields_by_id;
    }

    foreach ($sections as $section) {
      if (!is_array($section)) {
        continue;
      }
      $fields = $section['fields'] ?? [];
      if (!is_array($fields)) {
        continue;
      }
      foreach ($fields as $field) {
        if (!is_array($field)) {
          continue;
        }
        $field_id = $field['id'] ?? NULL;
        if (!is_string($field_id) || $field_id === '' || in_array($field_id, self::UNSAFE_DATA_KEYS, TRUE)) {
          throw new UnprocessableEntityHttpException('Application schema contains an invalid field id.');
        }
        $field['id'] = $field_id;
        $field['sectionId'] = is_string($section['id'] ?? NULL) ? $section['id'] : NULL;
        $normalized = $this->rules->normalizeField($field, $public_ids);
        if ($normalized === NULL) {
          throw new UnprocessableEntityHttpException('Application schema contains an invalid field type.');
        }
        $normalized['serverComputed'] = FALSE;
        $fields_by_id[$field_id] = $normalized + $field;
      }
    }

    // Visibility sees the same canonical numbers as public submissions.
    // Keep comparisons of old and new answers byte-for-byte independent.
    foreach ($fields_by_id as $id => $field) {
      $dependency = $field['conditionalOn']['fieldId'] ?? NULL;
      $fields_by_id[$id]['numericDependency'] = is_string($dependency)
        && ($fields_by_id[$dependency]['type'] ?? NULL) === 'number';
    }
    return $fields_by_id;
  }

  /**
   * Builds the field context used only for financial data protection.
   *
   * @param array<string, mixed> $field
   *   Raw schema field.
   */
  private static function buildFieldContext(array $field): string {
    $parts = [];
    foreach (['type', 'format', 'crm_key', 'id', 'label', 'placeholder'] as $key) {
      $value = $field[$key] ?? NULL;
      if (is_string($value) && trim($value) !== '') {
        $parts[] = $value;
      }
    }
    return strtolower(implode(' ', $parts));
  }

  /**
   * Checks whether a financial field must be protected at rest and on edit.
   */
  public static function requiresFinancialProtection(array $field): bool {
    $privacy = $field['privacy'] ?? NULL;
    return (in_array($field['type'] ?? NULL, ['text', 'textarea'], TRUE)
      && is_array($privacy) && ($privacy['kind'] ?? NULL) === 'financial')
      || self::financialFieldFormat($field) !== NULL;
  }

  /**
   * Detects financial formats without inferring one from classification.
   */
  private static function financialFieldFormat(array $field): ?string {
    $format = $field['format'] ?? NULL;
    if (is_string($format)) {
      $alias = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '', $format));
      if ($alias === 'iban') {
        return 'iban';
      }
      if (in_array($alias, ['taxid', 'steuerid', 'steueridentifikationsnummer'], TRUE)) {
        return 'tax_id';
      }
    }

    $context = (string) preg_replace('/[\s_-]+/u', ' ', self::buildFieldContext($field));
    if (($field['crm_key'] ?? NULL) === 'person.iban' || preg_match('/\biban\b/u', $context)) {
      return 'iban';
    }
    // Section 139b AO identifies the personal tax ID even if labelled as a
    // Steuernummer, which normally denotes a different identifier.
    $personal_tax_number = preg_match('/\bsteuer ?nummer\b/u', $context)
      && preg_match('/\b139 ?b ao\b/u', $context);
    if (($field['crm_key'] ?? NULL) === 'person.tax_id'
          || preg_match('/\b(steuer ?id|steuer(?:liche)? ?identifikationsnummer|identifikationsnummer|idnr|tax id)\b/u', $context)
          || $personal_tax_number
      ) {
      return 'tax_id';
    }
    return NULL;
  }

  /**
   * Ensures schema-unknown stored keys cannot be added, changed, or deleted.
   *
   * @param array<string, mixed> $data
   *   Submitted data.
   * @param array<string, mixed> $original_data
   *   Existing stored data.
   * @param array<string, bool> $schema_field_ids
   *   Known schema field IDs.
   */
  private function assertUnknownKeysPreserved(array $data, array $original_data, array $schema_field_ids): void {
    foreach ($original_data as $key => $value) {
      if (isset($schema_field_ids[$key])) {
        continue;
      }
      if (!array_key_exists($key, $data) || $this->stableJson($data[$key]) !== $this->stableJson($value)) {
        throw new ApplicationDataValidationException(sprintf('Unknown stored field "%s" cannot be changed.', $key), (string) $key, NULL, NULL, 'unknown');
      }
    }

    foreach ($data as $key => $value) {
      if (isset($schema_field_ids[$key])) {
        continue;
      }
      if (!array_key_exists($key, $original_data) || $this->stableJson($original_data[$key]) !== $this->stableJson($value)) {
        throw new ApplicationDataValidationException(sprintf('Unknown submitted field "%s" is not allowed.', $key), (string) $key, NULL, NULL, 'unknown');
      }
    }
  }

  /**
   * Returns TRUE when a field is visible for the provided data.
   *
   * @param array<string, mixed> $field
   *   Schema field.
   * @param array<string, mixed> $data
   *   Application data.
   */
  private function fieldIsVisible(array $field, array $data): bool {
    $condition = $field['conditionalOn'] ?? NULL;
    if (!is_array($condition)) {
      return TRUE;
    }

    $dependency_id = $condition['fieldId'] ?? NULL;
    if (!is_string($dependency_id) || $dependency_id === '' || in_array($dependency_id, self::UNSAFE_DATA_KEYS, TRUE)) {
      return TRUE;
    }

    if (!empty($field['numericDependency']) && isset($data[$dependency_id])) {
      $data[$dependency_id] = $this->rules->parsedValue(['type' => 'number'], $data[$dependency_id])['value'];
    }
    // The shared rule of every PHP evaluator (list operands, empty values).
    return FormValueParser::conditionMatches($condition, $data);
  }

  /**
   * Checks the declared upload type.
   */
  private function isFileField(array $field): bool {
    return ($field['type'] ?? NULL) === 'file';
  }

  /**
   * Validates a single visible schema field value.
   *
   * @param array<string, mixed> $field
   *   Schema field.
   * @param mixed $value
   *   Submitted field value.
   * @param bool $staff
   *   Whether to map public issues to the existing staff edit contract.
   */
  private function validateFieldValue(array $field, mixed $value, bool $staff = TRUE): void {
    $issue = $this->rules->fieldIssue($field, $value);
    if ($issue === NULL) {
      return;
    }
    if (!$staff) {
      throw $this->fieldRefusal($field, $issue, 'Invalid application field "%s".');
    }
    [$reason, $message] = match ($issue) {
      'required' => ['required', 'Required field "%s" is empty.'],
      'minLength' => ['length', 'Field "%s" is too short.'],
      'maxLength' => ['length', 'Field "%s" is too long.'],
      'pattern' => ['pattern', 'Field "%s" does not match the required pattern.'],
      'min' => ['min', 'Field "%s" is below the minimum.'],
      'max' => ['max', 'Field "%s" is above the maximum.'],
      'step' => ['step', 'Field "%s" does not match the required step.'],
      'option', 'options_missing' => $this->isCheckboxGroup($field) && !is_array($value)
        ? ['type', 'Field "%s" must be a list of options.']
        : ['option', 'Field "%s" contains an invalid option.'],
      'format' => is_string($value) && ($field['type'] === 'tel' || ($field['format'] ?? NULL) !== NULL)
        ? [
          'pattern',
          match ($field['type'] === 'tel' ? 'tel' : $field['format']) {
            'tel' => 'Field "%s" must be a valid phone number.',
            'postal_code' => 'Field "%s" must be a five-digit postal code.',
            'iban' => 'Field "%s" must be a valid IBAN.',
            'url' => 'Field "%s" must be a valid URL.',
            default => 'Field "%s" has an invalid format.',
          },
        ]
        : ['type', $this->typeMessage($field)],
      default => ['type', $this->typeMessage($field)],
    };
    throw $this->fieldRefusal($field, $reason, $message);
  }

  /**
   * Describes the expected field type without echoing the submitted value.
   */
  private function typeMessage(array $field): string {
    return match ($field['type']) {
      'number' => 'Field "%s" must be numeric.',
      'date' => 'Field "%s" must be an ISO date.',
      'email' => 'Field "%s" must be an email address.',
      'checkbox' => 'Field "%s" must be a boolean.',
      'address' => 'Field "%s" must be a structured address.',
      default => 'Field "%s" must be a string.',
    };
  }

  /**
   * Builds a field refusal with its existing legacy message.
   *
   * @param array<string, mixed> $field
   *   Normalized schema field.
   * @param string $reason
   *   Machine-readable refusal reason.
   * @param string $message
   *   Legacy message template with a placeholder for the field ID.
   */
  private function fieldRefusal(array $field, string $reason, string $message): ApplicationDataValidationException {
    $id = (string) $field['id'];
    return new ApplicationDataValidationException(sprintf($message, $id), $id, $field['sectionId'], NULL, $reason);
  }

  /**
   * Encodes a value for stable equality checks.
   */
  private function stableJson(mixed $value): string {
    try {
      return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
    catch (\JsonException) {
      return '';
    }
  }

  /**
   * Recursively checks nested arrays.
   *
   * @param array<mixed> $value
   *   Nested submitted value.
   */
  private function assertSafeNestedValue(array $value): void {
    foreach ($value as $key => $nested) {
      if (is_string($key) && in_array($key, ['__proto__', 'constructor', 'prototype'], TRUE)) {
        throw new BadRequestHttpException('Application data contains an invalid key.');
      }
      if (is_array($nested)) {
        $this->assertSafeNestedValue($nested);
      }
    }
  }

}
