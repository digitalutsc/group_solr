<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Item\Field;
use Drupal\search_api\Utility\Utility;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the processor on a site without the Group module.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class WithoutGroupTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'search_api',
    'search_api_db',
    'group_solr',
  ];

  /**
   * Without Group, every item is public.
   */
  public function testEverythingIsPublic(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['search_api']);
    $this->assertFalse($this->container->has('group_relation_type.manager'));

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Page']);
    $node->save();

    $server = Server::create([
      'id' => 'server',
      'name' => 'Server',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default'],
    ]);
    $server->save();
    $index = Index::create([
      'id' => 'index',
      'name' => 'Index',
      'status' => TRUE,
      'datasource_settings' => ['entity:node' => []],
      'server' => 'server',
      'tracker_settings' => ['default' => []],
    ]);
    $field = new Field($index, 'group_access_control');
    $field->setType('string');
    $field->setPropertyPath('search_api_group_access_control');
    $field->setLabel('Group: Access Control');
    $index->addField($field);
    $index->save();
    $this->assertTrue($index->isValidProcessor('group_access_control'));

    $item = $this->container->get('search_api.fields_helper')
      ->createItemFromObject($index, $node->getTypedData(), Utility::createCombinedId('entity:node', $node->id() . ':en'));
    $this->assertSame(['200'], $item->getField('group_access_control')->getValues());

    $this->assertSame(1, $index->indexItems());
    $results = $index->query()
      ->addCondition('group_access_control', '200')
      ->execute();
    $this->assertEquals(1, $results->getResultCount());
  }

}
