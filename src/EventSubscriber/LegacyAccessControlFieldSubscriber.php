<?php

namespace Drupal\group_solr\EventSubscriber;

use Drupal\Core\Site\Settings;
use Drupal\search_api_solr\Event\PreQueryEvent;
use Drupal\search_api_solr\Event\SearchApiSolrEvents;
use Drupal\search_api_solr\SolrBackendInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Matches the access control field in its pre-1.0.3 Solr field too.
 *
 * Since 1.0.3 the "Group: Access Control" field holds one value per group, so
 * Search API Solr stores it in a multi-valued "sm_*" field. Items indexed
 * before the upgrade only have the single-valued "ss_*" field, so until an
 * index is reindexed, a search filtered on the field would miss them all,
 * public items included.
 *
 * This subscriber widens every filter clause on the field to the field's other
 * format as well: sm_group_access_control:"Alpha" becomes
 * (sm_group_access_control:"Alpha" OR ss_group_access_control:"Alpha"). That
 * is the condition's meaning in both storage formats, wherever the clause is
 * nested and whatever its prefix (+, -), so it never widens access beyond what
 * the legacy index granted. Items of several private groups were indexed as
 * one "Alpha,Beta" value before 1.0.3; they are found once reindexed.
 *
 * Indexes of Solr documents (the "solr_document" and
 * "solr_multisite_document" datasources, e.g. a multisite search over the
 * documents of other sites) name the Solr field itself, usually
 * "ss_group_access_control". Their clauses are widened the other way, so they
 * also match the documents of sites that were reindexed with 1.0.3.
 *
 * @todo Remove once every index using the field has been reindexed with
 *   1.0.3 or later. Until then it can be switched off in settings.php:
 *   $settings['group_solr_legacy_access_field'] = FALSE;
 */
class LegacyAccessControlFieldSubscriber implements EventSubscriberInterface {

  /**
   * The property path of the access control field.
   */
  const PROPERTY_PATH = 'search_api_group_access_control';

  /**
   * The datasources whose fields name a Solr field as their property path.
   */
  const SOLR_DOCUMENT_DATASOURCES = ['solr_document', 'solr_multisite_document'];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [SearchApiSolrEvents::PRE_QUERY => 'onPreQuery'];
  }

  /**
   * Widens the filter queries of a search to the legacy access control field.
   *
   * @param \Drupal\search_api_solr\Event\PreQueryEvent $event
   *   The event, fired after the filter queries were built.
   */
  public function onPreQuery(PreQueryEvent $event): void {
    if (!Settings::get('group_solr_legacy_access_field', TRUE)) {
      return;
    }
    $index = $event->getSearchApiQuery()->getIndex();
    $backend = $index->getServerInstance()?->getBackend();
    if (!$backend instanceof SolrBackendInterface) {
      return;
    }
    $solr_names = $backend->getSolrFieldNames($index);
    $fields = [];
    foreach ($index->getFields() as $field_id => $field) {
      $solr_name = $solr_names[$field_id] ?? '';
      // A Solr string field: "ss_" single-valued, "sm_" multi-valued.
      if (!preg_match('/^s([sm])_(.+)$/', $solr_name, $match)) {
        continue;
      }
      $is_local = $field->getPropertyPath() === static::PROPERTY_PATH;
      $is_document = in_array($field->getDatasourceId(), static::SOLR_DOCUMENT_DATASOURCES, TRUE)
        && str_ends_with($match[2], 'group_access_control');
      if ($is_local || $is_document) {
        // The same field in the other storage format.
        $fields[$solr_name] = 's' . ($match[1] === 's' ? 'm' : 's') . '_' . $match[2];
      }
    }
    if (!$fields) {
      return;
    }
    foreach ($event->getSolariumQuery()->getFilterQueries() as $filter_query) {
      $query = $filter_query->getQuery();
      if (is_string($query) && $query !== '') {
        $filter_query->setQuery(static::widen($query, $fields));
      }
    }
  }

  /**
   * Widens each clause on the given fields to the fields' other format.
   *
   * @param string $query
   *   A Solr (standard query parser) filter query.
   * @param array $fields
   *   The Solr name of each field's other format ("ss_*" or "sm_*"), keyed by
   *   the Solr name the index uses.
   *
   * @return string
   *   The filter query, every "field:value" clause on one of the fields
   *   replaced by "(field:value OR other_field:value)". Quoted phrases are
   *   left as they are.
   */
  public static function widen(string $query, array $fields): string {
    $names = implode('|', array_map(fn($name) => preg_quote($name, '/'), array_keys($fields)));
    // A quoted phrase (skipped), or a clause on one of the fields whose value
    // is a quoted phrase, a parenthesized list or a single term.
    $phrase = '"(?:[^"\\\\]|\\\\.)*"';
    $pattern = '/' . $phrase . '|(?<![\w.])(' . $names . '):(' . $phrase . '|\((?:[^()"]|' . $phrase . ')*\)|(?:[^\s()"\\\\]|\\\\.)+)/';
    return preg_replace_callback($pattern, function (array $match) use ($fields): string {
      if (empty($match[1])) {
        return $match[0];
      }
      return '(' . $match[1] . ':' . $match[2] . ' OR ' . $fields[$match[1]] . ':' . $match[2] . ')';
    }, $query);
  }

}
