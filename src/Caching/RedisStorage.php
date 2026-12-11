<?php declare(strict_types = 1);

namespace Contributte\Redis\Caching;

use Contributte\Redis\Serializer\DefaultSerializer;
use Contributte\Redis\Serializer\Serializer;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use Nette\Caching\Storages\Journal;
use Nette\InvalidArgumentException;
use Nette\InvalidStateException;
use Predis\ClientInterface;
use Predis\PredisException;

/**
 * @see based on original https://github.com/Kdyby/Redis
 * @phpstan-type Stored array{0: array<string, mixed>, 1: string}
 */
final class RedisStorage implements Storage
{

	public const NS_PREFIX = 'Contributte.Storage';
	private const NS_SEPARATOR = "\x00";

	// timestamp
	private const META_TIME = 'time';

	// expiration timestamp
	private const META_EXPIRE = 'expire';

	// relative (sliding) expiration
	private const META_DELTA = 'delta';

	// array of dependent items (file => timestamp)
	private const META_ITEMS = 'di';

	// array of callbacks (function, args)
	private const META_CALLBACKS = 'callbacks';

	// additional cache structure
	private const KEY = 'key';

	private ClientInterface $client;

	private Journal|null $journal;

	private Serializer $serializer;

	public function __construct(ClientInterface $client, ?Journal $journal = null, ?Serializer $serializer = null)
	{
		$this->client = $client;
		$this->journal = $journal;
		$this->serializer = $serializer ?? new DefaultSerializer();
	}

	public function setSerializer(Serializer $serializer): void
	{
		$this->serializer = $serializer;
	}

	public function getClient(): ClientInterface
	{
		return $this->client;
	}

	/**
	 * Read from cache.
	 */
	public function read(string $key): mixed
	{
		$stored = $this->doRead($key);

		if ($stored === null || !$this->verify($key, $stored[0])) {
			return null;
		}

		return $this->getUnserializedValue($stored);
	}

	/**
	 * Removes item from the cache.
	 */
	public function remove(string $key): void
	{
		$this->client->del([$this->formatEntryKey($key)]);

		if ($this->journal instanceof RedisJournal) {
			$this->journal->cleanEntry($this->formatEntryKey($key));
		}
	}

	/**
	 * Read multiple entries from cache (using mget)
	 *
	 * @param string[] $keys
	 * @return array<string, mixed>
	 */
	public function multiRead(array $keys): array
	{
		$values = [];
		foreach ($this->doMultiRead($keys) as $key => $stored) {
			$values[$key] = null;
			if ($stored !== null && $this->verify($key, $stored[0])) {
				$values[$key] = $this->getUnserializedValue($stored);
			}
		}

		return $values;
	}

	public function lock(string $key): void
	{
		// unsupported now
	}

	/**
	 * Writes item into the cache.
	 *
	 * @param mixed[] $dependencies
	 */
	public function write(string $key, mixed $data, array $dependencies): void
	{
		$meta = [
			self::META_TIME => microtime(),
		];

		$expire = $dependencies[Cache::Expire] ?? null;
		$expire = is_numeric($expire) ? (int) $expire : null;

		if ($expire !== null) {
			if (!isset($dependencies[Cache::Sliding])) {
				$meta[self::META_EXPIRE] = $expire + time(); // absolute time

			} else {
				$meta[self::META_DELTA] = $expire; // sliding time
			}
		}

		if (isset($dependencies[Cache::Items])) {
			$items = [];
			foreach ((array) $dependencies[Cache::Items] as $itemName) {
				if (!is_string($itemName) && !is_int($itemName)) {
					throw new InvalidArgumentException('Cache item dependency must be a key.');
				}

				$m = $this->readMeta((string) $itemName);
				$items[$itemName] = $m[self::META_TIME] ?? null; // may be null
			}

			$meta[self::META_ITEMS] = $items;
		}

		if (isset($dependencies[Cache::Callbacks])) {
			$meta[self::META_CALLBACKS] = $dependencies[Cache::Callbacks];
		}

		$cacheKey = $this->formatEntryKey($key);

		if (isset($dependencies[Cache::Tags]) || isset($dependencies[Cache::Priority])) {
			if ($this->journal === null) {
				throw new InvalidStateException('CacheJournal has not been provided.');
			}

			$this->journal->write($cacheKey, $dependencies);
		}

		$data = $this->serializer->serialize($data, $meta);
		$store = json_encode($meta) . self::NS_SEPARATOR . $data;

		try {
			if ($expire !== null) {
				$this->client->setex($cacheKey, $expire, $store);

			} else {
				$this->client->set($cacheKey, $store);
			}

			$this->unlock($key);

		} catch (PredisException $e) {
			$this->remove($key);

			throw new InvalidStateException($e->getMessage(), $e->getCode(), $e);
		}
	}

	/**
	 * @internal
	 */
	public function unlock(string $key): void
	{
		// unsupported
	}

	/**
	 * Removes items from the cache by conditions & garbage collector.
	 *
	 * @param mixed[] $conditions
	 */
	public function clean(array $conditions): void
	{
		// cleaning using file iterator
		if (isset($conditions[Cache::All])) {
			$this->client->flushdb();

			return;
		}

		// cleaning using journal
		if ($this->journal !== null) {
			$keys = $this->journal->clean($conditions);
			if ($keys !== null && $keys !== []) {
				$this->client->del($keys);
			}
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function readMeta(string $key): ?array
	{
		$stored = $this->doRead($key);

		if ($stored === null) {
			return null;
		}

		return $stored[0];
	}

	/**
	 * @return Stored
	 */
	private static function processStoredValue(string $key, string $storedValue): array
	{
		$parts = explode(self::NS_SEPARATOR, $storedValue, 2);
		$meta = json_decode($parts[0], true);

		return [[self::KEY => $key] + (is_array($meta) ? $meta : []), $parts[1] ?? ''];
	}

	/**
	 * Same as Cache::checkCallbacks(), for callbacks decoded from stored meta.
	 *
	 * @param mixed[] $callbacks
	 */
	private static function checkCallbacks(array $callbacks): bool
	{
		foreach ($callbacks as $callback) {
			if (!is_array($callback)) {
				return false;
			}

			$function = array_shift($callback);
			if (!is_callable($function) || !(bool) $function(...$callback)) {
				return false;
			}
		}

		return true;
	}

	private function formatEntryKey(string $key): string
	{
		return self::NS_PREFIX . ':' . str_replace(self::NS_SEPARATOR, ':', $key);
	}

	/**
	 * Verifies dependencies.
	 *
	 * @param array<string, mixed> $meta
	 */
	private function verify(string $key, array $meta): bool
	{
		do {
			$delta = $meta[self::META_DELTA] ?? null;
			$expire = $meta[self::META_EXPIRE] ?? null;

			if (is_numeric($delta)) {
				$this->client->expire($this->formatEntryKey($key), (int) $delta);

			} elseif (is_numeric($expire) && $expire < time()) {
				break;
			}

			$callbacks = $meta[self::META_CALLBACKS] ?? null;
			if (is_array($callbacks) && !self::checkCallbacks($callbacks)) {
				break;
			}

			$items = $meta[self::META_ITEMS] ?? null;
			if (is_array($items)) {
				foreach ($items as $itemKey => $time) {
					$m = $this->readMeta((string) $itemKey);
					$metaTime = $m[self::META_TIME] ?? null;
					if ($metaTime !== $time || ($m !== null && !$this->verify((string) $itemKey, $m))) {
						break 2;
					}
				}
			}

			return true;
		} while (false);

		$this->remove($key);

		return false;
	}

	/**
	 * @param Stored $stored
	 */
	private function getUnserializedValue(array $stored): mixed
	{
		return $this->serializer->unserialize($stored[1], $stored[0]);
	}

	/**
	 * @return Stored|null
	 */
	private function doRead(string $key): ?array
	{
		$stored = $this->client->get($this->formatEntryKey($key));

		// a queued Status inside a transaction is not a string either
		if (!is_string($stored) || $stored === '') {
			return null;
		}

		return self::processStoredValue($key, $stored);
	}

	/**
	 * @param string[] $keys
	 * @return array<string, Stored|null>
	 */
	private function doMultiRead(array $keys): array
	{
		$keys = array_values($keys);
		$formattedKeys = array_map([$this, 'formatEntryKey'], $keys);

		$result = [];
		foreach ($this->client->mget($formattedKeys) as $index => $stored) {
			$key = $keys[$index];
			$result[$key] = is_string($stored) && $stored !== '' ? self::processStoredValue($key, $stored) : null;
		}

		return $result;
	}

}
