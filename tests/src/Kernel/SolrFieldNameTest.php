<?php

namespace Drupal\Tests\group_solr\Kernel;

use Drupal\search_api_solr\Plugin\search_api\backend\SearchApiSolrBackend;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Solr field the access control values are stored in.
 *
 * Search API Solr names a field after its cardinality: single-valued
 * strings go to "ss_*", multi-valued ones to "sm_*". An item can be in
 * several groups, so the field is multi-valued. No Solr server is needed to
 * compute the names.
 *
 * @group group_solr
 */
#[RunTestsInSeparateProcesses]
class SolrFieldNameTest extends GroupSolrKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'language',
    'search_api_solr',
  ];

  /**
   * The access control field is a multi-valued Solr string field.
   */
  public function testSolrFieldName(): void {
    $backend = SearchApiSolrBackend::create($this->container, [], 'search_api_solr', []);
    $names = $backend->getSolrFieldNames($this->index);
    $this->assertSame('sm_group_access_control', $names['group_access_control']);
    // A single-valued string field of the same index, for comparison.
    $this->assertSame('ss_title', $names['title']);
  }

}
