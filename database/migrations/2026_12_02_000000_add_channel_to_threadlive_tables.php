<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Channels (0.4.0): one backend, several websites' chats, each with its own
 * support group. Every conversation so far is the default channel's. A
 * topic number is unique only within its group, and a guest token within
 * its website, so both are unique per channel now. Published by
 * threadlive:install next to the earlier migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threadlive_conversations', function (Blueprint $table) {
            $table->string('channel', 32)->default('default')->index();
        });

        Schema::table('threadlive_conversations', function (Blueprint $table) {
            $table->dropUnique(['telegram_thread_id']);
            $table->dropUnique(['visitor_token_hash']);
            $table->unique(['channel', 'telegram_thread_id']);
            $table->unique(['channel', 'visitor_token_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('threadlive_conversations', function (Blueprint $table) {
            $table->dropUnique(['channel', 'telegram_thread_id']);
            $table->dropUnique(['channel', 'visitor_token_hash']);
            $table->unique('telegram_thread_id');
            $table->unique('visitor_token_hash');
        });

        Schema::table('threadlive_conversations', function (Blueprint $table) {
            $table->dropIndex(['channel']);
            $table->dropColumn('channel');
        });
    }
};
