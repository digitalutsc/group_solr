<?php

namespace Drupal\Tests\group_solr\Functional;

use Drupal\search_api\Entity\Index;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\group_solr\Traits\GroupSolrTestTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a cached view with the group filter isn't shared between users.
 *
 * Users with the same site roles, members of different groups or of none:
 * the search page one of them saw first must not be served to the others.
 * An item in two groups is shown to the members of either group.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class AccessControlWithGroupFilterCacheTest extends BrowserTestBase {

  use GroupSolrTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $profile = 'minimal';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'gnode',
    'taxonomy',
    'group_solr_test',
  ];

  /**
   * Tests a search page seen by members of different groups, then others.
   */
  public function testCachedResultsAreNotShared(): void {
    $this->setUpGroups();
    $alpha = $this->createAccessGroup('Alpha');
    $beta = $this->createAccessGroup('Beta');
    $this->createObject('Public item');
    $this->createObject('Private item', [$alpha]);
    $this->createObject('Shared item', [$alpha, $beta]);
    $index = Index::load('group_solr_test_index');
    $index->reindex();
    $this->assertSame(3, $index->indexItems());

    // Views store the cache contexts of their displays when they are saved
    // (the module's post update re-saves the views that use the filter).
    View::load('group_solr_test')->save();

    $member = $this->drupalCreateUser(['access content']);
    $alpha->addMember($member);
    $beta_member = $this->drupalCreateUser(['access content']);
    $beta->addMember($beta_member);
    $non_member = $this->drupalCreateUser(['access content']);

    $this->drupalLogin($member);
    $this->drupalGet('group-solr-test');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Public item');
    $this->assertSession()->pageTextContains('Private item');
    $this->assertSession()->pageTextContains('Shared item');
    $this->drupalLogout();

    $this->drupalLogin($beta_member);
    $this->drupalGet('group-solr-test');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Public item');
    $this->assertSession()->pageTextNotContains('Private item');
    $this->assertSession()->pageTextContains('Shared item');
    $this->drupalLogout();

    $this->drupalLogin($non_member);
    $this->drupalGet('group-solr-test');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Public item');
    $this->assertSession()->pageTextNotContains('Private item');
    $this->assertSession()->pageTextNotContains('Shared item');
    $this->drupalLogout();

    $this->drupalGet('group-solr-test');
    $this->assertSession()->pageTextContains('Public item');
    $this->assertSession()->pageTextNotContains('Private item');
    $this->assertSession()->pageTextNotContains('Shared item');
  }

}
