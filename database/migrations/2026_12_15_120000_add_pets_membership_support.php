<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->enum('category', ['Standard', 'Pet'])->default('Standard')->after('type');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('pet_race', 100)->nullable()->after('passport');
        });

        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE doctors MODIFY COLUMN type ENUM('Doctor', 'Provider', 'Pet') NOT NULL");
            DB::statement("ALTER TABLE plans MODIFY COLUMN type ENUM('Individual', 'Group', 'Pet') NOT NULL");
            DB::statement("ALTER TABLE policies MODIFY COLUMN type ENUM('Individual', 'Group', 'Member', 'Pet') NOT NULL DEFAULT 'Individual'");
            DB::statement("ALTER TABLE policies MODIFY COLUMN number VARCHAR(30) NOT NULL");
        } else {
            Schema::table('doctors', function (Blueprint $table) {
                $table->enum('type', ['Doctor', 'Provider', 'Pet'])->change();
            });

            Schema::table('plans', function (Blueprint $table) {
                $table->enum('type', ['Individual', 'Group', 'Pet'])->change();
            });

            Schema::table('policies', function (Blueprint $table) {
                $table->enum('type', ['Individual', 'Group', 'Member', 'Pet'])->default('Individual')->change();
                $table->string('number', 30)->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE policies MODIFY COLUMN number VARCHAR(20) NOT NULL");
            DB::statement("ALTER TABLE policies MODIFY COLUMN type ENUM('Individual', 'Group', 'Member') NOT NULL DEFAULT 'Individual'");
            DB::statement("ALTER TABLE plans MODIFY COLUMN type ENUM('Individual', 'Group') NOT NULL");
            DB::statement("ALTER TABLE doctors MODIFY COLUMN type ENUM('Doctor', 'Provider') NOT NULL");
        } else {
            Schema::table('policies', function (Blueprint $table) {
                $table->string('number', 20)->change();
                $table->enum('type', ['Individual', 'Group', 'Member'])->default('Individual')->change();
            });

            Schema::table('plans', function (Blueprint $table) {
                $table->enum('type', ['Individual', 'Group'])->change();
            });

            Schema::table('doctors', function (Blueprint $table) {
                $table->enum('type', ['Doctor', 'Provider'])->change();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('pet_race');
        });

        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
