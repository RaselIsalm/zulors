<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Refresh catalogs on installations that already ran the original rebuild.
        $rebuild = require __DIR__.'/2026_12_17_000002_rebuild_story_music_search_text.php';
        $rebuild->up();
    }

    public function down(): void
    {
        // The search text remains compatible with the earlier implementation.
    }
};
