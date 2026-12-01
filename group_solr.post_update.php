<?php

/**
 * @file
 * Post update functions for Search API Solr Access Control With Groups.
 */

/**
 * Re-save the views that use the group access control filter.
 *
 * Saving a view stores the cache contexts of its displays; the filter's
 * results now vary by user, so cached results aren't shared between users.
 */
function group_solr_post_update_filter_cache_contexts() {
  if (!\Drupal::moduleHandler()->moduleExists('views')) {
    return;
  }
  // Not ConfigEntityUpdater: on Drupal 10 a view saved with trusted data
  // keeps its stored cache metadata.
  $views = \Drupal::entityTypeManager()->getStorage('view')->loadMultiple();
  foreach ($views as $view) {
    foreach ($view->get('display') as $display) {
      foreach ($display['display_options']['filters'] ?? [] as $filter) {
        if (($filter['plugin_id'] ?? NULL) === 'access_control_with_group_filter') {
          $view->save();
          continue 3;
        }
      }
    }
  }
}
