<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Album items keep their own media row. No foreign-key cascade: deleting
     * an album deletes its items through the models, so their files and
     * thumbnails are removed too.
     */
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->unsignedBigInteger('album_id')->nullable()->index();
            $table->unsignedInteger('position')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropIndex(['album_id']);
            $table->dropColumn(['album_id', 'position']);
        });
    }
};
