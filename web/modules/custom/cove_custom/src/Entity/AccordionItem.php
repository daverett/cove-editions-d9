<?php

declare(strict_types=1);

namespace Drupal\cove_custom\Entity;

use Drupal\paragraphs\Entity\Paragraph;

/**
 * Summary shows the question because Paragraphs omits long plain text fields.
 */
final class AccordionItem extends Paragraph {

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $options
   *   Summary options, see the parent method.
   *
   * @return array<string, mixed>
   *   Summary items keyed by section.
   */
  public function getSummaryItems(array $options = []): array {
    $summary = parent::getSummaryItems($options);
    $question = trim((string) $this->get('field_question')->value);
    if ($question !== '') {
      $summary['content'] = [$question];
    }
    return $summary;
  }

}
