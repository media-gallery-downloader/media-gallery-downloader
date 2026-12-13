<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An album is one gallery post (an Imgur album, a Reddit gallery). Its
     * items are ordinary media rows that point back at it. site_key is
     * "<gallery-dl category>:<post id>", so the same post reached by another
     * URL fills the same album.
     */
    public function up(): void
    {
        Schema::create('albums', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('source', 2048);
            $table->string('site_key')->nullable()->unique();
            $table->unsignedInteger('expected_count')->default(0);
            $table->unsignedBigInteger('cover_media_id')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('albums');
    }
};
