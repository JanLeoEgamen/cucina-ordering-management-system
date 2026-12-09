<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The Dish Masterlist follows the company item list (App\Support\ItemSync), and a dish that is not
// there yet is asked for (Request Dish).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            // i_bositemcode: which source item a dish is. Soft deleted rows keep it, so a returning item is restored.
            $table->string('item_code', 50)->nullable()->unique()->after('dish_id');
            $table->dateTime('source_created_at')->nullable();
            $table->dateTime('source_updated_at')->nullable();
        });

        Schema::create('dish_requests', function (Blueprint $table) {
            $table->id('dish_request_id');
            $table->string('dish_name');
            $table->string('notes', 500)->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('dish_id')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dish_requests');

        Schema::table('dishes', function (Blueprint $table) {
            $table->dropUnique(['item_code']);
            $table->dropColumn(['item_code', 'source_created_at', 'source_updated_at']);
        });
    }
};
