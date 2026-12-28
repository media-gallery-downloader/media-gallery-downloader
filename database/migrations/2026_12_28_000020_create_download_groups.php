<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pasted lists and playlists: the downloads of one share a group. The
     * tags a download gives to what it saves are in its row's meta, and here
     * for its retries.
     */
    public function up(): void
    {
        Schema::create('download_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->timestamp('reported_at')->nullable();   // when its summary was shown
            $table->timestamps();
        });

        Schema::table('queue_items', function (Blueprint $table) {
            $table->unsignedBigInteger('download_group_id')->nullable()->index();
        });

        Schema::table('failed_downloads', function (Blueprint $table) {
            $table->json('tags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('failed_downloads', function (Blueprint $table) {
            $table->dropColumn('tags');
        });

        Schema::table('queue_items', function (Blueprint $table) {
            $table->dropIndex(['download_group_id']);
            $table->dropColumn('download_group_id');
        });

        Schema::dropIfExists('download_groups');
    }
};
