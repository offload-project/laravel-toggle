<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OffloadProject\Toggle\Drivers\ConfigDriver;
use OffloadProject\Toggle\Drivers\DatabaseDriver;
use OffloadProject\Toggle\Exceptions\ReadOnlyDriverException;
use OffloadProject\Toggle\Facades\Toggle;
use OffloadProject\Toggle\Models\Toggle as ToggleModel;
use OffloadProject\Toggle\Support\Window;
use OffloadProject\Toggle\ToggleManager;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
});

function useDatabaseDriver(): void
{
    config(['toggle.driver' => 'database']);
    app()->forgetInstance(ToggleManager::class);
    Toggle::clearResolvedInstances();
}

describe('Window', function () {
    it('treats the start as inclusive and the end as exclusive', function () {
        $window = new Window('2026-12-15 12:00:00', '2026-12-15 13:00:00');

        expect($window->contains(CarbonImmutable::parse('2026-12-15 11:59:59')))->toBeFalse()
            ->and($window->contains(CarbonImmutable::parse('2026-12-15 12:00:00')))->toBeTrue()
            ->and($window->contains(CarbonImmutable::parse('2026-12-15 12:59:59')))->toBeTrue()
            ->and($window->contains(CarbonImmutable::parse('2026-12-15 13:00:00')))->toBeFalse();
    });

    it('supports open-ended windows', function () {
        expect((new Window(endsAt: '2026-12-16'))->contains())->toBeTrue()
            ->and((new Window('2026-12-14'))->contains())->toBeTrue()
            ->and((new Window('2026-12-16'))->contains())->toBeFalse();
    });

    it('rejects an end that is not after the start', function () {
        new Window('2026-12-15 12:00:00', '2026-12-15 12:00:00');
    })->throws(InvalidArgumentException::class);

    it('reports the next transition', function () {
        $window = new Window('2026-12-16 00:00:00', '2026-12-17 00:00:00');

        expect($window->nextTransitionAfter()?->toDateTimeString())->toBe('2026-12-16 00:00:00')
            ->and($window->nextTransitionAfter(CarbonImmutable::parse('2026-12-16 06:00'))?->toDateTimeString())->toBe('2026-12-17 00:00:00')
            ->and($window->nextTransitionAfter(CarbonImmutable::parse('2026-12-18')))->toBeNull();
    });

    it('returns null from fromArray when no bounds are set', function () {
        expect(Window::fromArray(['active' => true]))->toBeNull()
            ->and(Window::fromArray(['starts_at' => '', 'ends_at' => null]))->toBeNull();
    });

    it('rejects non-date bounds in arrays', function () {
        Window::fromArray(['starts_at' => 123]);
    })->throws(InvalidArgumentException::class);
});

describe('config driver', function () {
    it('activates an array flag only inside its window', function () {
        config(['toggle.flags.sale' => ['starts_at' => '2026-12-20 00:00:00', 'ends_at' => '2026-12-27 00:00:00']]);

        expect(Toggle::active('sale'))->toBeFalse();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 00:00:00'));
        expect(Toggle::active('sale'))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-12-27 00:00:00'));
        expect(Toggle::active('sale'))->toBeFalse();
    });

    it('keeps an array flag off when active is false', function () {
        config(['toggle.flags.sale' => ['active' => false, 'starts_at' => '2026-12-01']]);

        expect(Toggle::active('sale'))->toBeFalse();
    });

    it('treats an array flag without bounds as on unless active is false', function () {
        config(['toggle.flags.on' => ['active' => true], 'toggle.flags.default-on' => []]);

        expect(Toggle::active('on'))->toBeTrue()
            ->and(Toggle::active('default-on'))->toBeTrue();
    });

    it('evaluates windows in all()', function () {
        config(['toggle.flags.sale' => ['starts_at' => '2026-12-20']]);

        expect(Toggle::all())->toMatchArray(['test-flag' => true, 'disabled-flag' => false, 'sale' => false]);
    });

    it('exposes the window for array flags only', function () {
        config(['toggle.flags.sale' => ['starts_at' => '2026-12-20']]);

        expect(Toggle::window('sale')?->startsAt?->toDateTimeString())->toBe('2026-12-20 00:00:00')
            ->and(Toggle::window('test-flag'))->toBeNull()
            ->and(Toggle::window('missing'))->toBeNull();
    });

    it('cannot schedule a config flag', function () {
        app(ConfigDriver::class)->schedule('test-flag', new Window('2026-12-20'));
    })->throws(ReadOnlyDriverException::class);

    it('cannot unschedule a config flag', function () {
        Toggle::unschedule('test-flag');
    })->throws(ReadOnlyDriverException::class);
});

describe('database driver', function () {
    beforeEach(fn () => useDatabaseDriver());

    it('schedules a new flag and enables it inside the window', function () {
        expect(Toggle::schedule('sale', '2026-12-20 00:00:00', '2026-12-27 00:00:00'))->toBeTrue();

        $row = DB::table('toggles')->where('name', 'sale')->first();
        expect((bool) $row->active)->toBeTrue()
            ->and($row->starts_at)->toBe('2026-12-20 00:00:00')
            ->and($row->ends_at)->toBe('2026-12-27 00:00:00')
            ->and(Toggle::active('sale'))->toBeFalse();

        $this->travelTo(CarbonImmutable::parse('2026-12-21'));
        expect(Toggle::active('sale'))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-12-28'));
        expect(Toggle::active('sale'))->toBeFalse();
    });

    it('accepts DateTimeInterface bounds and enums', function () {
        Toggle::schedule(WindowTestFeature::Sale, until: now()->addHour());

        expect(Toggle::active(WindowTestFeature::Sale))->toBeTrue();

        $this->travel(61)->minutes();
        expect(Toggle::active(WindowTestFeature::Sale))->toBeFalse();
    });

    it('converts bounds to the application timezone before storing', function () {
        Toggle::schedule('sale', CarbonImmutable::parse('2026-12-20 09:00:00', 'America/New_York'));

        expect(DB::table('toggles')->where('name', 'sale')->value('starts_at'))->toBe('2026-12-20 14:00:00');
    });

    it('enables a disabled flag when scheduling it', function () {
        Toggle::disable('sale');
        Toggle::schedule('sale', '2026-12-01');

        expect(Toggle::active('sale'))->toBeTrue();
    });

    it('keeps the window when enabling or disabling', function () {
        Toggle::schedule('sale', '2026-12-20');
        Toggle::disable('sale');
        Toggle::enable('sale');

        expect(Toggle::window('sale')?->startsAt?->toDateTimeString())->toBe('2026-12-20 00:00:00')
            ->and(Toggle::active('sale'))->toBeFalse();
    });

    it('unschedules a flag without changing its state', function () {
        Toggle::schedule('sale', '2026-12-20');
        expect(Toggle::active('sale'))->toBeFalse();

        expect(Toggle::unschedule('sale'))->toBeTrue()
            ->and(Toggle::window('sale'))->toBeNull()
            ->and(Toggle::active('sale'))->toBeTrue();
    });

    it('treats unscheduling an unknown flag as a no-op', function () {
        expect(Toggle::unschedule('unknown'))->toBeTrue()
            ->and(DB::table('toggles')->where('name', 'unknown')->exists())->toBeFalse();
    });

    it('requires at least one bound', function () {
        Toggle::schedule('sale');
    })->throws(InvalidArgumentException::class);

    it('rejects an inverted window', function () {
        Toggle::schedule('sale', '2026-12-27', '2026-12-20');
    })->throws(InvalidArgumentException::class);

    it('evaluates windows in all()', function () {
        Toggle::schedule('later', '2026-12-20');
        Toggle::schedule('now', '2026-12-01', '2026-12-31');

        expect(Toggle::all())->toMatchArray(['later' => false, 'now' => true]);
    });

    it('prefers the database window over a config window', function () {
        config(['toggle.flags.sale' => ['starts_at' => '2026-12-01']]);
        expect(Toggle::window('sale')?->startsAt?->toDateTimeString())->toBe('2026-12-01 00:00:00');

        Toggle::schedule('sale', '2026-12-20');
        expect(Toggle::window('sale')?->startsAt?->toDateTimeString())->toBe('2026-12-20 00:00:00');
    });

    it('keeps working before the window migration has run', function () {
        Schema::table('toggles', function (Blueprint $table) {
            $table->dropColumn(['starts_at', 'ends_at']);
        });

        DB::table('toggles')->insert(['name' => 'legacy', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $driver = app(DatabaseDriver::class);

        expect($driver->get('legacy'))->toBeTrue()
            ->and($driver->all())->toMatchArray(['legacy' => true])
            ->and($driver->window('legacy'))->toBeNull()
            ->and($driver->schedule('legacy', new Window('2026-12-20')))->toBeFalse();
    });

    it('honours windows set through the model', function () {
        ToggleModel::create(['name' => 'sale', 'active' => true, 'starts_at' => '2026-12-20 00:00:00']);

        expect(Toggle::active('sale'))->toBeFalse();

        $model = ToggleModel::where('name', 'sale')->firstOrFail();
        expect($model->starts_at?->toDateTimeString())->toBe('2026-12-20 00:00:00');
    });
});

describe('per-flag driver', function () {
    beforeEach(function () {
        config([
            'toggle.database_flags' => ['sale'],
            'toggle.flags.launch' => ['starts_at' => '2026-12-20'],
        ]);
        app()->forgetInstance(ToggleManager::class);
        Toggle::clearResolvedInstances();
    });

    it('schedules database flags', function () {
        Toggle::schedule('sale', '2026-12-01', '2026-12-31');

        expect(Toggle::active('sale'))->toBeTrue()
            ->and(Toggle::window('sale'))->not->toBeNull();
    });

    it('reads windows for config flags but cannot change them', function () {
        expect(Toggle::active('launch'))->toBeFalse()
            ->and(Toggle::window('launch')?->startsAt?->toDateTimeString())->toBe('2026-12-20 00:00:00')
            ->and(Toggle::all())->toMatchArray(['launch' => false]);

        Toggle::schedule('launch', '2026-12-01');
    })->throws(ReadOnlyDriverException::class);
});

describe('cache', function () {
    beforeEach(function () {
        config(['toggle.cache.enabled' => true, 'toggle.cache.store' => 'array', 'toggle.cache.ttl' => 3600]);
        useDatabaseDriver();
        Cache::store('array')->flush();
    });

    it('expires cached values when the window opens and closes', function () {
        Toggle::schedule('sale', now()->addMinutes(10), now()->addMinutes(20));

        expect(Toggle::active('sale'))->toBeFalse();

        $this->travel(10)->minutes();
        expect(Toggle::active('sale'))->toBeTrue();

        $this->travel(10)->minutes();
        expect(Toggle::active('sale'))->toBeFalse();
    });

    it('still caches unscheduled flags for the full TTL', function () {
        Toggle::enable('plain');
        expect(Toggle::active('plain'))->toBeTrue();

        DB::table('toggles')->where('name', 'plain')->update(['active' => false]);

        $this->travel(59)->minutes();
        expect(Toggle::active('plain'))->toBeTrue();

        $this->travel(2)->minutes();
        expect(Toggle::active('plain'))->toBeFalse();
    });

    it('clears the cache when scheduling and unscheduling', function () {
        Toggle::enable('sale');
        expect(Toggle::active('sale'))->toBeTrue();

        Toggle::schedule('sale', '2026-12-20');
        expect(Toggle::active('sale'))->toBeFalse();

        Toggle::unschedule('sale');
        expect(Toggle::active('sale'))->toBeTrue();
    });
});

it('shows windows in toggle:list', function () {
    useDatabaseDriver();
    Toggle::schedule('sale', '2026-12-20 00:00:00', '2026-12-27 00:00:00');

    Artisan::call('toggle:list');

    expect(Artisan::output())->toContain('sale')
        ->toContain('2026-12-20 00:00')
        ->toContain('pending');
});

enum WindowTestFeature: string
{
    case Sale = 'sale';
}
