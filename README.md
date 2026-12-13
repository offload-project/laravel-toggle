# Laravel Toggle

[![Latest Version on Packagist](https://img.shields.io/packagist/v/offload-project/laravel-toggle.svg?style=flat-square)](https://packagist.org/packages/offload-project/laravel-toggle)
[![Tests](https://img.shields.io/github/actions/workflow/status/offload-project/laravel-toggle/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/offload-project/laravel-toggle/actions/workflows/tests.yml)
[![Build](https://img.shields.io/github/actions/workflow/status/offload-project/laravel-toggle/release.yml?label=build&style=flat-square)](https://github.com/offload-project/laravel-toggle/actions/workflows/release.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/offload-project/laravel-toggle.svg?style=flat-square)](https://packagist.org/packages/offload-project/laravel-toggle)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg?style=flat-square)](LICENSE.md)

A simple and flexible feature toggle (feature flag) package for Laravel. Control feature rollouts with config-based
flags, database-driven toggles, or both.

## Features

- **Two storage drivers** - Config (environment variables) or Database (runtime toggleable)
- **Per-flag driver routing** - Mix config and database flags in the same app via `database_flags`
- **Scheduled flags** - Limit a flag to a time window with `starts_at` / `ends_at`, from config or at runtime
- **Layered approach** - Database driver falls back to config, allowing gradual migration
- **Built-in caching** - Configurable cache store and TTL for performance
- **Blade directives** - `@toggle`, `@elsetoggle`, `@endtoggle` for clean templates
- **Enum support** - Use backed enums for type-safe toggle names
- **Artisan commands** - Scaffold new toggles and manage cache
- **Inertia integration** - Share all flags with the frontend via middleware
- **Configurable defaults** - Return false, true, or throw exceptions for undefined toggles

## Table of Contents

- [Why Laravel Toggle?](#why-laravel-toggle)
- [Requirements](#requirements)
- [Installation](#installation)
- [Quick Start](#quick-start)
    - [Define a toggle in config](#define-a-toggle-in-config)
    - [Check toggles in code](#check-toggles-in-code)
    - [Use Blade directives](#use-blade-directives)
- [Configuration](#configuration)
    - [Driver](#driver)
    - [Per-flag driver routing](#per-flag-driver-routing)
    - [Default behavior for undefined toggles](#default-behavior-for-undefined-toggles)
    - [Caching](#caching)
- [Usage](#usage)
    - [Facade methods](#facade-methods)
    - [Scheduled flags](#scheduled-flags)
    - [Using enums](#using-enums)
    - [Eloquent model](#eloquent-model)
    - [Inertia](#inertia)
- [Artisan Commands](#artisan-commands)
- [AI Coding Assistant Skill](#ai-coding-assistant-skill)
- [Testing](#testing)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)

## Why Laravel Toggle?

Laravel's first-party [Pennant](https://github.com/laravel/pennant) package is designed for user-segmented rollouts and
A/B testing. Laravel Toggle is simpler — it's for global on/off switches controlled by environment variables or database
records, with no user resolution or driver complexity.

## Requirements

- PHP 8.3+
- Laravel 11/12/13

## Installation

```bash
composer require offload-project/laravel-toggle

php artisan vendor:publish --tag=toggle-config
```

If using the database driver, publish and run the migrations:

```bash
php artisan vendor:publish --tag=toggle-migrations
php artisan migrate
```

## Quick Start

### Define a toggle in config

Add your feature flags to `config/toggle.php`:

```php
'flags' => [
    'new-checkout' => env('TOGGLE_NEW_CHECKOUT', false),
    'dark-mode' => env('TOGGLE_DARK_MODE', true),
],
```

### Check toggles in code

```php
use OffloadProject\Toggle\Facades\Toggle;

if (Toggle::active('new-checkout')) {
    // New checkout flow
}

if (Toggle::inactive('dark-mode')) {
    // Light mode only
}
```

### Use Blade directives

```blade
@toggle('new-checkout')
    <x-new-checkout-form />
@elsetoggle
    <x-legacy-checkout-form />
@endtoggle
```

## Configuration

### Driver

Set the driver in your `.env` file:

```env
TOGGLE_DRIVER=config   # Read-only, uses config/toggle.php flags
TOGGLE_DRIVER=database # Read-write, falls back to config
```

The **config driver** is read-only at runtime — values come from environment variables and config files.

The **database driver** checks the database first, then falls back to config values. This allows you to define defaults
in config while overriding specific toggles at runtime.

### Per-flag driver routing

You can mix both drivers in the same application. Define config-driven flags in `flags` and list database-driven flags
in `database_flags`:

```php
// config/toggle.php

'flags' => [
    // Config-driven, read-only — controlled by .env
    'new-checkout' => env('TOGGLE_NEW_CHECKOUT', false),
    'dark-mode' => env('TOGGLE_DARK_MODE', true),
],

'database_flags' => [
    // Database-driven, mutable at runtime via Toggle::enable() / Toggle::disable()
    'maintenance-banner',
    'beta-access',
],
```

Resolution logic:

- Flags in `database_flags` always use the database driver (with config fallback)
- Flags in `flags` always use the config driver (read-only)
- Unlisted flags use the global `driver` setting

This lets you keep stable flags in `.env` while allowing runtime control over flags that need to change without a
deploy.

### Default behavior for undefined toggles

```env
TOGGLE_DEFAULT=false     # Return false (default)
TOGGLE_DEFAULT=true      # Return true
TOGGLE_DEFAULT=exception # Throw ToggleNotFoundException
```

### Caching

```env
TOGGLE_CACHE_ENABLED=true
TOGGLE_CACHE_STORE=redis  # null uses default cache store
TOGGLE_CACHE_TTL=3600     # seconds
```

## Usage

### Facade methods

```php
use OffloadProject\Toggle\Facades\Toggle;

// Check if active
Toggle::active('feature-name');    // bool
Toggle::inactive('feature-name');  // bool

// Modify toggles (database driver only)
Toggle::enable('feature-name');   // Enable a toggle
Toggle::disable('feature-name');  // Disable a toggle
Toggle::delete('feature-name');   // Remove from database

// Limit a toggle to a time window (database driver only)
Toggle::schedule('feature-name', from: '2026-12-20', until: '2026-12-27');
Toggle::unschedule('feature-name'); // Remove the window, keep the on/off state
Toggle::window('feature-name');     // Window|null

// Get all toggles
Toggle::all(); // ['feature-name' => true, ...]

// Cache management
Toggle::forgetCache('feature-name'); // Clear specific toggle
Toggle::flushCache();                // Clear all toggles
```

### Scheduled flags

A flag can be limited to a time window. It's active only when it's enabled **and** the current time is inside the
window. The start is inclusive, the end is exclusive, and either bound can be left open. Times use the application
timezone.

In config, use an array instead of a boolean. `active` defaults to `true`:

```php
// config/toggle.php

'flags' => [
    'holiday-sale' => [
        'starts_at' => '2026-12-20 00:00',
        'ends_at' => '2026-12-27 00:00',
    ],
    'new-pricing' => [
        'active' => env('TOGGLE_NEW_PRICING', true),
        'starts_at' => env('TOGGLE_NEW_PRICING_STARTS_AT'),
    ],
],
```

For database flags, schedule them at runtime. `schedule()` also enables the flag; `enable()` and `disable()` keep an
existing window:

```php
use OffloadProject\Toggle\Facades\Toggle;

Toggle::schedule('holiday-sale', from: '2026-12-20', until: '2026-12-27');
Toggle::schedule('beta-access', from: now()->addDay());  // open-ended
Toggle::schedule('legacy-banner', until: now()->addWeek());

Toggle::unschedule('holiday-sale'); // remove the window; the flag stays enabled

$window = Toggle::window('holiday-sale'); // OffloadProject\Toggle\Support\Window|null
$window?->startsAt; // CarbonImmutable|null
$window?->endsAt;   // CarbonImmutable|null
```

Cached values expire when a window opens or closes, so a scheduled flag flips on time even with a long cache TTL.
`toggle:list` shows each flag's window and whether it's pending, open or ended.

Existing installs need the new columns. Publish and run the migrations again:

```bash
php artisan vendor:publish --tag=toggle-migrations
php artisan migrate
```

Until the migration has run, database flags keep working without windows, and `Toggle::schedule()` returns `false`.

### Using enums

Define your toggles as a backed enum for type safety:

```php
enum Feature: string
{
    case NewCheckout = 'new-checkout';
    case DarkMode = 'dark-mode';
    case BetaFeatures = 'beta-features';
}
```

Use the enum directly:

```php
use App\Enums\Feature;

if (Toggle::active(Feature::NewCheckout)) {
    // ...
}

Toggle::enable(Feature::BetaFeatures);
```

### Eloquent model

When using the database driver, you can also use the `Toggle` model directly:

```php
use OffloadProject\Toggle\Models\Toggle;

// Query toggles
$toggle = Toggle::where('name', 'new-checkout')->first();

// Create or update
Toggle::updateOrCreate(
    ['name' => 'new-checkout'],
    ['active' => true]
);
```

The model automatically clears the cache when toggles are saved or deleted.

### Inertia

Share all toggles with your frontend by using the provided Inertia middleware. Replace your `HandleInertiaRequests`
middleware in `bootstrap/app.php`:

```php
use OffloadProject\Toggle\Middleware\ShareTogglesWithInertia;

->withMiddleware(function (Middleware $middleware) {
    $middleware->web(append: [
        ShareTogglesWithInertia::class,
    ]);
})
```

All toggles will be available as the `flags` prop in your frontend:

```js
// Vue/React
const {flags} = usePage().props

if (flags.newCheckout) {
    // Show new checkout
}
```

## Artisan Commands

### List all toggles

```bash
php artisan toggle:list
```

Displays a table of all defined toggles, their current state, and any time window.

### Create a toggle

```bash
# Create a config-based toggle
php artisan toggle:create new-feature

# Create as active by default
php artisan toggle:create new-feature --active

# Also create a database record
php artisan toggle:create new-feature --active --db
```

This command will:

- Add the flag to `config/toggle.php`
- Add the environment variable to `.env`
- Optionally create a database record

### Clear cache

```bash
# Clear all toggle caches
php artisan toggle:cache-clear

# Clear a specific toggle
php artisan toggle:cache-clear new-feature
```

## AI Coding Assistant Skill

This package ships a [Laravel Boost](https://skills.laravel.cloud/) skill so coding assistants (Claude Code, Cursor,
etc.) follow the package's conventions when generating code. Install it in your app with:

```bash
php artisan boost:add-skill offload-project/laravel-toggle
```

The skill source lives at [`skills/SKILL.md`](skills/SKILL.md).

## Testing

```bash
composer test
```

## Contributing

Contributions are welcome! Please see the documents below before getting started.

- [Contributing Guide](CONTRIBUTING.md) — setup, workflow, commit conventions, and PR process
- [Code of Conduct](CODE_OF_CONDUCT.md) — expectations for participation in this project

## Security

- [Security Policy](SECURITY.md) — how to report a vulnerability privately

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
