<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * How many downloads run at once, all sites together.
     */
    public function up(): void
    {
        $this->migrator->add('maintenance.download_max_running', 4);
    }

    public function down(): void
    {
        $this->migrator->delete('maintenance.download_max_running');
    }
};
