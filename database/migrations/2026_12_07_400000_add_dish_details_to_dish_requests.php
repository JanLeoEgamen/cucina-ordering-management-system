<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A dish request carries the dish's details; the sync copies them onto the dish it approves.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dish_requests', function (Blueprint $table) {
            $table->text('dish_types')->nullable(); // JSON list of dish_type_id
            $table->string('description')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->integer('calories')->nullable();
            $table->boolean('includes_rice')->default(false);
            $table->string('image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dish_requests', function (Blueprint $table) {
            $table->dropColumn(['dish_types', 'description', 'price', 'calories', 'includes_rice', 'image']);
        });
    }
};
