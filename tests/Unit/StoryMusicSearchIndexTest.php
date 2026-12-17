<?php

namespace Tests\Unit;

use App\Support\StoryMusic\StoryMusicSearchIndex;
use PHPUnit\Framework\TestCase;

class StoryMusicSearchIndexTest extends TestCase
{
    public function test_normalization_preserves_bengali_and_devanagari_vowel_signs(): void
    {
        $this->assertSame('আমায় ভাসাইলি রে', StoryMusicSearchIndex::normalize('আমায় ভাসাইলি রে'));
        $this->assertSame('तुम ही हो', StoryMusicSearchIndex::normalize('तुम ही हो'));
        $this->assertSame('an english title', StoryMusicSearchIndex::normalize('An_English-Title!'));
    }

    public function test_index_contains_original_and_romanized_titles(): void
    {
        if(! function_exists('transliterator_transliterate')) {
            $this->markTestSkipped('The PHP intl extension is unavailable.');
        }

        $text = StoryMusicSearchIndex::build(['तुम ही हो', 'আমার সোনার বাংলা', ['An Alternate Title']]);

        $this->assertStringContainsString('तुम ही हो tum hi ho', $text);
        $this->assertStringContainsString('আমার সোনার বাংলা amar sonar bangla', $text);
        $this->assertStringContainsString('an alternate title', $text);
    }
}
