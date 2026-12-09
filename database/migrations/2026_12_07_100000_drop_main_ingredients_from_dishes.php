<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->dropColumn('main_ingredients');
        });
    }

    // Brings the column back empty: the old values are not recoverable.
    public function down(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->string('main_ingredients')->nullable()->after('calories');
        });
    }
};
