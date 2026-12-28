<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Favorite tags always show above the gallery; the others only in the
     * section with all tags. The tags already here all showed until now, so
     * they start as favorites.
     */
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->boolean('is_favorite')->default(false);
        });

        DB::table('tags')->update(['is_favorite' => true]);
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table) {
            $table->dropColumn('is_favorite');
        });
    }
};
