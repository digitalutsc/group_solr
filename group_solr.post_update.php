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
  $failed = [];
  foreach ($views as $view) {
    foreach ($view->get('display') as $display) {
      foreach ($display['display_options']['filters'] ?? [] as $filter) {
        if (($filter['plugin_id'] ?? NULL) === 'access_control_with_group_filter') {
          // A view that can't be saved (e.g. it names a plugin whose module
          // is gone) keeps its old cache metadata; the other views and
          // updates still run.
          try {
            $view->save();
          }
          catch (\Throwable $e) {
            $failed[] = $view->label() . ' (' . $view->id() . ')';
            \Drupal::logger('group_solr')->warning('Could not re-save the view @view: @message', [
              '@view' => $view->id(),
              '@message' => $e->getMessage(),
            ]);
          }
          continue 3;
        }
      }
    }
  }
  if (!$failed) {
    return NULL;
  }
  return t('Could not re-save these views, so their cached results may still be shared between users until they are fixed and saved: @views.', [
    '@views' => implode(', ', $failed),
  ]);
}

/**
 * Mark the search indexes with the group access control field for reindexing.
 *
 * An item in several private groups is now indexed with one value per group
 * instead of one comma-separated value, so the field is multi-valued (on
 * Solr it moves from "ss_group_access_control" to "sm_group_access_control").
 * Until an index is reindexed, its views with the group access control filter
 * find only the items indexed since.
 */
function group_solr_post_update_index_groups_separately() {
  $fields_helper = \Drupal::service('search_api.fields_helper');
  $indexes = \Drupal::entityTypeManager()->getStorage('search_api_index')
    ->loadMultiple();
  $reindexed = [];
  foreach ($indexes as $index) {
    $fields = $fields_helper->filterForPropertyPath($index->getFields(), NULL, 'search_api_group_access_control');
    if ($fields && $index->status()) {
      $index->reindex();
      $reindexed[] = $index->label();
    }
  }
  if (!$reindexed) {
    return NULL;
  }
  return t('Marked for reindexing: @indexes. Index them now (drush search-api:index): until then, searches filtered by group access control miss the items not yet reindexed.', [
    '@indexes' => implode(', ', $reindexed),
  ]);
}
