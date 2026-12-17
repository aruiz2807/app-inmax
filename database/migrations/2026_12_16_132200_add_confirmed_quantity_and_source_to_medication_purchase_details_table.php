<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('medication_purchase_details', function (Blueprint $table) {
            $table->integer('confirmed_quantity')->default(0)->after('received_quantity');
            $table->string('source')->default('purchase')->after('confirmed_quantity');
        });
    }

    public function down(): void
    {
        Schema::table('medication_purchase_details', function (Blueprint $table) {
            $table->dropColumn(['confirmed_quantity', 'source']);
        });
    }
};
