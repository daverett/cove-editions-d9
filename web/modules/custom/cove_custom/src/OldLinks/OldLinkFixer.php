<?php

declare(strict_types=1);

namespace Drupal\cove_custom\OldLinks;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\node\NodeInterface;
use Drupal\pathauto\PathautoState;

/**
 * Points hard-coded links to old Pantheon servers at the live site.
 */
final class OldLinkFixer {

  /**
   * Text fields that hold the old links.
   */
  private const FIELDS = ['body', 'field_event2'];

  /**
   * Old URL prefix to new URL prefix, the most specific first.
   */
  private const REPLACEMENTS = [
    // The old dev site linked a copy saved with a "_0" suffix.
    'https://dev-cove-editions.pantheonsite.io/sites/default/files/2025-08/Instructions%20for%20Accessing%20and%20Annotating%20the%20COVE%20Edition%20of%20Mary%20Seacole_0.pdf' => '/sites/default/files/2025-08/Instructions%20for%20Accessing%20and%20Annotating%20the%20COVE%20Edition%20of%20Mary%20Seacole.pdf',
    'https://dev-cove-editions.pantheonsite.io/sites/default/files/' => '/sites/default/files/',
    'https://dev-cove-editions.pantheonsite.io/edition/end-passage' => '/edition/end-passage',
    'https://dev-cove-editions.pantheonsite.io/edition/let' => '/edition/let',
    'https://dev-cove-editions.pantheonsite.io/edition/herself' => '/edition/herself',
    'http://dev-rc-distro.pantheonsite.io//sites/default/files/' => '/sites/default/files/',
    // Wikimedia files that were saved behind the old server address.
    'http://dev-rc-distro.pantheonsite.io/http://upload.wikimedia.org/' => 'https://upload.wikimedia.org/',
    'http://dev-rc-distro.pantheonsite.io/content/feedback' => '/form/feedback',
    'http://live-rc-distro.pantheonsite.io/chronologies/italian-giltwood-and-walnut-four-poster-bedstead-17th-century' => '/content/italian-giltwood-and-walnut-four-poster-bedstead-17th-century',
    'http://live-rc-distro.pantheonsite.io/chronologies/grotesque-two-putti-gobelins-manufactory-1705-1713' => '/content/grotesque-two-putti-gobelins-manufactory-1705-1713',
    'http://dev-rc-distro.pantheon.io/user' => '/user',
    // Old FAQ page, now the annotators FAQ.
    'http://dev-rc-distro.pantheon.io/faq' => '/content/faqs-cove-annotators',
  ];

  /**
   * Domains of the old Pantheon servers.
   */
  private const OLD_DOMAINS = ['pantheonsite.io', 'pantheon.io'];

  /**
   * Account the new revisions are attributed to (site administrator).
   */
  private const REVISION_USER_ID = 1;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityFieldManagerInterface $entityFieldManager,
    private readonly TimeInterface $time,
    private readonly Connection $database,
    private readonly KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Replaces the old links in the current revision of each node.
   *
   * @param bool $dry_run
   *   Count the changes without saving anything.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(bool $dry_run): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $report = [];
    $changed_nodes = 0;
    $replaced = 0;
    $left = [];
    $properties = $this->textProperties();
    foreach ($this->nodeIds($properties) as $nid) {
      $node = $storage->load($nid);
      if (!$node instanceof NodeInterface) {
        throw new \RuntimeException("Node $nid could not be loaded.");
      }
      $node_replaced = 0;
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $translation = $node->getTranslation($langcode);
        foreach (self::FIELDS as $field_name) {
          if (!$translation->hasField($field_name)) {
            continue;
          }
          foreach ($translation->get($field_name) as $item) {
            foreach ($properties[$field_name] as $property) {
              $text = $item->get($property)->getValue();
              if (!is_string($text) || !$this->hasOldDomain($text)) {
                continue;
              }
              [$new_text, $count] = $this->replace($text);
              $left += $this->oldUrls($new_text);
              if ($count > 0) {
                $item->set($property, $new_text);
                $node_replaced += $count;
              }
            }
          }
        }
      }
      if ($node_replaced > 0) {
        $changed_nodes++;
        $replaced += $node_replaced;
        $report[] = sprintf('Node %d "%s": %d link(s).', $nid, $node->label() ?? '(no title)', $node_replaced);
        if (!$dry_run) {
          $this->save($node);
        }
      }
      // Drops the loaded node, changed or not, so a dry run keeps nothing.
      $storage->resetCache([$nid]);
    }
    $report[] = sprintf('%s %d link(s) in %d node(s).', $dry_run ? 'Would replace' : 'Replaced', $replaced, $changed_nodes);
    $report[] = sprintf('%d distinct link(s) to old servers left untouched.', count($left));
    $hosts = array_count_values($left);
    ksort($hosts);
    foreach ($hosts as $host => $links) {
      $report[] = sprintf('  %s: %d', $host, $links);
    }
    return $report;
  }

  /**
   * Returns the ids of the nodes whose text mentions an old server.
   *
   * @param array<string, string[]> $properties
   *   Text properties, keyed by field name.
   *
   * @return int[]
   *   Node ids, ascending.
   */
  private function nodeIds(array $properties): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = [];
    foreach (self::FIELDS as $field_name) {
      $query = $storage->getQuery()->accessCheck(FALSE);
      $or = $query->orConditionGroup();
      foreach ($properties[$field_name] as $property) {
        foreach (self::OLD_DOMAINS as $domain) {
          $or->condition("$field_name.$property", '%' . $domain . '%', 'LIKE');
        }
      }
      foreach ($query->condition($or)->execute() as $id) {
        $ids[(int) $id] = (int) $id;
      }
    }
    ksort($ids);
    return array_values($ids);
  }

  /**
   * Returns the text properties of each field: value, and summary if any.
   *
   * @return array<string, string[]>
   *   Property names, keyed by field name.
   */
  private function textProperties(): array {
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('node');
    $properties = [];
    foreach (self::FIELDS as $field_name) {
      if (!isset($definitions[$field_name])) {
        throw new \RuntimeException("Field $field_name does not exist on nodes.");
      }
      $properties[$field_name] = ['value'];
      if ($definitions[$field_name]->getPropertyDefinition('summary') !== NULL) {
        $properties[$field_name][] = 'summary';
      }
    }
    return $properties;
  }

  /**
   * Applies the replacements, also in JSON-escaped text (annotation data).
   *
   * @return array{0: string, 1: int}
   *   The new text and the number of replacements.
   */
  private function replace(string $text): array {
    $total = 0;
    foreach (self::REPLACEMENTS as $old => $new) {
      foreach ([[$old, $new], [str_replace('/', '\/', $old), str_replace('/', '\/', $new)]] as [$search, $replace]) {
        $text = str_replace($search, $replace, $text, $count);
        $total += $count;
      }
    }
    return [$text, $total];
  }

  /**
   * Tells whether a text mentions an old Pantheon domain, in any case.
   *
   * Case-insensitive like the LIKE query, so no matched node is skipped.
   */
  private function hasOldDomain(string $text): bool {
    foreach (self::OLD_DOMAINS as $domain) {
      if (stripos($text, $domain) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the old-server URLs still in a text, JSON escaping removed.
   *
   * @return array<string, string>
   *   Hosts, keyed by URL.
   */
  private function oldUrls(string $text): array {
    $domains = implode('|', array_map(fn(string $domain): string => preg_quote($domain, '#'), self::OLD_DOMAINS));
    // Optional scheme and any number of host labels: the report misses none.
    $found = preg_match_all('#(?:https?:)?//([a-z0-9.-]+\.(?:' . $domains . '))[^\s"\'<>\\\\]*#i', str_replace('\/', '/', $text), $matches);
    if ($found === FALSE) {
      throw new \RuntimeException('Could not search the text for old links: ' . preg_last_error_msg());
    }
    return array_combine($matches[0], array_map('strtolower', $matches[1]));
  }

  /**
   * Saves the node as a new revision, keeping its alias and changed date.
   */
  private function save(NodeInterface $node): void {
    $nid = (int) $node->id();
    $changed = [];
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $timestamp = $node->getTranslation($langcode)->getChangedTime();
      if (!is_numeric($timestamp)) {
        throw new \RuntimeException("Node $nid ($langcode) has no changed date.");
      }
      $changed[$langcode] = (int) $timestamp;
    }
    $pathauto_states = $this->keyValueFactory->get('pathauto_state.node');
    $pathauto_key = (string) PathautoState::getPathautoStateKey($nid);
    $pathauto_state = $pathauto_states->get($pathauto_key);

    $transaction = $this->database->startTransaction();
    try {
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage('COVE-103: links to old Pantheon servers pointed at the live site.');
      $node->setRevisionCreationTime($this->time->getRequestTime());
      $node->setRevisionUserId(self::REVISION_USER_ID);
      if ($node->hasField('path')) {
        $path = $node->get('path')->first();
        if ($path === NULL) {
          throw new \RuntimeException("Node $nid has no path item.");
        }
        // Keeps the current URL alias: pathauto would otherwise regenerate it.
        $path->set('pathauto', PathautoState::SKIP);
      }
      $node->save();

      // Pathauto stores the skip for good: put the node's own setting back.
      if ($pathauto_state === NULL) {
        $pathauto_states->delete($pathauto_key);
      }
      else {
        $pathauto_states->set($pathauto_key, $pathauto_state);
      }
      // Drupal 10 sets "changed" on every save, even when syncing. The front
      // page slider sorts on it, so a technical fix must not move content.
      $revision_id = $node->getRevisionId();
      foreach ($changed as $langcode => $timestamp) {
        // MySQL counts matched rows here, so anything but 1 means a wrong key.
        $rows = $this->database->update('node_field_data')
          ->fields(['changed' => $timestamp])
          ->condition('nid', $nid)
          ->condition('langcode', $langcode)
          ->execute();
        $revision_rows = $this->database->update('node_field_revision')
          ->fields(['changed' => $timestamp])
          ->condition('vid', $revision_id)
          ->condition('langcode', $langcode)
          ->execute();
        if ($rows !== 1 || $revision_rows !== 1) {
          throw new \RuntimeException("Node $nid ($langcode): could not restore the changed date.");
        }
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);
    // Core delays the save's cache tag invalidation to the commit, after the
    // date fix, so only the entity cache is left to clear.
    $this->entityTypeManager->getStorage('node')->resetCache([$nid]);
  }

}
