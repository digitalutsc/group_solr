<?php

namespace Drupal\Tests\group_solr\Traits;

use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupTypeInterface;
use Drupal\group\PermissionScopeInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\group\Traits\GroupTestTrait;

/**
 * Sets up access control with groups like the sites that use the module.
 *
 * A "Repository Item" content type, an "islandora_access" vocabulary with a
 * term per group (as islandora_group keeps it), and two group types that
 * relate repository items (and optionally media): members of a group may
 * view its content; anonymous users may view the content of a public group
 * only.
 */
trait GroupSolrTestTrait {

  use GroupTestTrait;

  /**
   * The group type whose content only members may view.
   *
   * @var \Drupal\group\Entity\GroupTypeInterface
   */
  protected $privateGroupType;

  /**
   * The group type whose content anonymous users may view too.
   *
   * @var \Drupal\group\Entity\GroupTypeInterface
   */
  protected $publicGroupType;

  /**
   * Creates the content type, the vocabulary and the group types.
   *
   * @param string[] $plugins
   *   The group relation plugins to install on both group types.
   */
  protected function setUpGroups(array $plugins = ['group_node:islandora_object']): void {
    NodeType::create([
      'type' => 'islandora_object',
      'name' => 'Repository Item',
    ])->save();
    Vocabulary::create([
      'vid' => 'islandora_access',
      'name' => 'Islandora Access',
    ])->save();

    $this->privateGroupType = $this->createAccessGroupType('private_access', $plugins, FALSE);
    $this->publicGroupType = $this->createAccessGroupType('public_access', $plugins, TRUE);
  }

  /**
   * Creates a group type with its relations and roles.
   *
   * @param string $id
   *   The group type ID.
   * @param string[] $plugins
   *   The group relation plugins to install.
   * @param bool $public
   *   Whether anonymous users may view the group's content.
   *
   * @return \Drupal\group\Entity\GroupTypeInterface
   *   The group type.
   */
  protected function createAccessGroupType(string $id, array $plugins, bool $public): GroupTypeInterface {
    $group_type = $this->createGroupType([
      'id' => $id,
      'label' => $id,
      'creator_membership' => FALSE,
    ]);
    $storage = $this->entityTypeManager()->getStorage('group_relationship_type');
    $permissions = [];
    foreach ($plugins as $plugin) {
      $storage->createFromPlugin($group_type, $plugin)->save();
      $permissions[] = "view $plugin entity";
    }

    $this->createGroupRole([
      'id' => "$id-member",
      'label' => 'Member',
      'group_type' => $id,
      'scope' => PermissionScopeInterface::INSIDER_ID,
      'global_role' => AccountInterface::AUTHENTICATED_ROLE,
      'permissions' => $permissions,
    ]);
    $this->createGroupRole([
      'id' => "$id-anonymous",
      'label' => 'Anonymous',
      'group_type' => $id,
      'scope' => PermissionScopeInterface::OUTSIDER_ID,
      'global_role' => AccountInterface::ANONYMOUS_ROLE,
      'permissions' => $public ? $permissions : [],
    ]);
    return $group_type;
  }

  /**
   * Creates a group and its access term.
   *
   * @param string $label
   *   The group name.
   * @param bool $public
   *   Whether anonymous users may view the group's content.
   *
   * @return \Drupal\group\Entity\GroupInterface
   *   The group.
   */
  protected function createAccessGroup(string $label, bool $public = FALSE): GroupInterface {
    $group_type = $public ? $this->publicGroupType : $this->privateGroupType;
    $group = $this->createGroup([
      'type' => $group_type->id(),
      'label' => $label,
    ]);
    Term::create(['vid' => 'islandora_access', 'name' => $label])->save();
    return $group;
  }

  /**
   * Creates a repository item in some groups.
   *
   * @param string $title
   *   The title.
   * @param \Drupal\group\Entity\GroupInterface[] $groups
   *   The groups to add it to.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createObject(string $title, array $groups = []): NodeInterface {
    $node = Node::create(['type' => 'islandora_object', 'title' => $title]);
    $node->save();
    foreach ($groups as $group) {
      $group->addRelationship($node, 'group_node:islandora_object');
    }
    return $node;
  }

}
