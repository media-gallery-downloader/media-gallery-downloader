<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // gallery-dl Update Schedule
        $this->migrator->add('maintenance.gallerydl_schedule_days', []);
        $this->migrator->add('maintenance.gallerydl_schedule_time', null);
    }

    public function down(): void
    {
        $this->migrator->delete('maintenance.gallerydl_schedule_days');
        $this->migrator->delete('maintenance.gallerydl_schedule_time');
    }
};
