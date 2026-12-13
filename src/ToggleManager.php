<?php

declare(strict_types=1);

namespace OffloadProject\Toggle;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;
use OffloadProject\Toggle\Contracts\Driver;
use OffloadProject\Toggle\Contracts\SchedulableDriver;
use OffloadProject\Toggle\Exceptions\ToggleNotFoundException;
use OffloadProject\Toggle\Support\Window;
use RuntimeException;
use Throwable;

class ToggleManager
{
    protected ?CacheRepository $cache = null;

    protected ?Driver $driver = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected array $config,
        protected CacheManager $cacheManager,
    ) {}

    /**
     * Check if a toggle is active.
     */
    public function active(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);

        if (! $this->cacheEnabled()) {
            return $this->resolve($key);
        }

        try {
            $cached = $this->getCache()->get($this->cacheKey($key));

            if (is_bool($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // Cache unavailable (QueryException, PDOException, etc.) - resolve without cache
            return $this->resolve($key);
        }

        // Resolve outside the cache guard so driver errors and ToggleNotFoundException propagate.
        $value = $this->resolve($key);

        try {
            $this->getCache()->put($this->cacheKey($key), $value, $this->cacheTtlFor($key));
        } catch (Throwable) {
            // Cache unavailable - the resolved value is still correct
        }

        return $value;
    }

    /**
     * Check if a toggle is inactive.
     */
    public function inactive(string|BackedEnum $name): bool
    {
        return ! $this->active($name);
    }

    /**
     * Enable a toggle (database driver only).
     */
    public function enable(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);
        $result = $this->getDriver()->set($key, true);

        if ($result) {
            $this->forgetCache($key);
        }

        return $result;
    }

    /**
     * Disable a toggle (database driver only).
     */
    public function disable(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);
        $result = $this->getDriver()->set($key, false);

        if ($result) {
            $this->forgetCache($key);
        }

        return $result;
    }

    /**
     * Enable a toggle only within a time window (database driver only).
     *
     * Either bound may be null for an open-ended window. The start is inclusive, the end exclusive.
     */
    public function schedule(
        string|BackedEnum $name,
        DateTimeInterface|string|null $from = null,
        DateTimeInterface|string|null $until = null,
    ): bool {
        if (($from === null || $from === '') && ($until === null || $until === '')) {
            throw new InvalidArgumentException('Toggle::schedule() needs a "from" or "until" time. Use enable() for an unscheduled toggle.');
        }

        $key = $this->normalizeKey($name);
        $result = $this->getSchedulableDriver()->schedule($key, new Window($from, $until));

        if ($result) {
            $this->forgetCache($key);
        }

        return $result;
    }

    /**
     * Remove a toggle's time window, leaving its on/off state unchanged (database driver only).
     */
    public function unschedule(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);
        $result = $this->getSchedulableDriver()->unschedule($key);

        if ($result) {
            $this->forgetCache($key);
        }

        return $result;
    }

    /**
     * Get a toggle's time window, or null if it has none.
     */
    public function window(string|BackedEnum $name): ?Window
    {
        $driver = $this->getDriver();

        return $driver instanceof SchedulableDriver
            ? $driver->window($this->normalizeKey($name))
            : null;
    }

    /**
     * Delete a toggle from the database.
     */
    public function delete(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);
        $result = $this->getDriver()->delete($key);

        if ($result) {
            $this->forgetCache($key);
        }

        return $result;
    }

    /**
     * Get all defined toggles.
     *
     * @return array<string, bool>
     */
    public function all(): array
    {
        return $this->getDriver()->all();
    }

    /**
     * Clear cache for a specific toggle.
     */
    public function forgetCache(string|BackedEnum $name): bool
    {
        $key = $this->normalizeKey($name);

        try {
            return $this->getCache()->forget($this->cacheKey($key));
        } catch (Throwable) {
            // Cache unavailable
            return false;
        }
    }

    /**
     * Clear cache for all toggles.
     */
    public function flushCache(): bool
    {
        // Get toggles from driver first (let driver exceptions propagate)
        $toggles = $this->getDriver()->all();

        try {
            $cache = $this->getCache();

            foreach ($toggles as $name => $value) {
                $cache->forget($this->cacheKey($name));
            }

            return true;
        } catch (Throwable) {
            // Cache unavailable
            return false;
        }
    }

    /**
     * Set the driver instance.
     */
    public function setDriver(Driver $driver): static
    {
        $this->driver = $driver;

        return $this;
    }

    /**
     * Get the current driver instance.
     */
    public function getDriver(): Driver
    {
        if ($this->driver === null) {
            throw new RuntimeException('Toggle driver has not been set.');
        }

        return $this->driver;
    }

    /**
     * Get the current driver, requiring scheduling support.
     */
    protected function getSchedulableDriver(): SchedulableDriver
    {
        $driver = $this->getDriver();

        if (! $driver instanceof SchedulableDriver) {
            throw new RuntimeException('The toggle driver '.$driver::class.' does not support scheduling.');
        }

        return $driver;
    }

    /**
     * Resolve a toggle value from the driver.
     */
    protected function resolve(string $name): bool
    {
        $value = $this->getDriver()->get($name);

        if ($value !== null) {
            return $value;
        }

        return $this->handleUndefined($name);
    }

    /**
     * Handle undefined toggle based on config.
     */
    protected function handleUndefined(string $name): bool
    {
        $default = $this->config['default'] ?? 'false';

        return match ($default) {
            'true' => true,
            'exception' => throw new ToggleNotFoundException("Toggle '{$name}' is not defined."),
            default => false,
        };
    }

    /**
     * Normalize a toggle key from string or enum.
     */
    protected function normalizeKey(string|BackedEnum $name): string
    {
        if ($name instanceof BackedEnum) {
            return (string) $name->value;
        }

        return $name;
    }

    /**
     * Get the cache repository.
     */
    protected function getCache(): CacheRepository
    {
        if ($this->cache === null) {
            $store = $this->config['cache']['store'] ?? null;
            $this->cache = $this->cacheManager->store($store);
        }

        return $this->cache;
    }

    /**
     * Check if caching is enabled.
     */
    protected function cacheEnabled(): bool
    {
        return (bool) ($this->config['cache']['enabled'] ?? true);
    }

    /**
     * Get the cache TTL in seconds.
     */
    protected function cacheTtl(): int
    {
        return (int) ($this->config['cache']['ttl'] ?? 3600);
    }

    /**
     * Get the cache TTL for a toggle, shortened so the entry expires when its window opens or closes.
     */
    protected function cacheTtlFor(string $name): int
    {
        $ttl = $this->cacheTtl();

        if ($ttl <= 0) {
            return $ttl;
        }

        try {
            $next = $this->window($name)?->nextTransitionAfter();
        } catch (Throwable) {
            return $ttl;
        }

        if ($next === null) {
            return $ttl;
        }

        $secondsUntilTransition = $next->getTimestamp() - CarbonImmutable::now()->getTimestamp();

        return max(1, min($ttl, $secondsUntilTransition));
    }

    /**
     * Generate a cache key for a toggle.
     */
    protected function cacheKey(string $name): string
    {
        $prefix = $this->config['cache']['prefix'] ?? 'toggle:';

        return $prefix.$name;
    }
}
