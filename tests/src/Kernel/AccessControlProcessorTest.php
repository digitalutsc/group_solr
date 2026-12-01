<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\search_api\Processor\ProcessorPropertyInterface;
use Drupal\taxonomy\Entity\Term;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the values the "Group: Access Control" processor indexes.
 *
 * An item anonymous users may view is indexed as "200"; an item in groups
 * anonymous users may not view is indexed with the names of its groups, one
 * value per group, sorted.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class AccessControlProcessorTest extends GroupSolrKernelTestBase {

  /**
   * The processor is locked on every index and adds one general property.
   */
  public function testProperty(): void {
    $this->assertTrue($this->index->isValidProcessor('group_access_control'));
    $processor = $this->index->getProcessor('group_access_control');
    $this->assertTrue($processor->isLocked());
    $this->assertTrue($processor->isHidden());

    $properties = $processor->getPropertyDefinitions();
    $this->assertSame(['search_api_group_access_control'], array_keys($properties));
    $property = $properties['search_api_group_access_control'];
    $this->assertInstanceOf(ProcessorPropertyInterface::class, $property);
    $this->assertSame('string', $property->getDataType());
    // One value per group: the field is multi-valued on every backend.
    $this->assertTrue($property->isList());
    $this->assertSame('group_access_control', $property->getProcessorId());

    // Nothing per datasource.
    $datasource = $this->index->getDatasource('entity:node');
    $this->assertSame([], $processor->getPropertyDefinitions($datasource));
  }

  /**
   * Content in no group is public.
   */
  public function testUngroupedContent(): void {
    $this->createAccessGroup('Alpha');
    $node = $this->createObject('Not in a group');
    $this->assertSame(['200'], $this->indexedValues($node));
    $this->assertSame(['200'], $this->indexedValues($this->createMediaItem()));
  }

  /**
   * Content in a group whose content anonymous users may view is public.
   */
  public function testPublicGroup(): void {
    $public = $this->createAccessGroup('Open', TRUE);
    $node = $this->createObject('In a public group', [$public]);
    $this->assertSame(['200'], $this->indexedValues($node));

    $media = $this->createMediaItem();
    $public->addRelationship($media, 'group_media:document');
    $this->assertSame(['200'], $this->indexedValues($media));

    // A public group wins over a private one.
    $private = $this->createAccessGroup('Alpha');
    $node = $this->createObject('Public and private', [$private, $public]);
    $this->assertSame(['200'], $this->indexedValues($node));
  }

  /**
   * A private repository item is indexed with the names of its groups.
   */
  public function testPrivateNode(): void {
    $alpha = $this->createAccessGroup('Alpha');
    $beta = $this->createAccessGroup('Beta');

    $this->assertSame(['Alpha'], $this->indexedValues($this->createObject('A', [$alpha])));
    $this->assertSame(['Beta'], $this->indexedValues($this->createObject('B', [$beta])));
    // One value per group, sorted by name, whatever the order they were
    // added in.
    $both = $this->createObject('Both', [$beta, $alpha]);
    $this->assertSame(['Alpha', 'Beta'], $this->indexedValues($both));
    $gamma = $this->createAccessGroup('Gamma');
    $three = $this->createObject('Three', [$gamma, $alpha, $beta]);
    $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->indexedValues($three));

    // Two groups with the same name give one value.
    $other_alpha = $this->createAccessGroup('Alpha');
    $same = $this->createObject('Same name', [$alpha, $other_alpha]);
    $this->assertSame(['Alpha'], $this->indexedValues($same));
  }

  /**
   * A private media item is indexed with the names of its own groups.
   */
  public function testPrivateMedia(): void {
    $alpha = $this->createAccessGroup('Alpha');
    $beta = $this->createAccessGroup('Beta');

    // A node with the same ID as the media item, in another group.
    $node = $this->createObject('Same ID', [$beta]);
    $media = $this->createMediaItem();
    $this->assertSame($node->id(), $media->id());
    $alpha->addRelationship($media, 'group_media:document');

    $this->assertSame(['Alpha'], $this->indexedValues($media));
    $this->assertSame(['Beta'], $this->indexedValues($node));
  }

  /**
   * The value doesn't depend on who triggers the indexing.
   */
  public function testIndependentOfCurrentUser(): void {
    $alpha = $this->createAccessGroup('Alpha');
    $node = $this->createObject('A', [$alpha]);

    $this->setCurrentUser($this->createUser([], NULL, TRUE));
    $this->assertSame(['Alpha'], $this->indexedValues($node));

    $member = $this->createUser();
    $alpha->addMember($member);
    $this->setCurrentUser($member);
    $this->assertSame(['Alpha'], $this->indexedValues($node));

    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertSame(['Alpha'], $this->indexedValues($node));
  }

  /**
   * An entity type that groups can't hold is public.
   */
  public function testEntityTypeWithoutRelations(): void {
    $this->index->addDatasource($this->container
      ->get('search_api.plugin_helper')
      ->createDatasourcePlugin($this->index, 'entity:taxonomy_term'));
    $this->index->save();

    $term = Term::create(['vid' => 'islandora_access', 'name' => 'Term']);
    $term->save();
    $this->assertSame(['200'], $this->indexedValues($term));
  }

  /**
   * The values reach the search server and can be searched for.
   */
  public function testIndexing(): void {
    $alpha = $this->createAccessGroup('Alpha');
    $beta = $this->createAccessGroup('Beta');
    $open = $this->createAccessGroup('Open', TRUE);
    $this->createObject('Public');
    $this->createObject('Open', [$open]);
    $this->createObject('Alpha only', [$alpha]);
    $this->createObject('Alpha and Beta', [$alpha, $beta]);
    $media = $this->createMediaItem();
    $beta->addRelationship($media, 'group_media:document');

    $this->index->reindex();
    $this->assertSame(5, $this->index->indexItems());

    $this->assertSame(['Open', 'Public'], $this->search('200'));
    // An item in two groups is found by the name of either group.
    $this->assertSame(['Alpha and Beta', 'Alpha only'], $this->search('Alpha'));
    $expected = ['Alpha and Beta', $media->label()];
    sort($expected);
    $this->assertSame($expected, $this->search('Beta'));
    $this->assertSame([], $this->search('Alpha,Beta'));
  }

  /**
   * Searches the index for items with an access control value.
   *
   * @param string $value
   *   The value of the group_access_control field.
   *
   * @return string[]
   *   The titles or names of the items found, sorted.
   */
  protected function search(string $value): array {
    $results = $this->index->query()
      ->addCondition('group_access_control', $value)
      ->execute();
    $labels = [];
    foreach ($results->getResultItems() as $item) {
      $labels[] = $item->getOriginalObject()->getValue()->label();
    }
    sort($labels);
    return $labels;
  }

  /**
   * Creates a media item.
   *
   * @return \Drupal\media\MediaInterface
   *   The saved media item.
   */
  protected function createMediaItem(): MediaInterface {
    $media = Media::create([
      'bundle' => 'document',
      'name' => $this->randomMachineName(),
    ]);
    $media->save();
    return $media;
  }

}
