<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique('employees_nik_unique');
            $table->dropUnique('employees_email_unique');
            $table->index('nik', 'employees_nik_index');
            $table->index('email', 'employees_email_index');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_nik_index');
            $table->dropIndex('employees_email_index');
            $table->unique('nik', 'employees_nik_unique');
            $table->unique('email', 'employees_email_unique');
        });
    }
};
