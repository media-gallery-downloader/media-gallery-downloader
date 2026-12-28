<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * The default download limits of each site: one download at a time, then
     * a wait of 10 to 100 seconds.
     */
    public function up(): void
    {
        $this->migrator->add('maintenance.download_simultaneous', 1);
        $this->migrator->add('maintenance.download_wait_min', 10);
        $this->migrator->add('maintenance.download_wait_max', 100);
    }

    public function down(): void
    {
        $this->migrator->delete('maintenance.download_simultaneous');
        $this->migrator->delete('maintenance.download_wait_min');
        $this->migrator->delete('maintenance.download_wait_max');
    }
};
