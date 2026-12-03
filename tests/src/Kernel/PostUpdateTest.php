<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the module's post updates.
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

    $this->runPostUpdate('filter_cache_contexts');

    foreach (['default', 'page_1'] as $display_id) {
      $contexts = $this->config('views.view.group_solr_test')
        ->get("display.$display_id.cache_metadata.contexts");
      $this->assertContains('user', $contexts, $display_id);
    }
    $this->assertSame($old_contexts, $this->config('views.view.other')
      ->get('display.default.cache_metadata.contexts'));
  }

  /**
   * A view that can't be saved doesn't stop the update or the other views.
   *
   * On a site a view with the filter may name a plugin that is gone (e.g. an
   * exposed form from an uninstalled module), so saving it throws.
   */
  public function testFilterCacheContextsWithBrokenView(): void {
    $data = $this->config('views.view.group_solr_test')->get();
    $data['id'] = 'broken';
    $data['label'] = 'Broken view';
    $data['display']['page_1']['display_options']['path'] = 'broken';
    $data['display']['default']['display_options']['exposed_form'] = [
      'type' => 'group_solr_missing_plugin',
      'options' => [],
    ];
    unset($data['uuid']);
    // Straight to storage, as on a site: the config schema has no entry for
    // the missing plugin.
    $this->container->get('config.storage')->write('views.view.broken', $data);
    $config = $this->config('views.view.group_solr_test');
    $config->set('display.default.cache_metadata.contexts', ['languages:language_interface']);
    $config->save();
    $this->container->get('entity_type.manager')->getStorage('view')
      ->resetCache();

    $message = (string) $this->runPostUpdate('filter_cache_contexts');

    $this->assertContains('user', $this->config('views.view.group_solr_test')
      ->get('display.default.cache_metadata.contexts'));
    $this->assertStringContainsString('Broken view (broken)', $message);
  }

  /**
   * The indexes with the access control field are marked for reindexing.
   *
   * Items in several groups are now indexed with one value per group, in a
   * multi-valued field; indexes without the field are left alone.
   */
  public function testReindexGroupValues(): void {
    $alpha = $this->createAccessGroup('Alpha');
    $beta = $this->createAccessGroup('Beta');
    $this->createObject('Public');
    $this->createObject('Alpha and Beta', [$alpha, $beta]);

    $other = $this->createIndex('other', 'Other', TRUE, [
      'title' => [
        'label' => 'Title',
        'datasource_id' => 'entity:node',
        'property_path' => 'title',
        'type' => 'string',
      ],
    ]);
    $disabled = $this->createIndex('disabled', 'Disabled', FALSE, [
      'group_access_control' => [
        'label' => 'Group: Access Control',
        'property_path' => 'search_api_group_access_control',
        'type' => 'string',
      ],
    ]);
    $this->assertSame(2, $this->index->indexItems());
    $this->assertSame(2, $other->indexItems());
    $this->assertSame(0, $this->remaining($this->index));
    $this->assertSame(0, $this->remaining($other));

    $message = (string) $this->runPostUpdate('index_groups_separately');

    $this->assertSame(2, $this->remaining($this->index));
    $this->assertSame(0, $this->remaining($other));
    $this->assertFalse(Index::load('disabled')->status());
    $this->assertStringContainsString('Group Solr test index', $message);
    $this->assertStringNotContainsString('Other', $message);
    $this->assertStringNotContainsString($disabled->label(), $message);

    // Indexing again stores one value per group.
    $this->assertSame(2, $this->index->indexItems());
    foreach (['Alpha', 'Beta'] as $group) {
      $count = $this->index->query()
        ->addCondition('group_access_control', $group)
        ->execute()
        ->getResultCount();
      $this->assertEquals(1, $count, $group);
    }

    // Nothing to do without such an index.
    $this->index->disable()->save();
    $this->assertNull($this->runPostUpdate('index_groups_separately'));
  }

  /**
   * Creates an index of nodes on the test server.
   *
   * @param string $id
   *   The index ID.
   * @param string $label
   *   The index name.
   * @param bool $status
   *   Whether the index is enabled.
   * @param array $fields
   *   The field settings.
   *
   * @return \Drupal\search_api\IndexInterface
   *   The saved index.
   */
  protected function createIndex(string $id, string $label, bool $status, array $fields): IndexInterface {
    $index = Index::create([
      'id' => $id,
      'name' => $label,
      'status' => $status,
      'server' => 'group_solr_test_server',
      'datasource_settings' => ['entity:node' => []],
      'field_settings' => $fields,
      'tracker_settings' => ['default' => []],
    ]);
    $index->save();
    return $index;
  }

  /**
   * Returns the number of items of an index waiting to be indexed.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   *
   * @return int
   *   The number of items.
   */
  protected function remaining(IndexInterface $index): int {
    return $index->getTrackerInstance()->getRemainingItemsCount();
  }

  /**
   * Runs one of the module's post updates.
   *
   * @param string $name
   *   The name of the update, without the "group_solr_post_update_" prefix.
   *
   * @return mixed
   *   What the update returns.
   */
  protected function runPostUpdate(string $name): mixed {
    require_once dirname(__DIR__, 3) . '/group_solr.post_update.php';
    $function = "group_solr_post_update_$name";
    return $function();
  }

}
