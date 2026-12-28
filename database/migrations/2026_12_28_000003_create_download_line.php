<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the download line needs (see App\Services\Line\DownloadLine): each
     * row's priority and the token of the run it was handed to, and each
     * lane's waits and pause. A lane is a site, or a domain without one, so
     * its state has a table of its own.
     */
    public function up(): void
    {
        Schema::table('queue_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('priority')->default(0); // lower goes first
            $table->string('run_token')->nullable();
        });

        Schema::create('lane_states', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('cooldowns');                    // Unix times
            $table->timestamp('paused_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lane_states');

        Schema::table('queue_items', function (Blueprint $table) {
            $table->dropColumn(['priority', 'run_token']);
        });
    }
};
