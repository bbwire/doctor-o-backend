<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Needed for "waiting room" flow where a consultation may be created
        // before a doctor is assigned.
        //
        // Tests run against SQLite, and SQLite doesn't support "ALTER TABLE ... MODIFY",
        // so this migration must be a no-op there.
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        match ($driver) {
            'mysql' => DB::statement('ALTER TABLE consultations MODIFY doctor_id BIGINT UNSIGNED NULL'),
            'pgsql' => DB::statement('ALTER TABLE consultations ALTER COLUMN doctor_id DROP NOT NULL'),
            default => throw new \RuntimeException("Unsupported driver [{$driver}] for this migration."),
        };
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        match ($driver) {
            'mysql' => DB::statement('ALTER TABLE consultations MODIFY doctor_id BIGINT UNSIGNED NOT NULL'),
            'pgsql' => DB::statement('ALTER TABLE consultations ALTER COLUMN doctor_id SET NOT NULL'),
            default => throw new \RuntimeException("Unsupported driver [{$driver}] for this migration."),
        };
    }
};

