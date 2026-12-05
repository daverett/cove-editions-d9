<?php

/**
 * @file
 * Deploy hooks for COVE Custom (run by drush deploy, after the config import).
 */

declare(strict_types=1);

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\node\NodeAccessRebuild;

/**
 * Rebuilds the node access table flagged by the view_unpublished update.
 *
 * The view_unpublished_post_update_rebuild_node_access() update only sets the
 * flag, and the site warns every admin until someone rebuilds by hand.
 */
function cove_custom_deploy_rebuild_node_access(): string {
  DeprecationHelper::backwardsCompatibleCall(
    currentVersion: \Drupal::VERSION,
    deprecatedVersion: '11.4.0',
    currentCallable: fn () => \Drupal::service(NodeAccessRebuild::class)->rebuild(),
    deprecatedCallable: fn () => node_access_rebuild(),
  );
  return 'Node access permissions rebuilt.';
}
