<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What was announced, to whom and when: the history list, and what a scheduled send reads.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id('announcement_id');
            $table->string('title', 160);
            $table->string('message', 500);
            $table->string('audience', 20);
            // JSON list of role or company ids; null for everyone.
            $table->text('audience_ids')->nullable();
            // dateTime, not timestamp: old MariaDB would rewrite the first timestamp on update.
            $table->dateTime('send_at');
            $table->dateTime('sent_at')->nullable();
            $table->unsignedInteger('recipients_count')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
