<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An album item's source is its file's URL, and CDN URLs (signed query
     * strings) run past 255 characters. A file name may take 255 bytes, so
     * its path and URL, with their prefixes, can too. MySQL refuses a value
     * longer than its column; SQLite doesn't check. None of these columns is
     * indexed.
     */
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->string('source', 2048)->default('local')->change();
            $table->string('path', 2048)->change();
            $table->string('url', 2048)->change();
            $table->string('thumbnail_path', 2048)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->string('source')->default('local')->change();
            $table->string('path')->change();
            $table->string('url')->change();
            $table->string('thumbnail_path')->nullable()->change();
        });
    }
};
