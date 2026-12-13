<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('toggle.table', 'toggles');

        Schema::table($table, function (Blueprint $blueprint) use ($table) {
            if (! Schema::hasColumn($table, 'starts_at')) {
                $blueprint->timestamp('starts_at')->nullable()->after('active');
            }

            if (! Schema::hasColumn($table, 'ends_at')) {
                $blueprint->timestamp('ends_at')->nullable()->after('starts_at');
            }
        });
    }

    public function down(): void
    {
        $table = config('toggle.table', 'toggles');

        $columns = array_values(array_filter(
            ['starts_at', 'ends_at'],
            fn (string $column): bool => Schema::hasColumn($table, $column),
        ));

        if ($columns === []) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns) {
            $blueprint->dropColumn($columns);
        });
    }
};
