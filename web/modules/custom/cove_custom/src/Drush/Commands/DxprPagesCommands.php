<?php

declare(strict_types=1);

namespace Drupal\cove_custom\Drush\Commands;

use Drupal\cove_custom\DxprMigration\DxprPageMigrator;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drush\Exceptions\UserAbortException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One-time migration of the DXPR pages to landing pages.
 */
final class DxprPagesCommands extends DrushCommands {

  public function __construct(
    private readonly DxprPageMigrator $migrator,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('cove_custom.dxpr_page_migrator'));
  }

  /**
   * Rebuilds the DXPR pages as landing pages (dry run or rollback available).
   *
   * @param array{dry-run: bool, rollback: bool, force: bool} $options
   *   The command options.
   */
  #[CLI\Command(name: 'cove:dxpr-pages')]
  #[CLI\Option(name: 'dry-run', description: 'Run the whole migration in a transaction that is rolled back.')]
  #[CLI\Option(name: 'rollback', description: 'Put the DXPR pages back and delete the landing pages.')]
  #[CLI\Option(name: 'force', description: 'With --rollback, roll back even if landing pages were edited or deleted.')]
  #[CLI\Usage(name: 'drush cove:dxpr-pages --dry-run', description: 'Check that the pages can be migrated, write nothing.')]
  #[CLI\Usage(name: 'drush cove:dxpr-pages', description: 'Migrate the pages and switch the site to them. Back up the database first (drush sql:dump).')]
  #[CLI\Usage(name: 'drush cove:dxpr-pages --rollback', description: 'Undo the migration.')]
  public function run(array $options = ['dry-run' => FALSE, 'rollback' => FALSE, 'force' => FALSE]): void {
    if ($options['dry-run'] && $options['rollback']) {
      throw new \InvalidArgumentException('Use --dry-run or --rollback, not both.');
    }
    if ($options['force'] && !$options['rollback']) {
      throw new \InvalidArgumentException('--force only works with --rollback.');
    }
    if ($options['dry-run']) {
      $this->report($this->migrator->migrate(TRUE));
      return;
    }

    $rollback = (bool) $options['rollback'];
    if ($rollback !== $this->migrator->isMigrated()) {
      $this->report([$rollback ? 'Nothing to roll back.' : 'Already migrated, nothing to do.']);
      return;
    }
    $uri = (string) $this->input()->getOption('uri');
    $question = $rollback ? "Roll back the landing pages on $uri?" : "Migrate the DXPR pages on $uri?";
    if (!$this->io()->confirm($question, FALSE)) {
      throw new UserAbortException();
    }
    $this->report($rollback ? $this->migrator->rollback((bool) $options['force']) : $this->migrator->migrate());
    drupal_flush_all_caches();
  }

  /**
   * Prints the report lines.
   *
   * @param string[] $lines
   *   Report lines.
   */
  private function report(array $lines): void {
    foreach ($lines as $line) {
      $this->logger()->notice($line);
    }
  }

}
