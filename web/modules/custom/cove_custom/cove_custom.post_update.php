<?php

/**
 * @file
 * Post update functions for COVE Custom.
 */

declare(strict_types=1);

use Drupal\block_content\BlockContentInterface;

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
  // Keeps the previous body recoverable.
  $block->setNewRevision(TRUE);
  $block->setRevisionLogMessage('COVE-98 Footer text and button replace the DXPR footer.');
  $block->save();
  return 'Main Footer block body updated.';
}
