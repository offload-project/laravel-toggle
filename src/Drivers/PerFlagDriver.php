<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Drivers;

use LogicException;
use OffloadProject\Toggle\Contracts\Driver;
use OffloadProject\Toggle\Contracts\SchedulableDriver;
use OffloadProject\Toggle\Support\Window;

class PerFlagDriver implements SchedulableDriver
{
    /**
     * @param  array<int, string>  $databaseFlags
     * @param  array<string, mixed>  $configFlags
     */
    public function __construct(
        protected ConfigDriver $configDriver,
        protected DatabaseDriver $databaseDriver,
        protected Driver $defaultDriver,
        protected array $databaseFlags,
        protected array $configFlags,
    ) {}

    public function get(string $name): ?bool
    {
        return $this->driverFor($name)->get($name);
    }

    public function set(string $name, bool $active): bool
    {
        return $this->driverFor($name)->set($name, $active);
    }

    public function delete(string $name): bool
    {
        return $this->driverFor($name)->delete($name);
    }

    public function schedule(string $name, Window $window): bool
    {
        return $this->schedulableDriverFor($name)->schedule($name, $window);
    }

    public function unschedule(string $name): bool
    {
        return $this->schedulableDriverFor($name)->unschedule($name);
    }

    public function window(string $name): ?Window
    {
        $driver = $this->driverFor($name);

        return $driver instanceof SchedulableDriver ? $driver->window($name) : null;
    }

    public function has(string $name): bool
    {
        return $this->driverFor($name)->has($name);
    }

    public function all(): array
    {
        $configResults = $this->configDriver->all();
        $dbResults = $this->databaseDriver->all();
        $databaseFlagSet = $this->databaseFlagSet();

        $result = [];

        // Config flags from config driver only
        foreach (array_keys($this->configFlags) as $flag) {
            if (! isset($databaseFlagSet[$flag])) {
                $result[$flag] = $configResults[$flag] ?? false;
            }
        }

        // Database flags from database driver
        foreach ($this->databaseFlags as $flag) {
            if (isset($dbResults[$flag])) {
                $result[$flag] = $dbResults[$flag];
            } elseif (isset($configResults[$flag])) {
                $result[$flag] = $configResults[$flag];
            }
        }

        // Unlisted flags from the default driver (reuse already-fetched results)
        $defaultAll = ($this->defaultDriver === $this->databaseDriver)
            ? $dbResults
            : (($this->defaultDriver === $this->configDriver) ? $configResults : $this->defaultDriver->all());

        foreach ($defaultAll as $flag => $value) {
            if (! array_key_exists($flag, $result)) {
                $result[$flag] = $value;
            }
        }

        return $result;
    }

    protected function driverFor(string $name): Driver
    {
        if (isset($this->databaseFlagSet()[$name])) {
            return $this->databaseDriver;
        }

        if (array_key_exists($name, $this->configFlags)) {
            return $this->configDriver;
        }

        return $this->defaultDriver;
    }

    protected function schedulableDriverFor(string $name): SchedulableDriver
    {
        $driver = $this->driverFor($name);

        if (! $driver instanceof SchedulableDriver) {
            throw new LogicException("Toggle '{$name}' resolves through ".$driver::class.', which does not support scheduling.');
        }

        return $driver;
    }

    /**
     * @return array<string, true>
     */
    protected function databaseFlagSet(): array
    {
        return array_fill_keys($this->databaseFlags, true);
    }
}
