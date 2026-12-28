<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A site's own download limits; empty means the default from the settings.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->unsignedInteger('simultaneous_downloads')->nullable();
            $table->unsignedInteger('wait_min')->nullable();
            $table->unsignedInteger('wait_max')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['simultaneous_downloads', 'wait_min', 'wait_max']);
        });
    }
};
