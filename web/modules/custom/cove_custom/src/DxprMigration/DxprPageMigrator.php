<?php

declare(strict_types=1);

namespace Drupal\cove_custom\DxprMigration;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\State\StateInterface;
use Drupal\link\LinkItemInterface;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\pathauto\PathautoState;

/**
 * Rebuilds the DXPR pages as landing pages and switches the site to them.
 *
 * All writes happen in one transaction, so the site is never half migrated,
 * except the remote video media: it is created before (oEmbed fetch) and
 * reused by the next run.
 */
final class DxprPageMigrator {

  /**
   * State key that records the switch, used by the rollback.
   */
  public const STATE_KEY = 'cove_custom.dxpr_migration';

  /**
   * Aliases left over from old content, deleted with the switch.
   */
  private const STALE_ALIASES = [
    '/chronologies/elizabeth-eleanor-siddal',
    '/chronologies/christina-rossetti-and-fallen-women',
  ];

  /**
   * Media created or reused during the run, keyed by file uri.
   *
   * @var array<string, \Drupal\media\MediaInterface>
   */
  private array $mediaByUri = [];

  /**
   * Remote video media resolved before the transaction, keyed by URL.
   *
   * @var array<string, \Drupal\media\MediaInterface|null>
   */
  private array $videos = [];

  /**
   * Whether the current run is a dry run (videos are not created then).
   */
  private bool $dryRun = FALSE;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly FileSystemInterface $fileSystem,
    private readonly DxprPageParser $parser,
  ) {}

  /**
   * Tells whether the switch to the landing pages is recorded.
   */
  public function isMigrated(): bool {
    return is_array($this->state->get(self::STATE_KEY));
  }

  /**
   * Builds the landing pages and switches aliases, menus and front page.
   *
   * @param bool $dry_run
   *   Runs every write in a transaction that is always rolled back.
   *
   * @return string[]
   *   Report lines.
   *
   * @throws \Drupal\cove_custom\DxprMigration\DxprMigrationException
   *   When a page cannot be migrated; nothing is written then.
   */
  public function migrate(bool $dry_run = FALSE): array {
    if ($this->isMigrated()) {
      return ['Already migrated, nothing to do.'];
    }
    $node_storage = $this->entityTypeManager->getStorage('node');
    foreach (DxprPageParser::PAGES as $page) {
      if ($node_storage->loadByProperties(['uuid' => $page['uuid']]) !== []) {
        throw new DxprMigrationException("Landing page {$page['uuid']} exists but no switch is recorded. Check it by hand.");
      }
    }
    $plan = $this->plan();
    $report = $dry_run ? ['DRY RUN, nothing is written.'] : [];
    foreach ($this->collectImageUris($plan) as $uri) {
      $file = $this->loadFileByUri($uri);
      if ($file === NULL) {
        $report[] = "File to register from disk: $uri";
      }
      elseif ($this->findPublishedMedia($file) === NULL) {
        $report[] = "Image media to create for: $uri";
      }
    }
    // Saving a remote video fetches YouTube, so it happens before the
    // transaction and never in a dry run.
    $this->dryRun = $dry_run;
    $this->videos = [];
    foreach ($this->collectVideoUrls($plan) as $url) {
      $this->videos[$url] = $this->findRemoteVideo($url);
      if ($this->videos[$url] === NULL) {
        $report[] = "Remote video media to create (fetches YouTube): $url";
        if (!$dry_run) {
          $this->videos[$url] = $this->createRemoteVideo($url);
        }
      }
    }

    $transaction = $this->database->startTransaction();
    try {
      $record = [
        'nodes' => [],
        'new_revisions' => [],
        'new_changed' => [],
        'status' => [],
        'pathauto' => [],
        'aliases' => [],
        'deleted_aliases' => [],
        'menu_links' => [],
        'front' => NULL,
      ];
      foreach ($plan as $old_nid => $page) {
        $new = $this->createLandingPage($page['node'], $page['uuid'], $page['components']);
        $record['nodes'][$old_nid] = (int) $new->id();
        $record['new_revisions'][$old_nid] = (int) $new->getRevisionId();
        $record['new_changed'][$old_nid] = $new->getChangedTime();
        $report[] = sprintf('%s: node %d rebuilt as node %d.', $new->label(), $old_nid, $new->id());
      }
      $report = array_merge($report, $this->switchToNewPages($record));
      if ($dry_run) {
        $transaction->rollBack();
        $this->mediaByUri = [];
        return $report;
      }
      $this->state->set(self::STATE_KEY, $record);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      $this->mediaByUri = [];
      throw $e;
    }
    return $report;
  }

  /**
   * Puts the old DXPR pages back and deletes the landing pages.
   *
   * Media and files created by the migration are kept, the next run reuses
   * them.
   *
   * @param bool $force
   *   Deletes the landing pages even if they were edited after the migration.
   *
   * @return string[]
   *   Report lines.
   *
   * @throws \Drupal\cove_custom\DxprMigration\DxprMigrationException
   *   When the record is invalid, a page was edited without --force, or an
   *   old page is gone.
   */
  public function rollback(bool $force = FALSE): array {
    $record = $this->state->get(self::STATE_KEY);
    if (!is_array($record)) {
      return ['Nothing to roll back.'];
    }
    $this->assertValidRecord($record);
    $node_storage = $this->entityTypeManager->getStorage('node');
    $edited = [];
    foreach ($record['nodes'] as $old_nid => $new_nid) {
      $new = $node_storage->load($new_nid);
      if (!$new instanceof NodeInterface) {
        continue;
      }
      // The changed time also catches edits saved without a new revision.
      if ((int) $new->getRevisionId() !== $record['new_revisions'][$old_nid] || $new->getChangedTime() !== $record['new_changed'][$old_nid]) {
        $edited[] = $new_nid;
      }
    }
    if ($edited !== [] && !$force) {
      throw new DxprMigrationException('Landing pages edited since the migration: ' . implode(', ', $edited) . '. Their changes would be lost, use --force to roll back anyway.');
    }

    $report = [];
    $alias_storage = $this->entityTypeManager->getStorage('path_alias');
    $menu_storage = $this->entityTypeManager->getStorage('menu_link_content');
    $transaction = $this->database->startTransaction();
    try {
      foreach ($record['aliases'] as $alias_id => $old_path) {
        $alias = $alias_storage->load($alias_id);
        if ($alias === NULL) {
          $report[] = "Alias $alias_id no longer exists, not restored.";
          continue;
        }
        $alias->setPath($old_path)->save();
      }
      foreach ($record['deleted_aliases'] as $values) {
        $alias_storage->create($values)->save();
      }
      foreach ($record['menu_links'] as $link_id => $old_uri) {
        $link = $menu_storage->load($link_id);
        if (!$link instanceof MenuLinkContentInterface) {
          $report[] = "Menu link $link_id no longer exists, not restored.";
          continue;
        }
        $link->set('link', ['uri' => $old_uri] + $this->linkValue($link))->save();
      }
      if ($record['front'] !== NULL) {
        $this->configFactory->getEditable('system.site')->set('page.front', $record['front'])->save();
      }
      foreach ($record['nodes'] as $old_nid => $new_nid) {
        $old = $node_storage->load($old_nid);
        if (!$old instanceof NodeInterface) {
          throw new DxprMigrationException("Old node $old_nid is gone, cannot roll back.");
        }
        // Restored after the aliases, so pathauto finds them in place.
        $old->set('path', ['pathauto' => $record['pathauto'][$old_nid]]);
        if ($record['status'][$old_nid]) {
          $old->setPublished();
        }
        else {
          $old->setUnpublished();
        }
        $old->setNewRevision(TRUE);
        $old->setRevisionLogMessage('COVE-99 Rollback of the landing page migration.');
        $old->save();
        $new = $node_storage->load($new_nid);
        if ($new === NULL) {
          $report[] = "Landing page $new_nid no longer exists, nothing to delete.";
          continue;
        }
        // Also deletes any menu link added to it after the migration.
        $new->delete();
      }
      $this->state->delete(self::STATE_KEY);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $report[] = sprintf('Rolled back %d pages.', count($record['nodes']));
    return $report;
  }

  /**
   * Loads and parses every page.
   *
   * @return array<int, array{node: \Drupal\node\NodeInterface, uuid: string, components: array<int, array<string, mixed>>}>
   *   The pages, keyed by old node id.
   */
  private function plan(): array {
    $plan = [];
    foreach (DxprPageParser::PAGES as $nid => $page) {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$node instanceof NodeInterface || $node->bundle() !== 'drag_and_drop_page') {
        throw new DxprMigrationException("Node $nid is not a DXPR page.");
      }
      $body = (string) $node->get('body')->value;
      $plan[$nid] = [
        'node' => $node,
        'uuid' => $page['uuid'],
        'components' => $this->parser->parse($page['key'], $body),
      ];
    }
    $this->assertNoOtherDxprPage();
    return $plan;
  }

  /**
   * Fails when a published DXPR page exists that this migration ignores.
   */
  private function assertNoOtherDxprPage(): void {
    $others = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'drag_and_drop_page')
      ->condition('status', 1)
      ->condition('nid', array_keys(DxprPageParser::PAGES), 'NOT IN')
      ->execute();
    if ($others !== []) {
      throw new DxprMigrationException('Other published DXPR pages exist: ' . implode(', ', $others) . '.');
    }
  }

  /**
   * Creates the landing page of one old node.
   *
   * @param \Drupal\node\NodeInterface $old
   *   The DXPR node.
   * @param string $uuid
   *   The fixed uuid of the new node.
   * @param array<int, array<string, mixed>> $components
   *   The component specs.
   */
  private function createLandingPage(NodeInterface $old, string $uuid, array $components): NodeInterface {
    $paragraphs = [];
    foreach ($components as $component) {
      $paragraphs[] = $this->createParagraph($component);
    }
    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'landing_page',
      'uuid' => $uuid,
      'title' => $old->label(),
      'uid' => $old->getOwnerId(),
      'revision_uid' => $old->getOwnerId(),
      'status' => 1,
      'langcode' => $old->language()->getId(),
      'field_components' => array_map(static fn(ParagraphInterface $p): array => [
        'target_id' => $p->id(),
        'target_revision_id' => $p->getRevisionId(),
      ], $paragraphs),
      'path' => ['pathauto' => PathautoState::SKIP],
    ]);
    assert($node instanceof NodeInterface);
    $node->setRevisionLogMessage(sprintf('COVE-99 Migrated from the DXPR page node %d.', $old->id()));
    $node->save();
    return $node;
  }

  /**
   * Creates and saves the paragraph of one component spec.
   *
   * @param array<string, mixed> $spec
   *   The component spec.
   */
  private function createParagraph(array $spec): ParagraphInterface {
    $values = ['type' => $spec['type']];
    switch ($spec['type']) {
      case 'hero':
        $values += [
          'field_title' => $spec['title'],
          'field_text' => ['value' => $spec['text'], 'format' => 'full_html'],
          'field_media' => $this->mediaFor($spec['image'])->id(),
          'field_height' => $spec['height'],
          'field_parallax' => $spec['parallax'],
        ];
        break;

      case 'text':
        $values += [
          'field_text' => ['value' => $spec['html'], 'format' => 'full_html'],
          'field_alignment' => 'left',
          'field_background' => $spec['background'],
        ];
        break;

      case 'video':
        if (!array_key_exists($spec['url'], $this->videos)) {
          throw new DxprMigrationException("Video {$spec['url']} was not resolved before the transaction.");
        }
        $video = $this->videos[$spec['url']];
        if ($video === NULL && !$this->dryRun) {
          throw new DxprMigrationException("No media for video {$spec['url']}.");
        }
        // NULL only in a dry run, where the video media is not created.
        $values['field_video'] = $video?->id();
        break;

      case 'embed':
        $values += [
          'field_embed' => $spec['embed'],
          'field_title' => $spec['title'] ?: NULL,
          'field_text' => $spec['intro'] !== '' ? ['value' => $spec['intro'], 'format' => 'full_html'] : NULL,
          'field_background' => $spec['background'],
        ];
        break;

      case 'grid':
        $items = [];
        foreach ($spec['items'] as $item) {
          $items[] = $this->saveParagraph([
            'type' => 'grid_item',
            'field_title' => $item['title'],
            'field_text' => isset($item['text']) ? ['value' => $item['text'], 'format' => 'full_html'] : NULL,
            'field_media' => $this->mediaFor($item['image'])->id(),
            'field_link' => $item['link'],
          ]);
        }
        $values += [
          'field_columns' => $spec['columns'],
          'field_background' => $spec['background'],
          'field_items' => $this->references($items),
        ];
        break;

      case 'title_image_list':
      case 'logo_list':
        $item_type = $spec['type'] === 'logo_list' ? 'logo_item' : 'title_image_item';
        $items = [];
        foreach ($spec['items'] as $item) {
          $items[] = $this->saveParagraph([
            'type' => $item_type,
            'field_title' => $item['title'] ?? NULL,
            'field_media' => $this->mediaFor($item['image'])->id(),
            'field_link' => $item['link'],
          ]);
        }
        $values += [
          'field_columns' => $spec['columns'] ?? NULL,
          'field_background' => $spec['background'],
          'field_items' => $this->references($items),
        ];
        break;

      case 'accordion':
        $items = [];
        foreach ($spec['items'] as $item) {
          $items[] = $this->saveParagraph([
            'type' => 'accordion_item',
            'field_question' => $item['question'],
            'field_text' => ['value' => $item['answer'], 'format' => 'full_html'],
          ]);
        }
        $values['field_items'] = $this->references($items);
        break;

      default:
        throw new DxprMigrationException("Unknown component type {$spec['type']}.");
    }
    return $this->saveParagraph($values);
  }

  /**
   * Creates and saves a paragraph from field values, empty values left out.
   *
   * @param array<string, mixed> $values
   *   The values, with the bundle in "type".
   */
  private function saveParagraph(array $values): ParagraphInterface {
    $values = array_filter($values, static fn($value): bool => $value !== NULL);
    $paragraph = $this->entityTypeManager->getStorage('paragraph')->create($values);
    assert($paragraph instanceof ParagraphInterface);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Returns entity_reference_revisions values for saved paragraphs.
   *
   * @param \Drupal\paragraphs\ParagraphInterface[] $paragraphs
   *   The paragraphs.
   *
   * @return array<int, array{target_id: int|string|null, target_revision_id: int|string|null}>
   *   The field values.
   */
  private function references(array $paragraphs): array {
    return array_map(static fn(ParagraphInterface $p): array => [
      'target_id' => $p->id(),
      'target_revision_id' => $p->getRevisionId(),
    ], $paragraphs);
  }

  /**
   * Returns a published image media for a file, created when needed.
   *
   * @param array{uri: string, alt: string} $image
   *   The image spec.
   */
  private function mediaFor(array $image): MediaInterface {
    if (isset($this->mediaByUri[$image['uri']])) {
      return $this->mediaByUri[$image['uri']];
    }
    $file = $this->loadFileByUri($image['uri']) ?? $this->createFileFromDisk($image['uri']);
    $media = $this->findPublishedMedia($file);
    if ($media === NULL) {
      $alt = $image['alt'];
      if ($alt === '') {
        throw new DxprMigrationException("No alt text for {$image['uri']}.");
      }
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => 'image',
        'name' => $alt,
        'uid' => 1,
        'status' => 1,
        'field_media_image' => ['target_id' => $file->id(), 'alt' => $alt],
      ]);
      assert($media instanceof MediaInterface);
      $media->save();
    }
    return $this->mediaByUri[$image['uri']] = $media;
  }

  /**
   * Returns the published remote video media of a URL, if any.
   */
  private function findRemoteVideo(string $url): ?MediaInterface {
    $existing = $this->entityTypeManager->getStorage('media')->loadByProperties([
      'bundle' => 'remote_video',
      'field_media_oembed_video' => $url,
      'status' => 1,
    ]);
    $media = reset($existing);
    return $media instanceof MediaInterface ? $media : NULL;
  }

  /**
   * Creates the remote video media of a URL; saving fetches YouTube.
   */
  private function createRemoteVideo(string $url): MediaInterface {
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => 'remote_video',
      'name' => 'COVE instructional video',
      'uid' => 1,
      'status' => 1,
      'field_media_oembed_video' => $url,
    ]);
    assert($media instanceof MediaInterface);
    $media->save();
    return $media;
  }

  /**
   * Returns the managed file of a uri, if any.
   */
  private function loadFileByUri(string $uri): ?FileInterface {
    $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
    $file = reset($files);
    return $file instanceof FileInterface ? $file : NULL;
  }

  /**
   * Registers a file that exists on disk but not in file_managed.
   */
  private function createFileFromDisk(string $uri): FileInterface {
    $real_path = $this->fileSystem->realpath($uri);
    if ($real_path === FALSE || !is_file($real_path)) {
      throw new DxprMigrationException("Image file missing on disk: $uri");
    }
    $file = $this->entityTypeManager->getStorage('file')->create([
      'uri' => $uri,
      'filename' => basename($uri),
      'uid' => 1,
      'status' => 1,
    ]);
    assert($file instanceof FileInterface);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Returns a published image media with an alt text using a file, if any.
   *
   * An unpublished media would show nothing to anonymous visitors.
   */
  private function findPublishedMedia(FileInterface $file): ?MediaInterface {
    $media = $this->entityTypeManager->getStorage('media')->loadByProperties([
      'bundle' => 'image',
      'field_media_image' => $file->id(),
      'status' => 1,
    ]);
    foreach ($media as $candidate) {
      if (!$candidate instanceof MediaInterface) {
        continue;
      }
      $image = $candidate->get('field_media_image')->first();
      if ($image instanceof FieldItemInterface && trim((string) $image->get('alt')->getValue()) !== '') {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Returns every image uri used by the pages.
   *
   * @param array<int, array<string, mixed>> $plan
   *   The parsed pages.
   *
   * @return string[]
   *   The file uris.
   */
  private function collectImageUris(array $plan): array {
    $uris = [];
    foreach ($plan as $page) {
      foreach ($page['components'] as $component) {
        if (isset($component['image'])) {
          $uris[] = $component['image']['uri'];
        }
        foreach ($component['items'] ?? [] as $item) {
          if (isset($item['image'])) {
            $uris[] = $item['image']['uri'];
          }
        }
      }
    }
    return array_values(array_unique($uris));
  }

  /**
   * Returns every remote video URL used by the pages.
   *
   * @param array<int, array<string, mixed>> $plan
   *   The parsed pages.
   *
   * @return string[]
   *   The video URLs.
   */
  private function collectVideoUrls(array $plan): array {
    $urls = [];
    foreach ($plan as $page) {
      foreach ($page['components'] as $component) {
        if ($component['type'] === 'video') {
          $urls[] = $component['url'];
        }
      }
    }
    return array_values(array_unique($urls));
  }

  /**
   * Moves aliases, menu links and the front page to the new nodes.
   *
   * @param array<string, mixed> $record
   *   The switch record, filled in for the rollback.
   *
   * @return string[]
   *   Report lines.
   */
  private function switchToNewPages(array &$record): array {
    $report = [];
    $node_storage = $this->entityTypeManager->getStorage('node');
    $alias_storage = $this->entityTypeManager->getStorage('path_alias');

    foreach ($record['nodes'] as $old_nid => $new_nid) {
      $old = $node_storage->load($old_nid);
      if (!$old instanceof NodeInterface) {
        throw new DxprMigrationException("Node $old_nid disappeared during the migration.");
      }
      $path = $old->get('path')->first();
      if (!$path instanceof FieldItemInterface) {
        throw new DxprMigrationException("Node $old_nid has no path item.");
      }
      $record['pathauto'][$old_nid] = (int) $path->get('pathauto')->getValue();
      $record['status'][$old_nid] = $old->isPublished();
      // Unpublishing would otherwise let pathauto rebuild the old alias.
      $old->set('path', ['pathauto' => PathautoState::SKIP]);
      $old->setUnpublished();
      $old->setNewRevision(TRUE);
      $old->setRevisionLogMessage(sprintf('COVE-99 Replaced by the landing page node %d.', $new_nid));
      $old->save();

      foreach ($alias_storage->loadByProperties(['path' => "/node/$old_nid"]) as $alias) {
        if (in_array($alias->getAlias(), self::STALE_ALIASES, TRUE)) {
          $record['deleted_aliases'][] = [
            'path' => $alias->getPath(),
            'alias' => $alias->getAlias(),
            'langcode' => $alias->language()->getId(),
          ];
          $alias->delete();
          $report[] = "Stale alias {$alias->getAlias()} deleted.";
          continue;
        }
        $record['aliases'][(int) $alias->id()] = $alias->getPath();
        $alias->setPath("/node/$new_nid")->save();
        $report[] = "Alias {$alias->getAlias()} moved to node $new_nid.";
      }
    }

    $menu_storage = $this->entityTypeManager->getStorage('menu_link_content');
    foreach ($record['nodes'] as $old_nid => $new_nid) {
      $ids = $menu_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('link.uri', [
          "entity:node/$old_nid",
          "internal:/node/$old_nid",
          "route:entity.node.canonical;node=$old_nid",
        ], 'IN')
        ->execute();
      foreach ($menu_storage->loadMultiple($ids) as $link) {
        if (!$link instanceof MenuLinkContentInterface) {
          throw new DxprMigrationException("Entity {$link->id()} is not a menu link.");
        }
        $value = $this->linkValue($link);
        $record['menu_links'][(int) $link->id()] = $value['uri'];
        $link->set('link', ['uri' => "entity:node/$new_nid"] + $value)->save();
        $report[] = "Menu link \"{$link->label()}\" repointed to node $new_nid.";
      }
    }

    $site = $this->configFactory->getEditable('system.site');
    $front = (string) $site->get('page.front');
    if (preg_match('#^/node/(\d+)$#', $front, $matches) && isset($record['nodes'][(int) $matches[1]])) {
      $record['front'] = $front;
      $new_front = '/node/' . $record['nodes'][(int) $matches[1]];
      $site->set('page.front', $new_front)->save();
      $report[] = "Front page set to $new_front.";
    }

    foreach ($this->findLinksToOldNodes() as $line) {
      $report[] = $line . ' To fix by hand.';
    }
    return $report;
  }

  /**
   * Lists other content that links to the old nodes by id.
   *
   * @return string[]
   *   Report lines.
   */
  private function findLinksToOldNodes(): array {
    $lines = [];
    foreach (array_keys(DxprPageParser::PAGES) as $nid) {
      $rows = $this->database->select('node__body', 'b')
        ->fields('b', ['entity_id'])
        ->condition('entity_id', $nid, '<>')
        ->condition($this->database->condition('OR')
          ->condition('body_value', '%' . $this->database->escapeLike("/node/$nid\"") . '%', 'LIKE')
          ->condition('body_value', '%' . $this->database->escapeLike("/node/$nid/") . '%', 'LIKE'))
        ->execute()
        ->fetchCol();
      foreach ($rows as $entity_id) {
        $lines[] = "Node $entity_id links to /node/$nid in its body.";
      }
    }
    return $lines;
  }

  /**
   * Returns the link field value of a menu link.
   *
   * @return array<string, mixed>
   *   The link item values.
   */
  private function linkValue(MenuLinkContentInterface $link): array {
    $item = $link->get('link')->first();
    if (!$item instanceof LinkItemInterface) {
      throw new DxprMigrationException("Menu link {$link->id()} has no link.");
    }
    return $item->getValue();
  }

  /**
   * Checks the shape of the migration record read from State.
   *
   * @param array<mixed> $record
   *   The record.
   */
  private function assertValidRecord(array $record): void {
    foreach (['nodes', 'new_revisions', 'new_changed', 'status', 'pathauto', 'aliases', 'deleted_aliases', 'menu_links'] as $key) {
      if (!isset($record[$key]) || !is_array($record[$key])) {
        throw new DxprMigrationException("Invalid migration record: \"$key\" is missing.");
      }
    }
    if (!array_key_exists('front', $record)) {
      throw new DxprMigrationException('Invalid migration record: "front" is missing.');
    }
    foreach (array_keys($record['nodes']) as $old_nid) {
      foreach (['new_revisions', 'new_changed', 'status', 'pathauto'] as $key) {
        if (!array_key_exists($old_nid, $record[$key])) {
          throw new DxprMigrationException("Invalid migration record: no \"$key\" for node $old_nid.");
        }
      }
    }
  }

}
