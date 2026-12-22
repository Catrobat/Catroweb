# Search index

Elasticsearch holds the search indexes `app_program`, `app_user` and `app_studio` (`config/packages/fos_elastica.php`). The database is the source of truth; the indexes are rebuilt from it.

## When Elasticsearch is down

Only the search is unavailable. The Doctrine listeners of the three indexes update the index in the same request, right after the database was written. Their object persister is wrapped in `App\Utils\OutageTolerantObjectPersister` (registered in `Kernel::process()`), which catches an unreachable cluster, a timeout and a 5xx answer, logs an error (`The search index could not be updated …`) and carries on. Login, registration, uploads, and hiding or deleting content therefore keep working.

A 4xx answer from Elasticsearch (a wrong mapping or query) is a bug and still fails the request. `fos:elastica:populate` and `fos:elastica:reset` use the bundle's own persisters, so a rebuild during an outage fails loudly.

## After an outage

The index misses every change made while Elasticsearch was down (new, edited, hidden or deleted content). Search the logs for `The search index could not be updated`; if it appears, rebuild the index once Elasticsearch is back:

```sh
sudo -n -u www-data /usr/bin/php bin/console fos:elastica:populate
```

The `app_doc` index is separate: it is rebuilt by `catrobat:docs:sync` ([User-Docs.md](./User-Docs.md)).
