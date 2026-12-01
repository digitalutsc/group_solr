<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Utility\Utility;
use Drupal\Tests\group_solr\Traits\GroupSolrTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;

/**
 * Base class for group_solr kernel tests.
 *
 * Sets up groups for repository items and media, and the database search
 * index and view of the group_solr_test module.
 */
abstract class GroupSolrKernelTestBase extends EntityKernelTestBase {

  use GroupSolrTestTrait;
  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity',
    'flexible_permissions',
    'options',
    'group',
    'gnode',
    'groupmedia',
    'node',
    'file',
    'image',
    'media',
    'media_test_source',
    'taxonomy',
    'views',
    'search_api',
    'search_api_db',
    'group_solr',
    'group_solr_test',
  ];

  /**
   * The search index.
   *
   * @var \Drupal\search_api\IndexInterface
   */
  protected $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('group');
    $this->installEntitySchema('group_relationship');
    $this->installEntitySchema('group_config_wrapper');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig([
      'system',
      'user',
      'field',
      'file',
      'image',
      'media',
      'node',
      'taxonomy',
      'views',
      'group',
      'search_api',
    ]);

    $this->createMediaType('test', ['id' => 'document']);
    $this->setUpGroups([
      'group_node:islandora_object',
      'group_media:document',
    ]);

    $this->installConfig(['group_solr_test']);
    $this->index = Index::load('group_solr_test_index');

    // Make sure we do not use user 1.
    $this->createUser();
    $this->setCurrentUser($this->createUser());
  }

  /**
   * Returns the access control values an entity gets when it is indexed.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The node or media item.
   *
   * @return array
   *   The values of the group_access_control field.
   */
  protected function indexedValues(ContentEntityInterface $entity): array {
    $datasource_id = 'entity:' . $entity->getEntityTypeId();
    $item_id = Utility::createCombinedId($datasource_id, $entity->id() . ':' . $entity->language()->getId());
    $item = $this->container->get('search_api.fields_helper')
      ->createItemFromObject($this->index, $entity->getTypedData(), $item_id);
    return $item->getField('group_access_control')->getValues();
  }

}
