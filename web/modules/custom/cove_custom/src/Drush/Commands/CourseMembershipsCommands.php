<?php

declare(strict_types=1);

namespace Drupal\cove_custom\Drush\Commands;

use Drupal\cove_custom\CourseMemberships\CourseMembershipRestorer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drush\Exceptions\UserAbortException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * One-time rebuild of the course memberships lost in the D7 migration.
 */
final class CourseMembershipsCommands extends DrushCommands {

  public function __construct(
    private readonly CourseMembershipRestorer $restorer,
  ) {
    parent::__construct();
  }

  /**
   * Builds the command with the restorer (no service, nothing to clean up).
   */
  public static function create(ContainerInterface $container): self {
    return new self(new CourseMembershipRestorer(
      $container->get('entity_type.manager'),
      $container->get('database'),
      $container->get('og.membership_manager'),
      $container->get('state'),
    ));
  }

  /**
   * Restores the course memberships from the og_user_node user field.
   *
   * @param array{dry-run: bool, group: string|bool|null, rollback: bool} $options
   *   The command options.
   */
  #[CLI\Command(name: 'cove:restore-course-memberships')]
  #[CLI\Option(name: 'dry-run', description: 'Count the memberships to create, write nothing.')]
  #[CLI\Option(name: 'group', description: 'Only this course node id.')]
  #[CLI\Option(name: 'rollback', description: 'Delete the memberships this command created.')]
  #[CLI\Usage(name: 'drush cove:restore-course-memberships --dry-run', description: 'Show what would be created.')]
  #[CLI\Usage(name: 'drush cove:restore-course-memberships --group=18744', description: 'Restore one course first.')]
  #[CLI\Usage(name: 'drush cove:restore-course-memberships', description: 'Restore all courses. Back up the database first (drush sql:dump).')]
  #[CLI\Usage(name: 'drush cove:restore-course-memberships --rollback', description: 'Undo, right after the run: memberships changed since are kept.')]
  public function run(array $options = ['dry-run' => FALSE, 'group' => NULL, 'rollback' => FALSE]): void {
    if ($options['rollback'] && ($options['dry-run'] || $options['group'] !== NULL)) {
      throw new \InvalidArgumentException('--rollback cannot be combined with --dry-run or --group.');
    }
    $group_id = $this->groupId($options['group']);
    if ($options['dry-run']) {
      $this->report($this->restorer->run(TRUE, $group_id));
      return;
    }

    $uri = (string) $this->input()->getOption('uri');
    $scope = $group_id === NULL ? 'all courses' : "course $group_id";
    $question = $options['rollback'] ? "Delete the restored memberships on $uri?" : "Restore the memberships of $scope on $uri?";
    if (!$this->io()->confirm($question, FALSE)) {
      throw new UserAbortException();
    }
    $this->report($options['rollback'] ? $this->restorer->rollback() : $this->restorer->run(FALSE, $group_id));
  }

  /**
   * Validates the --group option.
   */
  private function groupId(string|bool|null $value): ?int {
    if ($value === NULL) {
      return NULL;
    }
    if (!is_string($value) || !ctype_digit($value)) {
      throw new \InvalidArgumentException('--group needs a course node id, e.g. --group=18744.');
    }
    return (int) $value;
  }

  /**
   * Prints the report lines.
   *
   * @param string[] $lines
   *   Report lines.
   */
  private function report(array $lines): void {
    $logger = $this->logger();
    if ($logger === NULL) {
      throw new \LogicException('Drush did not provide a logger.');
    }
    foreach ($lines as $line) {
      $logger->notice($line);
    }
  }

}
