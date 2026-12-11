<?php declare(strict_types = 1);

namespace Tests\Cases\E2E;

use Contributte\Redis\Caching\RedisJournal;
use Contributte\Redis\Caching\RedisStorage;
use Contributte\Tester\Toolkit;
use Nette\Caching\Cache;
use Predis\Client;
use Predis\Connection\ConnectionException;
use stdClass;
use Tester\Assert;
use Tester\Environment;
use Throwable;

require_once __DIR__ . '/../../bootstrap.php';

try {
	$client = new Client();
	$client->ping();
	$journal = new RedisJournal($client);
	$storage = new RedisStorage($client, $journal);
	$cache = new Cache($storage);
} catch (Throwable $e) {
	if ($e instanceof ConnectionException || str_contains($e::class, 'StreamInitException') || str_contains($e::class, 'Connection')) {
		Environment::skip('Redis not found: ' . $e->getMessage());
	}

	throw $e;
}

// Helper function for journal related tests
$generateJournalKey = static function (string $key, string $suffix, bool $addStoragePrefix): string {
	$prefix = $addStoragePrefix ? sprintf('%s:%s', RedisJournal::NS_PREFIX, RedisStorage::NS_PREFIX) : RedisJournal::NS_PREFIX;

	return sprintf('%s:%s:%s', $prefix, $key, $suffix);
};

// Basic
Toolkit::test(function () use ($cache): void {
	$cache->save('foo', 'bar');
	Assert::same('bar', $cache->load('foo'));

	$cache->remove('foo');
	Assert::same(null, $cache->load('foo'));
});

// Complex
Toolkit::test(function () use ($cache): void {
	$data = [
		'foo1' => 'bar',
		'foo2' => new stdClass(),
		'foo3' => ['bar' => 'baz'],
	];

	$cache->save('complex', $data, [Cache::EXPIRE => 6000]);
	Assert::equal($data, $cache->load('complex'));

	$cache->remove('complex');
	Assert::equal(null, $cache->load('complex'));
});

// Clean
Toolkit::test(function () use ($cache): void {
	$cache->save('foo', 'bar', [Cache::TAGS => ['tag/tag', 'tag/foo']]);
	Assert::same('bar', $cache->load('foo'));

	$cache->clean([Cache::TAGS => ['tag/foo']]);
	Assert::equal(null, $cache->load('foo'));
});

// Clean (multiple)
Toolkit::test(function () use ($cache): void {
	$cache->save('foo1', 'bar1', [Cache::TAGS => ['tag']]);
	$cache->save('foo2', 'bar2', [Cache::TAGS => ['tag']]);
	Assert::same('bar1', $cache->load('foo1'));
	Assert::same('bar2', $cache->load('foo2'));

	$cache->clean([Cache::TAGS => ['tag']]);
	Assert::equal(null, $cache->load('foo1'));
	Assert::equal(null, $cache->load('foo2'));
});

// Clean (all)
Toolkit::test(function () use ($cache): void {
	$cache->save('foo1', 'bar1', [Cache::TAGS => ['tag']]);
	$cache->save('foo2', 'bar2', [Cache::TAGS => ['tag']]);
	$cache->save('foo3', 'bar3');
	Assert::same('bar1', $cache->load('foo1'));
	Assert::same('bar2', $cache->load('foo2'));
	Assert::same('bar3', $cache->load('foo3'));

	$cache->clean([Cache::ALL => true]);
	Assert::equal(null, $cache->load('foo1'));
	Assert::equal(null, $cache->load('foo2'));
	Assert::equal(null, $cache->load('foo3'));
});

// Override
Toolkit::test(function () use ($cache): void {
	$cache->save('foo', 'bar');
	Assert::same('bar', $cache->load('foo'));
	$cache->save('foo', 'bar2');
	Assert::same('bar2', $cache->load('foo'));
});

// Expiration
Toolkit::test(function () use ($cache, $client, $generateJournalKey): void {
	// Cache may hash the key (nette/caching 3.3+), so ask it for the key it passes to the storage
	$entryKey = str_replace("\x00", ':', (fn (string $key): string => $this->generateKey($key))->call($cache, 'foo'));

	$cache->save('foo', 'bar', [Cache::EXPIRATION => 1, Cache::TAGS => ['tag']]);
	Assert::same('bar', $cache->load('foo'));
	Assert::same(1, $client->exists($generateJournalKey($entryKey, RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(1, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
	sleep(2);
	Assert::equal(null, $cache->load('foo'));
	Assert::same(0, $client->exists($generateJournalKey($entryKey, RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(0, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
});

// Priority
Toolkit::test(function () use ($cache): void {
	$cache->save('foo1', 'bar1', [Cache::PRIORITY => 40]);
	$cache->save('foo2', 'bar2', [Cache::PRIORITY => 30]);
	$cache->save('foo3', 'bar3', [Cache::PRIORITY => 20]);
	$cache->save('foo4', 'bar4', [Cache::PRIORITY => 10]);
	Assert::same('bar1', $cache->load('foo1'));
	Assert::same('bar2', $cache->load('foo2'));
	Assert::same('bar3', $cache->load('foo3'));
	Assert::same('bar4', $cache->load('foo4'));

	$cache->clean([Cache::PRIORITY => 10]);
	Assert::same('bar1', $cache->load('foo1'));
	Assert::same('bar2', $cache->load('foo2'));
	Assert::same('bar3', $cache->load('foo3'));
	Assert::same(null, $cache->load('foo4'));

	$cache->clean([Cache::PRIORITY => 30]);
	Assert::same('bar1', $cache->load('foo1'));
	Assert::same(null, $cache->load('foo2'));
	Assert::same(null, $cache->load('foo3'));
	Assert::same(null, $cache->load('foo4'));

	$cache->clean([Cache::PRIORITY => 100]);
	Assert::same(null, $cache->load('foo1'));
	Assert::same(null, $cache->load('foo2'));
	Assert::same(null, $cache->load('foo3'));
	Assert::same(null, $cache->load('foo4'));
});

// Tags cleaning
Toolkit::test(function () use ($storage, $client, $generateJournalKey): void {
	$storage->clean([Cache::ALL => true]);
	Assert::same(0, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));

	$storage->write('foo', 'bar', [Cache::TAGS => ['tag']]);
	Assert::same(1, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(1, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
	$storage->clean([Cache::TAGS => ['tag']]);
	Assert::same(0, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(0, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));

	$storage->write('foo', 'bar', [Cache::TAGS => ['tag']]);
	Assert::same(1, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(1, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
	$storage->remove('foo');
	Assert::same(0, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(0, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));

	$storage->write('foo', 'bar', [Cache::TAGS => ['tag'], Cache::PRIORITY => 1]);
	Assert::same(1, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(1, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
	$storage->clean([Cache::PRIORITY => 1]);
	Assert::same(0, $client->exists($generateJournalKey('foo', RedisJournal::SUFFIX_TAGS, true)));
	Assert::same(0, $client->exists($generateJournalKey('tag', RedisJournal::SUFFIX_KEYS, false)));
});

// Dependencies: items, callbacks, sliding expiration
Toolkit::test(function () use ($cache): void {
	$cache->save('parent', 'p');
	$cache->save('child', 'c', [Cache::Items => ['parent']]);
	Assert::same('c', $cache->load('child'));
	$cache->save('parent', 'p2');
	Assert::null($cache->load('child'));

	$cache->save('valid', 'v', [Cache::Callbacks => [['is_string', 'x']]]);
	Assert::same('v', $cache->load('valid'));
	$cache->save('invalid', 'i', [Cache::Callbacks => [['is_int', 'x']]]);
	Assert::null($cache->load('invalid'));

	$cache->save('sliding', 's', [Cache::Expire => 2, Cache::Sliding => true]);
	sleep(1);
	Assert::same('s', $cache->load('sliding'));
	sleep(1);
	Assert::same('s', $cache->load('sliding'));
	sleep(3);
	Assert::null($cache->load('sliding'));
});
