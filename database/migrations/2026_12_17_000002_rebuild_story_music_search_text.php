<?php

use App\Models\StoryMusicTrack;
use App\Support\StoryMusic\StoryMusicSearchIndex;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        StoryMusicTrack::query()
            ->select(['id', 'title', 'artist', 'source', 'mood', 'genre', 'collection', 'tags', 'meta', 'search_text'])
            ->chunkById(200, function ($tracks) {
                foreach($tracks as $track) {
                    $searchText = StoryMusicSearchIndex::build([
                        $track->title, $track->artist, $track->source, $track->mood, $track->genre,
                        $track->collection, $track->tags, data_get($track->meta, 'album'),
                        data_get($track->meta, 'category'), data_get($track->meta, 'source_caption'),
                        data_get($track->meta, 'recognition.title'), data_get($track->meta, 'recognition.artist'),
                        data_get($track->meta, 'recognition.album'), data_get($track->meta, 'lyrics_keywords'),
                        data_get($track->meta, 'search_keywords'),
                    ]);

                    if($track->search_text !== $searchText) {
                        $update = StoryMusicTrack::query()->toBase()->where('id', $track->id);
                        $track->search_text === null
                            ? $update->whereNull('search_text')
                            : $update->where('search_text', $track->search_text);

                        $update->update(['search_text' => $searchText]);
                    }
                }
            });
    }

    public function down(): void
    {
        // The rebuilt search text is compatible with the earlier search implementation.
    }
};
