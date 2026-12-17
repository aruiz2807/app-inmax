<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("
            ALTER TABLE medication_purchases
            MODIFY COLUMN status
            ENUM('requested','in_progress','received','partial','closed')
            NOT NULL
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("
            ALTER TABLE medication_purchases
            MODIFY COLUMN status
            ENUM('requested','received','partial','closed')
            NOT NULL
        ");
    }
};
