<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\WordPress;

/**
 * A per-run lock stored as a non-autoloaded option. A fresh lock is taken
 * with one `INSERT IGNORE` on the unique option name, so of any number of
 * racing processes exactly one inserts the row. `add_option()` is not used:
 * it checks for the option and then upserts, so two processes that both
 * pass the check would both be told they won. An expired lock is taken
 * over with a conditional UPDATE, so only one process wins that too
 * (case 36: 15-minute expiry, renewed after each chunk).
 */
final class Lock
{
    public const TTL = 900;

    public function __construct(private readonly Clock $clock)
    {
    }

    public function acquire(string $name, int $ttl = self::TTL): ?string
    {
        $key = 'audiopost_lock_' . $name;
        $token = bin2hex(random_bytes(8));
        $value = ['token' => $token, 'expires' => $this->clock->now() + $ttl];
        if (self::insert($key, $value)) {
            return $token;
        }
        $current = Options::fresh($key, null);
        if (is_array($current) && (int) ($current['expires'] ?? 0) > $this->clock->now()) {
            return null;
        }
        if ($current === null) {
            // Released between our insert and our read: one more insert.
            return self::insert($key, $value) ? $token : null;
        }

        return self::swap($key, $current, $value) ? $token : null;
    }

    /**
     * Insert the lock row unless one exists. True only for the process
     * whose statement inserted it.
     *
     * @param array<string, mixed> $value
     */
    private static function insert(string $key, array $value): bool
    {
        global $wpdb;
        $won = (int) $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key,
            maybe_serialize($value)
        )) === 1;
        wp_cache_delete($key, 'options');
        wp_cache_delete('notoptions', 'options');

        return $won;
    }

    /**
     * Take over an expired lock with one conditional UPDATE, so of two
     * processes that both saw it expire only one wins. A plain delete and
     * add would let the second one delete the first one's fresh lock.
     *
     * @param array<string, mixed> $value
     */
    private static function swap(string $key, mixed $current, array $value): bool
    {
        global $wpdb;
        $won = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            maybe_serialize($value),
            $key,
            maybe_serialize($current)
        )) === 1;
        wp_cache_delete($key, 'options');
        wp_cache_delete('alloptions', 'options');

        return $won;
    }

    public function renew(string $name, string $token, int $ttl = self::TTL): bool
    {
        $key = 'audiopost_lock_' . $name;
        $current = Options::fresh($key, null);
        if (!is_array($current) || ($current['token'] ?? '') !== $token) {
            return false;
        }
        update_option($key, ['token' => $token, 'expires' => $this->clock->now() + $ttl], false);

        return true;
    }

    public function release(string $name, string $token): void
    {
        $key = 'audiopost_lock_' . $name;
        $current = Options::fresh($key, null);
        if (is_array($current) && ($current['token'] ?? '') === $token) {
            delete_option($key);
        }
    }

    public function isHeld(string $name): bool
    {
        $current = Options::fresh('audiopost_lock_' . $name, null);

        return is_array($current) && (int) ($current['expires'] ?? 0) > $this->clock->now();
    }
}
