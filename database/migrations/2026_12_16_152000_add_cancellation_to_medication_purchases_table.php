<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medication_purchases', function (Blueprint $table) {
            $table->enum('status', ['requested', 'in_progress', 'received', 'partial', 'closed', 'cancelled'])->change();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('medication_purchases')->where('status', 'cancelled')->exists()) {
            throw new \RuntimeException('Cannot roll back purchase cancellation while cancelled purchases exist.');
        }

        Schema::table('medication_purchases', function (Blueprint $table) {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn(['cancellation_reason', 'cancelled_by', 'cancelled_at']);
            $table->enum('status', ['requested', 'in_progress', 'received', 'partial', 'closed'])->change();
        });
    }
};
