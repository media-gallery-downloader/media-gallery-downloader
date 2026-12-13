<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A video's caption tracks, each a WebVTT file on the public disk beside
     * the video. The path is as wide as media.path (see
     * 2026_12_12_000004_widen_media_source_and_path_columns).
     */
    public function up(): void
    {
        Schema::create('captions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->string('language', 64);
            $table->string('label')->nullable();
            $table->string('source', 16);
            $table->string('path', 2048);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('captions');
    }
};
