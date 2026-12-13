<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Drivers;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use OffloadProject\Toggle\Contracts\SchedulableDriver;
use OffloadProject\Toggle\Exceptions\ReadOnlyDriverException;
use OffloadProject\Toggle\Support\Window;

/**
 * Reads flags from config('toggle.flags').
 *
 * A flag is either a boolean, or an array with optional "active" (default true),
 * "starts_at" and "ends_at" keys for a time-windowed flag.
 */
class ConfigDriver implements SchedulableDriver
{
    public function __construct(
        protected ConfigRepository $config,
    ) {}

    public function get(string $name): ?bool
    {
        $flags = $this->flags();

        if (! array_key_exists($name, $flags)) {
            return null;
        }

        return $this->evaluate($flags[$name]);
    }

    public function set(string $name, bool $active): bool
    {
        throw ReadOnlyDriverException::cannotSet($name);
    }

    public function delete(string $name): bool
    {
        throw ReadOnlyDriverException::cannotDelete($name);
    }

    public function schedule(string $name, Window $window): bool
    {
        throw ReadOnlyDriverException::cannotSchedule($name);
    }

    public function unschedule(string $name): bool
    {
        throw ReadOnlyDriverException::cannotSchedule($name);
    }

    public function window(string $name): ?Window
    {
        $value = $this->flags()[$name] ?? null;

        return is_array($value) ? Window::fromArray($value) : null;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->flags());
    }

    public function all(): array
    {
        return array_map(fn ($value) => $this->evaluate($value), $this->flags());
    }

    protected function evaluate(mixed $value): bool
    {
        if (! is_array($value)) {
            return (bool) $value;
        }

        if (! (bool) ($value['active'] ?? true)) {
            return false;
        }

        $window = Window::fromArray($value);

        return $window === null || $window->contains();
    }

    /**
     * @return array<string, mixed>
     */
    protected function flags(): array
    {
        return $this->config->get('toggle.flags', []);
    }
}
