<?php

declare(strict_types=1);

namespace OffloadProject\Toggle\Commands;

use Illuminate\Console\Command;
use OffloadProject\Toggle\Support\Window;
use OffloadProject\Toggle\ToggleManager;

use function Laravel\Prompts\table;

class ListCommand extends Command
{
    protected $signature = 'toggle:list';

    protected $description = 'List all feature toggles and their current state';

    public function handle(ToggleManager $manager): int
    {
        $toggles = $manager->all();

        if (empty($toggles)) {
            $this->components->info('No toggles defined.');

            return self::SUCCESS;
        }

        table(
            headers: ['Toggle', 'Status', 'Window'],
            rows: collect($toggles)
                ->map(fn (bool $active, string $name) => [
                    $name,
                    $active ? '<fg=green>enabled</>' : '<fg=red>disabled</>',
                    $this->describeWindow($manager->window($name)),
                ])
                ->values()
                ->all(),
        );

        return self::SUCCESS;
    }

    protected function describeWindow(?Window $window): string
    {
        if ($window === null) {
            return '-';
        }

        $format = 'Y-m-d H:i T';

        $range = match (true) {
            $window->startsAt !== null && $window->endsAt !== null => $window->startsAt->format($format).' → '.$window->endsAt->format($format),
            $window->startsAt !== null => 'from '.$window->startsAt->format($format),
            default => 'until '.$window->endsAt?->format($format),
        };

        $state = match (true) {
            $window->isPending() => '<fg=yellow>pending</>',
            $window->hasEnded() => '<fg=gray>ended</>',
            default => '<fg=green>open</>',
        };

        return "{$range} ({$state})";
    }
}
