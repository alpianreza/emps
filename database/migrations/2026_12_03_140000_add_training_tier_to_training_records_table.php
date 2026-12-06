<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('training_records', 'training_tier')) {
            Schema::table('training_records', function (Blueprint $table): void {
                $table->string('training_tier', 30)->default('mandatory')->after('category');
            });
        }

        // Backfill existing training records cleanly into 3 tiers:
        // certification (high), mandatory (medium / drills), routine (low)
        DB::statement("
            UPDATE training_records
            SET training_tier = 'certification'
            WHERE training_tier = 'mandatory'
              AND (score IS NOT NULL OR certificate_path IS NOT NULL)
        ");

        DB::statement("
            UPDATE training_records
            SET training_tier = 'routine'
            WHERE training_tier = 'mandatory'
              AND is_mandatory = false
              AND score IS NULL
              AND certificate_path IS NULL
        ");
    }

    public function down(): void
    {
        if (Schema::hasColumn('training_records', 'training_tier')) {
            Schema::table('training_records', function (Blueprint $table): void {
                $table->dropColumn('training_tier');
            });
        }
    }
};
