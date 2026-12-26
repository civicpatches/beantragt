<?php

declare(strict_types=1);

namespace Drupal\beantragt_group\Service;

/**
 * Validates staff case layouts, including sections absent in the open build.
 */
final class CaseLayout implements JurisdictionConfigSectionValidatorInterface {

  /**
   * Stable section IDs shared with the casework frontend.
   */
  public const SECTIONS = [
    'attachments', 'agent', 'data', 'messages', 'deadline', 'assignment',
    'status_history', 'crm', 'docgen', 'delivery', 'transfers',
    'supplements', 'responses',
  ];

  /**
   * Accepts a complete 13-section layout or a legacy 12-section layout.
   */
  public static function valid(mixed $layout): bool {
    if (!is_array($layout) || count($layout) !== 3
      || ($layout['version'] ?? NULL) !== 1
      || !isset($layout['left'], $layout['right'])
      || !is_array($layout['left']) || !is_array($layout['right'])
      || !array_is_list($layout['left']) || !array_is_list($layout['right'])) {
      return FALSE;
    }
    $ids = array_merge($layout['left'], $layout['right']);
    foreach ($ids as $id) {
      if (!is_string($id) || !in_array($id, self::SECTIONS, TRUE)) {
        return FALSE;
      }
    }
    $unique = array_unique($ids);
    if (count($unique) !== count($ids)) {
      return FALSE;
    }
    if (count($ids) === count(self::SECTIONS)) {
      return TRUE;
    }
    return count($ids) === count(self::SECTIONS) - 1 && !in_array('agent', $unique, TRUE);
  }

  /**
   * Inserts the optional agent section directly after attachments when absent.
   *
   * @param array{version: int, left: string[], right: string[]} $layout
   *   A validated 12- or 13-section layout.
   *
   * @return array{version: int, left: string[], right: string[]}
   *   Normalized 13-section layout.
   */
  public static function normalize(array $layout): array {
    $left = array_values($layout['left']);
    $right = array_values($layout['right']);
    if (!in_array('agent', $left, TRUE) && !in_array('agent', $right, TRUE)) {
      $left_attachments = array_search('attachments', $left, TRUE);
      if (is_int($left_attachments)) {
        array_splice($left, $left_attachments + 1, 0, ['agent']);
      }
      else {
        $right_attachments = array_search('attachments', $right, TRUE);
        if (is_int($right_attachments)) {
          array_splice($right, $right_attachments + 1, 0, ['agent']);
        }
        else {
          array_unshift($left, 'agent');
        }
      }
    }
    return [
      'version' => 1,
      'left' => $left,
      'right' => $right,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function sectionName(): string {
    return 'staffForms';
  }

  /**
   * {@inheritdoc}
   */
  public function validateSection(array $section): array {
    if ($section === [] || array_diff(array_keys($section), ['caseLayouts', 'eventRailMode']) !== []
      || (array_key_exists('eventRailMode', $section) && !EventRailMode::valid($section['eventRailMode']))
      || (array_key_exists('caseLayouts', $section) && !is_array($section['caseLayouts']))) {
      return ['Invalid staff form settings.'];
    }
    foreach ($section['caseLayouts'] ?? [] as $workspace_id => $layout) {
      if (!ctype_digit((string) $workspace_id) || (int) $workspace_id <= 0 || !self::valid($layout)) {
        return ['Invalid workspace case layout.'];
      }
    }
    return [];
  }

}
