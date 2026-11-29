<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    protected $connection = 'mongodb';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $schema = Schema::connection('mongodb');

        if (! $schema->hasCollection('users')) {
            $schema->create('users', function (Blueprint $collection): void {
                $collection->unique('email');
            });
        }

        if (! $schema->hasCollection('movies')) {
            $schema->create('movies', function (Blueprint $collection): void {
                $collection->unique('tmdb_id');
            });
        }

        if (! $schema->hasCollection('swipes')) {
            $schema->create('swipes', function (Blueprint $collection): void {
                $collection->index(['user_id' => 1, 'movie_id' => 1]);
                $collection->index(['user_id' => 1, 'is_liked' => 1]);
            });
        }

        if (! $schema->hasCollection('sessions')) {
            $schema->create('sessions', function (Blueprint $collection): void {
                $collection->index('user_id');
                $collection->index('last_activity');
                $collection->expire('expires_at', 0);
            });
        }

        if (! $schema->hasCollection('cache')) {
            $schema->create('cache', function (Blueprint $collection): void {
                $collection->expire('expires_at', 0);
            });
        }

        if (! $schema->hasCollection('cache_locks')) {
            $schema->create('cache_locks', function (Blueprint $collection): void {
                $collection->expire('expires_at', 0);
            });
        }

        if (! $schema->hasCollection('password_reset_tokens')) {
            $schema->create('password_reset_tokens', function (Blueprint $collection): void {
                $collection->index('email');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $schema = Schema::connection('mongodb');

        foreach (['users', 'movies', 'swipes', 'sessions', 'cache', 'cache_locks', 'password_reset_tokens'] as $collection) {
            $schema->dropIfExists($collection);
        }
    }
};
