<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
app_bootstrap();

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
migrate_db($db);

$old = time() - CACHE_TTL - 60;
$db->prepare('INSERT INTO response_cache (cache_key, response, fetched_at) VALUES (?, ?, ?)')
   ->execute(['k-identify', json_encode(['ok' => true, 'data' => ['repositoryName' => 'Test']]), $old]);
$db->prepare('INSERT INTO response_cache (cache_key, response, fetched_at) VALUES (?, ?, ?)')
   ->execute([identifier_page_cache_key('k-list'), json_encode(['identifiers' => [['identifier' => 'a'], ['identifier' => 'b']], 'total' => 2, 'remoteToken' => null]), $old]);

// Expired entries are not served as fresh cache hits ...
assert(get_cached($db, 'k-identify') === null);
assert(cached_identifier_page($db, 'k-list', 0) === null);

// ... but are served as stale fallback on upstream errors.
$res = stale_fallback_response($db, 'identify', 'k-identify');
assert($res['ok'] === true && $res['stale'] === true && $res['cachedAt'] === $old);
assert($res['data']['repositoryName'] === 'Test');

$res = stale_fallback_response($db, 'listIdentifiers', 'k-list');
assert($res['stale'] === true && $res['cachedAt'] === $old);
assert(count($res['data']['identifiers']) === 2 && $res['data']['cacheMode'] === 'stale');

// Page tokens keep working on a stale page.
assert(cached_identifier_page($db, 'k-list', 0, true) !== null);

// Records are never served from cache, unknown keys have no fallback.
assert(stale_fallback_response($db, 'getRecord', 'k-identify') === null);
assert(stale_fallback_response($db, 'listSets', 'missing') === null);

// Single-page results are stored for later fallback.
cache_and_slice_identifier_page($db, 'k-small', ['identifiers' => [['identifier' => 'x']], 'total' => 1]);
assert(get_cached_row($db, identifier_page_cache_key('k-small')) !== null);

// Very large repositories do not get a full harvest job.
enqueue_after_list_identifiers($db, 'https://example.org/oai', 'oai_dc', '', HARVEST_MAX_FULL_TOTAL + 1);
assert((int)$db->query('SELECT COUNT(*) FROM harvest_jobs')->fetchColumn() === 0);
enqueue_after_list_identifiers($db, 'https://example.org/oai', 'mets', '', 500);
assert((int)$db->query('SELECT COUNT(*) FROM harvest_jobs')->fetchColumn() === 1);

echo "stale fallback test passed\n";
