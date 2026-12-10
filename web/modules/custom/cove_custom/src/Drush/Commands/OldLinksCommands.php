<?php

declare(strict_types=1);

namespace Drupal\cove_custom\Drush\Commands;

use Drupal\cove_custom\OldLinks\OldLinkFixer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drush\Exceptions\UserAbortException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One-time fix of the links to old Pantheon servers in node text.
 */
final class OldLinksCommands extends DrushCommands {

  public function __construct(
    private readonly OldLinkFixer $fixer,
  ) {
    parent::__construct();
  }

  /**
   * Builds the command with the fixer (no service, nothing to clean up).
   */
  public static function create(ContainerInterface $container): self {
    return new self(new OldLinkFixer(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
      $container->get('datetime.time'),
      $container->get('database'),
      $container->get('keyvalue'),
    ));
  }

  /**
   * Points the links to old Pantheon servers at the live site.
   *
   * @param array{dry-run: bool} $options
   *   The command options.
   */
  #[CLI\Command(name: 'cove:fix-old-links')]
  #[CLI\Option(name: 'dry-run', description: 'List the nodes and links to change, save nothing.')]
  #[CLI\Usage(name: 'drush cove:fix-old-links --uri=https://editions.covecollective.org --dry-run', description: 'Show what would be changed.')]
  #[CLI\Usage(name: 'drush cove:fix-old-links --uri=https://editions.covecollective.org', description: 'Change the links. Each node gets a new revision, which can be reverted.')]
  public function run(array $options = ['dry-run' => FALSE]): void {
    $uri = $this->input()->getOption('uri');
    // Link checker records the links found on save against this host.
    if (!is_string($uri) || !str_starts_with($uri, 'http') || $uri === 'http://default') {
      throw new \InvalidArgumentException('Pass the site URL, e.g. --uri=https://editions.covecollective.org');
    }
    if (!$options['dry-run']) {
      if (!$this->io()->confirm("Replace the links to old Pantheon servers on $uri?", FALSE)) {
        throw new UserAbortException();
      }
    }
    $logger = $this->logger();
    if ($logger === NULL) {
      throw new \LogicException('Drush did not provide a logger.');
    }
    foreach ($this->fixer->run($options['dry-run']) as $line) {
      $logger->notice($line);
    }
  }

}
