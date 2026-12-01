<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\PermissionScopeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "Access Control Filter - Configurable with Group" views filter.
 *
 * Everyone finds the items indexed as public ("200"); a member of a group
 * also finds the items indexed with that group's name.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class AccessControlWithGroupFilterTest extends GroupSolrKernelTestBase {

  /**
   * The group whose content only its members may view.
   *
   * @var \Drupal\group\Entity\GroupInterface
   */
  protected $alpha;

  /**
   * Another group whose content only its members may view.
   *
   * @var \Drupal\group\Entity\GroupInterface
   */
  protected $beta;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // The sites have the anonymous user.
    User::create(['uid' => 0, 'name' => ''])->save();

    $this->alpha = $this->createAccessGroup('Alpha');
    $this->beta = $this->createAccessGroup('Beta');
    $open = $this->createAccessGroup('Open', TRUE);
    $this->createObject('Public');
    $this->createObject('Open', [$open]);
    $this->createObject('Alpha only', [$this->alpha]);
    $this->createObject('Beta only', [$this->beta]);

    $this->index->reindex();
    $this->assertSame(4, $this->index->indexItems());
  }

  /**
   * Anonymous users find the public items only.
   */
  public function testAnonymous(): void {
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertSame(['Open', 'Public'], $this->viewResults());
  }

  /**
   * Users in no group find the public items only.
   */
  public function testAuthenticatedNonMember(): void {
    $this->assertSame(['Open', 'Public'], $this->viewResults());
  }

  /**
   * Members also find the items of their groups.
   */
  public function testMember(): void {
    $alpha_member = $this->createUser();
    $this->alpha->addMember($alpha_member);
    $this->setCurrentUser($alpha_member);
    $this->assertSame(['Alpha only', 'Open', 'Public'], $this->viewResults());

    $both = $this->createUser();
    $this->alpha->addMember($both);
    $this->beta->addMember($both);
    $this->setCurrentUser($both);
    $this->assertSame(['Alpha only', 'Beta only', 'Open', 'Public'], $this->viewResults());
  }

  /**
   * A group without an access term of the same name adds nothing.
   */
  public function testGroupWithoutTerm(): void {
    $member = $this->createUser();
    $this->alpha->addMember($member);
    $terms = $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_term')
      ->loadByProperties(['vid' => 'islandora_access', 'name' => 'Alpha']);
    $this->assertCount(1, $terms);
    reset($terms)->delete();
    // A term from another vocabulary doesn't count either.
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Term::create(['vid' => 'tags', 'name' => 'Alpha'])->save();

    $this->setCurrentUser($member);
    $this->assertSame(['Open', 'Public'], $this->viewResults());
  }

  /**
   * The filter goes by group membership, not by site or group permissions.
   *
   * A site administrator with an outsider admin role on the group type (as on
   * the sites), who may view every group's content, doesn't find the items
   * of a group they aren't a member of through a view with this filter.
   */
  public function testAdministratorNonMember(): void {
    $rid = $this->createRole([
      'administer group',
      'bypass node access',
    ]);
    $this->createGroupRole([
      'id' => 'private_access-admin',
      'label' => 'Admin',
      'group_type' => 'private_access',
      'scope' => PermissionScopeInterface::OUTSIDER_ID,
      'global_role' => $rid,
      'admin' => TRUE,
    ]);
    $admin = $this->createUser();
    $admin->addRole($rid);
    $admin->save();
    $this->setCurrentUser($admin);
    $this->assertSame(['Open', 'Public'], $this->viewResults());
  }

  /**
   * The results of the filter vary by user, so views must not share them.
   */
  public function testCacheContexts(): void {
    $view = Views::getView('group_solr_test');
    $view->setDisplay('page_1');
    $view->initHandlers();
    $filter = $view->filter['access_control_with_group_filter'];
    $this->assertContains('user', $filter->getCacheContexts());

    // Saving the view stores the cache contexts of its displays.
    View::load('group_solr_test')->save();
    foreach (['default', 'page_1'] as $display_id) {
      $contexts = View::load('group_solr_test')
        ->getDisplay($display_id)['cache_metadata']['contexts'];
      $this->assertContains('user', $contexts, $display_id);
    }
  }

  /**
   * The filter's options form explains the filter.
   */
  public function testOptionsForm(): void {
    $view = Views::getView('group_solr_test');
    $view->setDisplay('page_1');
    $view->initHandlers();
    $form = [];
    $form_state = new FormState();
    $view->filter['access_control_with_group_filter']
      ->buildOptionsForm($form, $form_state);
    $this->assertArrayHasKey('filter-descritpion', $form);
    $this->assertArrayNotHasKey('expose_button', $form);
  }

  /**
   * Runs the view as the current user.
   *
   * @return string[]
   *   The titles found, sorted.
   */
  protected function viewResults(): array {
    $view = Views::getView('group_solr_test');
    $view->setDisplay('page_1');
    $view->execute();
    $titles = [];
    foreach ($view->result as $row) {
      $titles[] = $row->_item->getOriginalObject()->getValue()->label();
    }
    sort($titles);
    $view->destroy();
    return $titles;
  }

}
