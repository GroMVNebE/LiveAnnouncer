<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('streamer');
            $t->boolean('disabled')->default(false);
            $t->string('timezone')->default('Europe/Moscow');
            $t->unsignedSmallInteger('lead_minutes')->default(60);
            $t->jsonb('templates')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
        });
        Schema::create('channels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('broadcaster_id')->nullable()->unique();
            $t->string('twitch_login')->nullable();
            $t->string('broadcaster_type')->nullable();
            $t->text('access_token')->nullable();
            $t->text('refresh_token')->nullable();
            $t->timestampTz('validated_at')->nullable();
            $t->timestampTz('next_sync_at')->nullable();
            $t->string('online_subscription')->nullable();
            $t->string('offline_subscription')->nullable();
            $t->bigInteger('chat_id')->nullable()->unique();
            $t->bigInteger('bot_id')->nullable()->unique();
            $t->text('bot_token')->nullable();
        });
        Schema::create('occurrences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->string('external_id', 512)->nullable();
            $t->boolean('recurring')->default(false);
            $t->string('title', 140);
            $t->string('category_id')->nullable();
            $t->string('category_name')->nullable();
            $t->timestampTz('starts_at');
            $t->timestampTz('ends_at');
            $t->boolean('cancelled')->default(false);
            $t->unique(['channel_id', 'external_id']);
            $t->index(['channel_id', 'starts_at']);
        });
        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->foreignId('occurrence_id')->nullable()->constrained()->nullOnDelete();
            $t->string('stream_id')->unique();
            $t->timestampTz('started_at');
            $t->timestampTz('finished_at')->nullable();
            $t->string('vod_url', 2048)->nullable();
            $t->index(['channel_id', 'started_at']);
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->foreignId('occurrence_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->foreignId('broadcast_id')->nullable()->unique()->constrained()->nullOnDelete();
            $t->string('state');
            $t->bigInteger('chat_id')->nullable();
            $t->bigInteger('bot_id')->nullable();
            $t->bigInteger('message_id')->nullable();
            $t->string('applied_hash')->nullable();
        });
        Schema::create('deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $t->string('kind');
            $t->string('status')->default('pending');
            $t->text('error')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
            $t->unique(['announcement_id', 'kind']);
        });
        Schema::create('inbound_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->string('message_id')->unique();
            $t->string('type');
            $t->jsonb('payload');
            $t->timestampTz('occurred_at');
            $t->timestampTz('processed_at')->nullable();
        });
        Schema::create('activity', function (Blueprint $t) {
            $t->id();
            $t->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $t->string('action');
            $t->text('detail');
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['channel_id', 'id']);
        });
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestampTz('failed_at')->useCurrent();
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
        Schema::create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });
    }

    public function down(): void
    {
        foreach (array_reverse(['users', 'channels', 'occurrences', 'broadcasts', 'announcements', 'deliveries', 'inbound_events', 'activity', 'jobs', 'failed_jobs', 'sessions', 'cache', 'cache_locks']) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
