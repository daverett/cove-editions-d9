<?php

declare(strict_types=1);

namespace Drupal\cove_custom\CourseMemberships;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Drupal\og\Entity\OgRole;
use Drupal\og\MembershipManagerInterface;
use Drupal\og\OgMembershipInterface;
use Drupal\og\OgRoleInterface;
use Drupal\user\UserInterface;

/**
 * Restores course memberships lost in the D7 migration; existing ones stay.
 */
final class CourseMembershipRestorer {

  /**
   * State key holding the ids of the memberships created by run().
   */
  public const STATE_KEY = 'cove_custom.cove100_created_membership_ids';

  private const ADMIN_ROLE = 'node-course-administrator';

  private const STUDENT_ROLE = 'node-course-student';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly MembershipManagerInterface $membershipManager,
    private readonly StateInterface $state,
  ) {}

  /**
   * Creates the missing memberships.
   *
   * @param bool $dry_run
   *   Count what would be created, write nothing.
   * @param int|null $group_id
   *   Only this course, or NULL for all of them.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(bool $dry_run, ?int $group_id = NULL): array {
    $admin_role = $this->loadRole(self::ADMIN_ROLE);
    $student_role = $this->loadRole(self::STUDENT_ROLE);
    $node_storage = $this->entityTypeManager->getStorage('node');
    $user_storage = $this->entityTypeManager->getStorage('user');
    if ($group_id !== NULL) {
      $group = $node_storage->load($group_id);
      if (!$group instanceof NodeInterface || $group->bundle() !== 'course') {
        throw new \InvalidArgumentException("Node $group_id is not a course.");
      }
    }

    $report = [];
    $totals = ['courses' => 0, 'admins' => 0, 'students' => 0];
    foreach ($this->missingPairs($group_id) as $gid => $uids) {
      $course = $node_storage->load($gid);
      if (!$course instanceof NodeInterface) {
        throw new \RuntimeException("Course $gid could not be loaded.");
      }
      $admins = 0;
      $students = 0;
      $created = [];
      $transaction = $dry_run ? NULL : $this->database->startTransaction();
      try {
        foreach ($uids as $uid) {
          $user = $user_storage->load($uid);
          if (!$user instanceof UserInterface) {
            throw new \RuntimeException("User $uid could not be loaded.");
          }
          $is_owner = (int) $course->getOwnerId() === $uid;
          if ($is_owner) {
            $admins++;
          }
          else {
            $students++;
          }
          if ($dry_run) {
            continue;
          }
          $membership = $this->membershipManager->createMembership($course, $user);
          $membership->setRoles([$is_owner ? $admin_role : $student_role]);
          $membership->setState(OgMembershipInterface::STATE_ACTIVE);
          $membership->save();
          $created[] = (int) $membership->id();
        }
        // Recorded in the same transaction, so rows and rollback record agree.
        if ($created !== []) {
          $this->recordCreated($created);
        }
      }
      catch (\Throwable $e) {
        $transaction?->rollBack();
        throw $e;
      }
      // Committed once the transaction object goes out of scope.
      unset($transaction);
      $node_storage->resetCache([$gid]);
      $user_storage->resetCache($uids);

      $totals['courses']++;
      $totals['admins'] += $admins;
      $totals['students'] += $students;
      $report[] = sprintf('Course %d "%s": %d administrators, %d students.', $gid, $course->label(), $admins, $students);
    }

    $verb = $dry_run ? 'Would create' : 'Created';
    $report[] = sprintf('%s %d memberships in %d courses (%d administrators, %d students).', $verb, $totals['admins'] + $totals['students'], $totals['courses'], $totals['admins'], $totals['students']);
    return $report;
  }

  /**
   * Deletes the memberships created by run() that nobody changed since.
   *
   * @return string[]
   *   Report lines.
   */
  public function rollback(): array {
    $ids = $this->createdIds();
    if ($ids === []) {
      return ['Nothing to roll back.'];
    }
    $storage = $this->entityTypeManager->getStorage('og_membership');
    $existing = $storage->loadMultiple($ids);
    $unchanged = [];
    $kept = [];
    foreach ($existing as $id => $membership) {
      if (!$membership instanceof OgMembershipInterface) {
        throw new \UnexpectedValueException("Entity $id is not an OG membership.");
      }
      if ($this->isUnchanged($membership)) {
        $unchanged[$id] = $membership;
      }
      else {
        $kept[] = $id;
      }
    }
    foreach (array_chunk($unchanged, 100, TRUE) as $chunk) {
      $storage->delete($chunk);
      $storage->resetCache(array_keys($chunk));
    }
    $this->state->delete(self::STATE_KEY);

    $report = [sprintf('Deleted %d memberships (%d were already gone).', count($unchanged), count($ids) - count($existing))];
    if ($kept !== []) {
      $report[] = sprintf('Kept %d memberships changed since the restore (role, state or deleted course): %s.', count($kept), implode(', ', $kept));
    }
    return $report;
  }

  /**
   * Whether a membership still has the state and single role run() gave it.
   */
  private function isUnchanged(OgMembershipInterface $membership): bool {
    if ($membership->getState() !== OgMembershipInterface::STATE_ACTIVE) {
      return FALSE;
    }
    $course = $membership->getGroup();
    if (!$course instanceof NodeInterface) {
      return FALSE;
    }
    $expected = (int) $course->getOwnerId() === (int) $membership->getOwnerId() ? self::ADMIN_ROLE : self::STUDENT_ROLE;
    return array_column($membership->get('roles')->getValue(), 'target_id') === [$expected];
  }

  /**
   * Returns the user ids to add, keyed by course id.
   *
   * @return array<int, int[]>
   *   User ids keyed by course node id.
   */
  private function missingPairs(?int $group_id): array {
    // og_membership.entity_id is a string column: compare in PHP, not in SQL.
    $existing = [];
    $memberships = $this->database->select('og_membership', 'membership')
      ->fields('membership', ['uid', 'entity_id'])
      ->condition('entity_type', 'node')
      ->execute();
    if ($memberships === NULL) {
      throw new \RuntimeException('Could not read the existing memberships.');
    }
    foreach ($memberships as $row) {
      $existing[$row->entity_id . ':' . $row->uid] = TRUE;
    }

    $query = $this->database->select('user__og_user_node', 'link');
    $query->innerJoin('node_field_data', 'course', 'course.nid = link.og_user_node_target_id AND course.default_langcode = 1');
    $query->innerJoin('users_field_data', 'account', 'account.uid = link.entity_id AND account.default_langcode = 1');
    $query->addField('link', 'og_user_node_target_id', 'gid');
    $query->addField('link', 'entity_id', 'uid');
    $query->condition('link.deleted', 0)
      ->condition('course.type', 'course')
      ->condition('link.entity_id', 0, '<>')
      ->distinct()
      ->orderBy('gid')
      ->orderBy('uid');
    if ($group_id !== NULL) {
      $query->condition('link.og_user_node_target_id', $group_id);
    }

    $links = $query->execute();
    if ($links === NULL) {
      throw new \RuntimeException('Could not read the og_user_node field.');
    }
    $pairs = [];
    foreach ($links as $row) {
      if (!isset($existing[$row->gid . ':' . $row->uid])) {
        $pairs[(int) $row->gid][] = (int) $row->uid;
      }
    }
    return $pairs;
  }

  /**
   * Loads an OG role, failing loudly if the config is missing.
   */
  private function loadRole(string $id): OgRoleInterface {
    $role = OgRole::load($id);
    if (!$role instanceof OgRoleInterface) {
      throw new \RuntimeException("OG role $id is missing.");
    }
    return $role;
  }

  /**
   * Adds membership ids to the rollback record.
   *
   * @param int[] $ids
   *   Membership ids.
   */
  private function recordCreated(array $ids): void {
    $this->state->set(self::STATE_KEY, array_merge($this->createdIds(), $ids));
  }

  /**
   * Returns the membership ids recorded for rollback.
   *
   * @return int[]
   *   Membership ids.
   */
  private function createdIds(): array {
    $ids = $this->state->get(self::STATE_KEY, []);
    if (!is_array($ids)) {
      throw new \UnexpectedValueException('The rollback record of ' . self::STATE_KEY . ' is invalid.');
    }
    return array_map('intval', $ids);
  }

}
