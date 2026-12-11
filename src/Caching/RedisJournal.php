<?php declare(strict_types = 1);

namespace Contributte\Redis\Caching;

use Nette\Caching\Cache;
use Nette\Caching\Storages\Journal;
use Predis\ClientInterface;

/**
 * @see based on original https://github.com/Kdyby/Redis
 */
final class RedisJournal implements Journal
{

	public const NS_PREFIX = 'Contributte.Journal';

	public const KEY_PRIORITY = 'priority';
	public const SUFFIX_TAGS = 'tags';
	public const SUFFIX_KEYS = 'keys';

	private ClientInterface $client;

	public function __construct(ClientInterface $client)
	{
		$this->client = $client;
	}

	/**
	 * Writes entry information into the journal.
	 *
	 * @param array<string, mixed> $dependencies
	 */
	public function write(string $key, array $dependencies): void
	{
		$this->cleanEntry($key);

		$this->client->multi();

		$usedKeys = [];

		// add entry to each tag & tag to entry
		$tags = self::toStrings($dependencies[Cache::Tags] ?? []);
		foreach (array_unique($tags) as $tag) {
			$usedKeys[] = $keySuffixKeys = $this->formatKey($tag, self::SUFFIX_KEYS);
			$usedKeys[] = $keySuffixTags = $this->formatKey($key, self::SUFFIX_TAGS);

			$this->client->sadd($keySuffixKeys, [$key]);
			$this->client->sadd($keySuffixTags, [$tag]);
		}

		$priority = $dependencies[Cache::Priority] ?? null;
		if (is_numeric($priority)) {
			$usedKeys[] = $keyPriority = $this->formatKey(self::KEY_PRIORITY);

			$this->client->zadd($keyPriority, [$key => (int) $priority]);
		}

		$expire = $dependencies[Cache::Expire] ?? null;
		if (is_numeric($expire)) {
			foreach ($usedKeys as $usedKey) {
				$this->client->expire($usedKey, (int) $expire);
			}
		}

		$this->client->exec();
	}

	/**
	 * Deletes all keys from associated tags and all priorities
	 *
	 * @param string[]|string $keys
	 */
	public function cleanEntry(array|string $keys): void
	{
		foreach (is_array($keys) ? $keys : [$keys] as $key) {
			$entries = $this->entryTags($key);

			$this->client->multi();
			foreach ($entries as $tag) {
				$this->client->srem($this->formatKey($tag, self::SUFFIX_KEYS), $key);
			}

			// drop tags of entry and priority, in case there are some
			$this->client->del($this->formatKey($key, self::SUFFIX_TAGS));
			$this->client->zrem($this->formatKey(self::KEY_PRIORITY), $key);

			$this->client->exec();
		}
	}

	/**
	 * Cleans entries from journal.
	 *
	 * @param array<string, mixed> $conditions
	 * @return list<string>|null of removed items or NULL when performing a full cleanup
	 */
	public function clean(array $conditions): ?array
	{
		if (isset($conditions[Cache::All])) {
			$all = $this->client->keys(self::NS_PREFIX . ':*');

			$this->client->multi();
			call_user_func_array([$this->client, 'del'], $all);
			$this->client->exec();

			return null;
		}

		$entries = [];
		if (isset($conditions[Cache::Tags])) {
			foreach (self::toStrings($conditions[Cache::Tags]) as $tag) {
				$found = $this->tagEntries($tag);
				$this->cleanEntry($found);
				$entries = array_merge($entries, $found);
			}
		}

		$priority = $conditions[Cache::Priority] ?? null;
		if (is_numeric($priority)) {
			$found = $this->priorityEntries((int) $priority);
			$this->cleanEntry($found);
			$entries = array_merge($entries, $found);
		}

		return array_values(array_unique($entries));
	}

	/**
	 * @return list<string>
	 */
	private static function toStrings(mixed $values): array
	{
		$result = [];
		foreach ((array) $values as $value) {
			if (is_scalar($value)) {
				$result[] = (string) $value;
			}
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function priorityEntries(int $priority): array
	{
		return self::toStrings($this->client->zrangebyscore($this->formatKey(self::KEY_PRIORITY), 0, $priority));
	}

	/**
	 * @return list<string>
	 */
	private function entryTags(string $key): array
	{
		return self::toStrings($this->client->smembers($this->formatKey($key, self::SUFFIX_TAGS)));
	}

	/**
	 * @return list<string>
	 */
	private function tagEntries(string $tag): array
	{
		return self::toStrings($this->client->smembers($this->formatKey($tag, self::SUFFIX_KEYS)));
	}

	private function formatKey(string $key, ?string $suffix = null): string
	{
		return self::NS_PREFIX . ':' . $key . ($suffix !== null ? ':' . $suffix : '');
	}

}
