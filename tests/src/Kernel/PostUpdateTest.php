<?php

namespace Drupal\Tests\group_solr\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the post update that re-saves the views using the filter.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class PostUpdateTest extends GroupSolrKernelTestBase {

  /**
   * The views with the filter vary by user after the update; others are kept.
   */
  public function testFilterCacheContexts(): void {
    $old_contexts = [
      'languages:language_content',
      'languages:language_interface',
      'user.node_grants:view',
    ];
    // A view saved before the update, as on the sites, and a view without
    // the filter.
    $config = $this->config('views.view.group_solr_test');
    foreach (['default', 'page_1'] as $display_id) {
      $config->set("display.$display_id.cache_metadata.contexts", $old_contexts);
    }
    $config->save();
    $data = $config->get();
    $data['id'] = 'other';
    $data['display']['page_1']['display_options']['path'] = 'other';
    unset($data['uuid'], $data['display']['default']['display_options']['filters']);
    $this->config('views.view.other')->setData($data)->save();
    $this->container->get('entity_type.manager')->getStorage('view')
      ->resetCache();

    $this->runPostUpdate();

    foreach (['default', 'page_1'] as $display_id) {
      $contexts = $this->config('views.view.group_solr_test')
        ->get("display.$display_id.cache_metadata.contexts");
      $this->assertContains('user', $contexts, $display_id);
    }
    $this->assertSame($old_contexts, $this->config('views.view.other')
      ->get('display.default.cache_metadata.contexts'));
  }

  /**
   * Runs the module's post update.
   */
  protected function runPostUpdate(): void {
    require_once dirname(__DIR__, 3) . '/group_solr.post_update.php';
    group_solr_post_update_filter_cache_contexts();
  }

}
