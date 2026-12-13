<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Drivers;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use OffloadProject\Toggle\Contracts\SchedulableDriver;
use OffloadProject\Toggle\Support\Window;

class DatabaseDriver implements SchedulableDriver
{
    protected ConfigDriver $configDriver;

    public function __construct(
        protected ConnectionInterface $connection,
        protected ConfigRepository $config,
    ) {
        $this->configDriver = new ConfigDriver($config);
    }

    public function get(string $name): ?bool
    {
        // Check database first
        $row = $this->findRow($name);

        if ($row !== null) {
            return $this->evaluateRow($row);
        }

        // Fall back to config
        return $this->configDriver->get($name);
    }

    public function set(string $name, bool $active): bool
    {
        try {
            $this->connection->table($this->getTable())->updateOrInsert(
                ['name' => $name],
                ['active' => $active, 'updated_at' => now()],
            );

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    public function schedule(string $name, Window $window): bool
    {
        return $this->writeWindow($name, $window, enable: true);
    }

    public function unschedule(string $name): bool
    {
        return $this->writeWindow($name, null, enable: false);
    }

    public function window(string $name): ?Window
    {
        $row = $this->findRow($name);

        if ($row !== null) {
            return Window::fromRow($row);
        }

        return $this->configDriver->window($name);
    }

    public function delete(string $name): bool
    {
        try {
            $this->connection->table($this->getTable())
                ->where('name', $name)
                ->delete();

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    public function has(string $name): bool
    {
        return $this->hasInDatabase($name) || $this->configDriver->has($name);
    }

    public function all(): array
    {
        // Merge config flags with database flags (database takes precedence)
        $configFlags = $this->configDriver->all();
        $dbFlags = $this->getAllFromDatabase();

        return array_merge($configFlags, $dbFlags);
    }

    /**
     * Rows are read with "select *" rather than naming the window columns, so the driver
     * keeps working in apps that have not yet run the starts_at / ends_at migration.
     */
    protected function findRow(string $name): ?object
    {
        try {
            return $this->connection->table($this->getTable())
                ->where('name', $name)
                ->first();
        } catch (QueryException) {
            // Table doesn't exist or other DB error, fall back gracefully
            return null;
        }
    }

    protected function evaluateRow(object $row): bool
    {
        if (! (bool) ($row->active ?? false)) {
            return false;
        }

        $window = Window::fromRow($row);

        return $window === null || $window->contains();
    }

    protected function writeWindow(string $name, ?Window $window, bool $enable): bool
    {
        $values = [
            'starts_at' => $window?->startsAt?->format('Y-m-d H:i:s'),
            'ends_at' => $window?->endsAt?->format('Y-m-d H:i:s'),
            'updated_at' => now(),
        ];

        if ($enable) {
            $values['active'] = true;
        }

        try {
            if ($this->hasInDatabase($name)) {
                $this->connection->table($this->getTable())
                    ->where('name', $name)
                    ->update($values);

                return true;
            }

            if (! $enable) {
                // Nothing stored for this flag, so there is no window to remove.
                return true;
            }

            $this->connection->table($this->getTable())
                ->insert(['name' => $name, 'created_at' => now()] + $values);

            return true;
        } catch (QueryException) {
            return false;
        }
    }

    protected function hasInDatabase(string $name): bool
    {
        try {
            return $this->connection->table($this->getTable())
                ->where('name', $name)
                ->exists();
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * @return array<string, bool>
     */
    protected function getAllFromDatabase(): array
    {
        try {
            return $this->connection->table($this->getTable())
                ->get()
                ->mapWithKeys(fn (object $row) => [(string) $row->name => $this->evaluateRow($row)])
                ->all();
        } catch (QueryException) {
            return [];
        }
    }

    protected function getTable(): string
    {
        return $this->config->get('toggle.table', 'toggles');
    }
}
