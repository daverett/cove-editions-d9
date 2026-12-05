<?php

/**
 * @file
 * Post update functions for COVE Custom.
 */

declare(strict_types=1);

use Drupal\block_content\BlockContentInterface;
use Drupal\views\ViewEntityInterface;

/**
 * Puts the footer text and button in the Main Footer block (replaces DXPR).
 */
function cove_custom_post_update_main_footer_body(): string {
  $uuid = '0dcffa8e-b45f-4c90-b0fb-9016ff6a0030';
  $block = \Drupal::service('entity.repository')->loadEntityByUuid('block_content', $uuid);
  if (!$block instanceof BlockContentInterface) {
    throw new \RuntimeException("The Main Footer block (uuid $uuid) is missing.");
  }
  $block->set('body', [
    'value' => '<h2><span style="font-size:32px;">What is COVE?</span></h2>'
    . '<p>COVE is Collaborative Organization for Virtual Education, a scholar-driven open-access platform that publishes both peer-reviewed material and "flipped classroom" student projects built with our online tools.</p>'
    . '<p><a href="/content/how" class="btn btn-outline-light cove-footer__button" role="button">Visit our \'How To\' page</a></p>',
    'format' => 'full_html',
  ]);
  $block->setNewRevision(TRUE);
  $block->setRevisionLogMessage('COVE-98 Footer text and button replace the DXPR footer.');
  $block->save();
  return 'Main Footer block body updated.';
}

/**
 * Deletes the old DXPR pages and blocks, then uninstalls DXPR Builder.
 *
 * Runs before the config import of the same deploy: the bundles still exist
 * here, and the DXPR field is removed from the People view in the same request
 * (dxpr_builder_cache_flush() adds it back on every cache rebuild). With the
 * field still there, the uninstall would delete the whole view.
 */
function cove_custom_post_update_remove_dxpr_builder(): string {
  $entity_type_manager = \Drupal::entityTypeManager();
  $module_handler = \Drupal::moduleHandler();
  if (!$module_handler->moduleExists('dxpr_builder')) {
    return 'DXPR Builder is already uninstalled.';
  }

  $bundles = ['node' => 'drag_and_drop_page', 'block_content' => 'drag_and_drop_block'];
  $ids = [];
  foreach ($bundles as $entity_type_id => $bundle) {
    $ids[$entity_type_id] = $entity_type_manager->getStorage($entity_type_id)->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->execute();
  }

  // Only delete pages that drush cove:dxpr-pages (COVE-86 deploy) rebuilt.
  $record = \Drupal::state()->get('cove_custom.dxpr_migration');
  if (!is_array($record) || !isset($record['nodes']) || !is_array($record['nodes'])) {
    throw new \RuntimeException('No DXPR migration record: run drush cove:dxpr-pages (COVE-86 deploy) first.');
  }
  $not_rebuilt = array_diff(array_map('intval', $ids['node']), array_map('intval', array_keys($record['nodes'])));
  if ($not_rebuilt !== []) {
    throw new \RuntimeException('DXPR pages not rebuilt by drush cove:dxpr-pages: ' . implode(', ', $not_rebuilt) . '.');
  }
  $front = \Drupal::config('system.site')->get('page.front');
  if (!is_string($front)) {
    throw new \RuntimeException('The front page setting (system.site page.front) is missing.');
  }
  foreach ($ids['node'] as $nid) {
    if ($front === "/node/$nid") {
      throw new \RuntimeException("The front page is still DXPR node $nid.");
    }
  }

  $report = [];
  foreach ($bundles as $entity_type_id => $bundle) {
    $storage = $entity_type_manager->getStorage($entity_type_id);
    foreach (array_chunk($ids[$entity_type_id], 50) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
    }
    $report[] = sprintf('%d %s %s deleted', count($ids[$entity_type_id]), $bundle, $entity_type_id);
  }
  // Submodules first: uninstalling them rebuilds caches, and
  // dxpr_builder_cache_flush() puts the People view field back each time.
  $module_installer = \Drupal::service('module_installer');
  if (!$module_installer->uninstall(['dxpr_builder_page', 'dxpr_builder_block', 'dxpr_builder_media'])) {
    throw new \RuntimeException('Could not uninstall the DXPR Builder submodules.');
  }
  _cove_custom_remove_people_view_dxpr_field();
  if (!$module_installer->uninstall(['dxpr_builder'])) {
    throw new \RuntimeException('Could not uninstall DXPR Builder.');
  }
  // Drop the field again if the last uninstall re-added it before leaving.
  _cove_custom_remove_people_view_dxpr_field();
  // Kept until here so a failed uninstall can be run again.
  \Drupal::state()->delete('cove_custom.dxpr_migration');
  $report[] = 'DXPR Builder uninstalled';
  return implode(', ', $report) . '.';
}

/**
 * Removes the DXPR Builder User field from the People view, if present.
 */
function _cove_custom_remove_people_view_dxpr_field(): void {
  $view = \Drupal::entityTypeManager()->getStorage('view')->load('user_admin_people');
  if (!$view instanceof ViewEntityInterface) {
    throw new \RuntimeException('The People view (user_admin_people) is missing.');
  }
  $displays = $view->get('display');
  if (!is_array($displays)) {
    throw new \RuntimeException('The People view (user_admin_people) has no displays.');
  }
  $changed = FALSE;
  foreach ($displays as $display_id => $display) {
    if (!is_array($display) || !is_array($display['display_options'] ?? NULL) || !is_array($display['display_options']['fields'] ?? NULL)) {
      continue;
    }
    if (isset($display['display_options']['fields']['dxpr_builder_user'])) {
      unset($display['display_options']['fields']['dxpr_builder_user']);
      $displays[$display_id] = $display;
      $changed = TRUE;
    }
  }
  if ($changed) {
    $view->set('display', $displays);
    $view->save();
  }
}

/**
 * Puts back the uuid of the webform_default text format.
 *
 * The webform_update_8644() update rewrites the format from the module file,
 * which has no uuid. Without this, the config import would see another format
 * and delete and recreate it. Post updates run after all hook_update_N().
 */
function cove_custom_post_update_webform_default_format_uuid(): string {
  $uuid = '9458b2d4-d1a1-4ed8-ab73-4969086ef68e';
  $config = \Drupal::configFactory()->getEditable('filter.format.webform_default');
  if ($config->isNew()) {
    throw new \RuntimeException('The webform_default text format is missing.');
  }
  if ($config->get('uuid') === $uuid) {
    return 'The webform_default format uuid is already right.';
  }
  $config->set('uuid', $uuid)->save(TRUE);
  return 'The webform_default format uuid is restored.';
}
