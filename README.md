# Search API Solr Field for Access Control with Group
This module add a field processed to determine access control based on Group

# Installation
By composer: 

````
composer require digitalutsc/group_solr
````
## Work with views

- Create a view as normal
- Add a filter "Access control: Access Control Filter - Configurable with Group"
- Save the view

## Work with Federated Search

- Required modules: 
  * Federated Search Front-end user interface: https://github.com/digitalutsc/drupal_ajax_solr 
  * Add a Search Api Solr field for Access Control with Group: https://github.com/digitalutsc/group_solr

- In `/admin/config/search/search-api/index/default_solr_index/fields`, Click Add fields > General > Group: Access Control (search_api_group_access_control) 

## How does it work ?
  - Every time a node or media is indexed to Solr, this field will be processed by checking the access control configuration which is setup with Group module. It will determine the entity to be public or private for annonymous users
  - Field's values to be indexed to Solr:
    - Public: 200 
    - Private: 403

## Upgrading from 1.0.2 or earlier
  - Since 1.0.3 an item in several private groups is indexed with one value per group, so the
    field is multi-valued: on Solr it moves from `ss_group_access_control` to
    `sm_group_access_control`. Run `drush updb`, then reindex (`drush search-api:index`).
  - Until an index is reindexed, searches through Search API (views with the access control
    filter) also match the old `ss_*` field, so nothing disappears in the meantime. Items of
    several private groups are found once they are reindexed.
  - Indexes of Solr documents (e.g. a multisite index over other sites' documents) name the Solr
    field directly, usually `property_path: ss_group_access_control`. Their filters also match
    `sm_group_access_control`, so they keep finding the documents of sites that were reindexed.
    Point them at `sm_group_access_control` once every site is reindexed.
  - When every index has been reindexed, switch the fallback off in `settings.php`:
    `$settings['group_solr_legacy_access_field'] = FALSE;`
  - Clients that query Solr directly, such as the Federated Search front end, are not covered:
    if they name `ss_group_access_control`, point them at `sm_group_access_control`.
