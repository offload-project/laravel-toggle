<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Contracts;

use OffloadProject\Toggle\Support\Window;

/**
 * A driver that supports time-windowed toggles.
 *
 * Kept separate from Driver so custom drivers written against the original
 * contract keep working; they simply don't support scheduling.
 */
interface SchedulableDriver extends Driver
{
    /**
     * Enable a flag and restrict it to the given window.
     *
     * @return bool Whether the operation was successful
     */
    public function schedule(string $name, Window $window): bool;

    /**
     * Remove a flag's window, leaving its on/off state unchanged.
     *
     * @return bool Whether the operation was successful
     */
    public function unschedule(string $name): bool;

    /**
     * Get a flag's window, or null if it has none (or is not defined by this driver).
     */
    public function window(string $name): ?Window;
}
