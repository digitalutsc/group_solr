<?php

namespace Drupal\Tests\group_solr\Unit;

use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\group_solr\EventSubscriber\LegacyAccessControlFieldSubscriber;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Item\FieldInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_solr\Event\PreQueryEvent;
use Drupal\search_api_solr\SolrBackendInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Solarium\QueryType\Select\Query\Query as SolariumSelectQuery;

/**
 * Tests widening filter queries to the pre-1.0.3 access control field.
 *
 * The attributes are for PHPUnit 10 and later (Drupal 11), the annotations
 * for PHPUnit 9 (Drupal 10), which ignores attributes.
 *
 * @coversDefaultClass \Drupal\group_solr\EventSubscriber\LegacyAccessControlFieldSubscriber
 * @group group_solr
 */
#[CoversClass(LegacyAccessControlFieldSubscriber::class)]
#[Group('group_solr')]
class LegacyAccessControlFieldSubscriberTest extends UnitTestCase {

  /**
   * The current and legacy Solr names of the access control field.
   */
  const FIELDS = ['sm_group_access_control' => 'ss_group_access_control'];

  /**
   * Tests that clauses on the field match the legacy field too.
   *
   * @dataProvider providerWiden
   */
  #[DataProvider('providerWiden')]
  public function testWiden(string $query, string $expected): void {
    $this->assertSame($expected, LegacyAccessControlFieldSubscriber::widen($query, self::FIELDS));
  }

  /**
   * Data provider for testWiden().
   */
  public static function providerWiden(): array {
    $f = 'sm_group_access_control';
    $l = 'ss_group_access_control';
    return [
      'public only (no groups)' => [
        "$f:\"200\"",
        "($f:\"200\" OR $l:\"200\")",
      ],
      'public or the user\'s group' => [
        "($f:\"200\" $f:\"Alpha\")",
        "(($f:\"200\" OR $l:\"200\") ($f:\"Alpha\" OR $l:\"Alpha\"))",
      ],
      'IN list' => [
        "$f:(\"Alpha\" \"Beta\")",
        "($f:(\"Alpha\" \"Beta\") OR $l:(\"Alpha\" \"Beta\"))",
      ],
      'merged with a contextual filter' => [
        "+its_nid:\"5\" +($f:\"200\" $f:\"Alpha\")",
        "+its_nid:\"5\" +(($f:\"200\" OR $l:\"200\") ($f:\"Alpha\" OR $l:\"Alpha\"))",
      ],
      'excluded value' => [
        "(*:* -$f:\"Alpha\")",
        "(*:* -($f:\"Alpha\" OR $l:\"Alpha\"))",
      ],
      'unquoted term' => [
        "$f:200",
        "($f:200 OR $l:200)",
      ],
      'escaped quote and parentheses in values' => [
        "$f:(\"Al\\\"pha\" \"Beta (draft)\")",
        "($f:(\"Al\\\"pha\" \"Beta (draft)\") OR $l:(\"Al\\\"pha\" \"Beta (draft)\"))",
      ],
      'clause-like text inside a quoted phrase is left alone' => [
        "ss_title:\"see $f:\\\"Alpha\\\" here\"",
        "ss_title:\"see $f:\\\"Alpha\\\" here\"",
      ],
      'other fields are left alone' => [
        "+ss_title:\"x\" +{$f}_other:\"1\" +x$f:\"2\"",
        "+ss_title:\"x\" +{$f}_other:\"1\" +x$f:\"2\"",
      ],
    ];
  }

  /**
   * Tests widening the other way, as for a multisite index naming "ss_*".
   */
  public function testWidenSingleToMulti(): void {
    $this->assertSame(
      '(ss_group_access_control:"200" OR sm_group_access_control:"200")',
      LegacyAccessControlFieldSubscriber::widen('ss_group_access_control:"200"', ['ss_group_access_control' => 'sm_group_access_control'])
    );
  }

  /**
   * Tests which fields of which indexes get widened, and in which direction.
   *
   * @dataProvider providerOnPreQuery
   */
  #[DataProvider('providerOnPreQuery')]
  public function testOnPreQuery(array $fields, string $filter, string $expected, bool $solr = TRUE, bool $enabled = TRUE): void {
    new Settings($enabled ? [] : ['group_solr_legacy_access_field' => FALSE]);

    $index_fields = [];
    $solr_names = [];
    foreach ($fields as $field_id => [$datasource, $property_path, $solr_name]) {
      $field = $this->prophesize(FieldInterface::class);
      $field->getDatasourceId()->willReturn($datasource);
      $field->getPropertyPath()->willReturn($property_path);
      $index_fields[$field_id] = $field->reveal();
      $solr_names[$field_id] = $solr_name;
    }
    $index = $this->prophesize(IndexInterface::class);
    $index->getFields()->willReturn($index_fields);
    $backend = $this->prophesize($solr ? SolrBackendInterface::class : BackendInterface::class);
    if ($solr) {
      $backend->getSolrFieldNames($index->reveal())->willReturn($solr_names);
    }
    $server = $this->prophesize(ServerInterface::class);
    $server->getBackend()->willReturn($backend->reveal());
    $index->getServerInstance()->willReturn($server->reveal());
    $search_api_query = $this->prophesize(QueryInterface::class);
    $search_api_query->getIndex()->willReturn($index->reveal());

    $solarium_query = new SolariumSelectQuery();
    $solarium_query->createFilterQuery('filters_0')->setQuery($filter);
    (new LegacyAccessControlFieldSubscriber())->onPreQuery(new PreQueryEvent($search_api_query->reveal(), $solarium_query));
    $this->assertSame($expected, $solarium_query->getFilterQuery('filters_0')->getQuery());
  }

  /**
   * Data provider for testOnPreQuery().
   */
  public static function providerOnPreQuery(): array {
    // Field ID => [datasource ID, property path, Solr field name].
    $local = [
      'group_access_control' => [
        'entity:node',
        'search_api_group_access_control',
        'sm_group_access_control',
      ],
    ];
    $multisite = [
      'group_access_control' => [
        'solr_multisite_document',
        'ss_group_access_control',
        'ss_group_access_control',
      ],
    ];
    return [
      'local field (1.0.3+): also match legacy documents' => [
        $local,
        '+sm_group_access_control:"200"',
        '+(sm_group_access_control:"200" OR ss_group_access_control:"200")',
      ],
      'multisite field naming ss_: also match reindexed sites' => [
        $multisite,
        '+ss_group_access_control:"200"',
        '+(ss_group_access_control:"200" OR sm_group_access_control:"200")',
      ],
      'other Solr document fields are left alone' => [
        ['title' => ['solr_multisite_document', 'ss_title', 'ss_title']],
        '+ss_title:"x"',
        '+ss_title:"x"',
      ],
      'not a Solr backend' => [
        $local,
        '+sm_group_access_control:"200"',
        '+sm_group_access_control:"200"',
        FALSE,
      ],
      'switched off in settings.php' => [
        $local,
        '+sm_group_access_control:"200"',
        '+sm_group_access_control:"200"',
        TRUE,
        FALSE,
      ],
    ];
  }

}
