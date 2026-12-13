<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /**
     * Captions (Settings → Configuration): on, in English, plus each video's
     * own language.
     */
    public function up(): void
    {
        $this->migrator->add('maintenance.captions_enabled', true);
        $this->migrator->add('maintenance.caption_languages', ['en']);
        $this->migrator->add('maintenance.captions_own_language', true);
    }

    public function down(): void
    {
        $this->migrator->delete('maintenance.captions_enabled');
        $this->migrator->delete('maintenance.caption_languages');
        $this->migrator->delete('maintenance.captions_own_language');
    }
};
