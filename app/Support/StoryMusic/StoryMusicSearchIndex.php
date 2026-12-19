<?php

namespace App\Support\StoryMusic;

class StoryMusicSearchIndex
{
    public static function build(array $parts): string
    {
        $text = collect($parts)
            ->flatten()
            ->filter(fn ($value) => filled($value))
            ->flatMap(fn ($value) => [self::normalize((string) $value), self::latinAlias((string) $value)])
            ->filter()
            ->unique()
            ->implode(' ');

        return str($text)
            ->squish()
            ->limit(5000, '')
            ->toString();
    }

    public static function normalize(string $value): string
    {
        if(class_exists(\Normalizer::class)) {
            $value = \Normalizer::normalize($value) ?: $value;
        }

        return str($value)
            ->lower()
            ->replace(['_', '-', '#', '@'], ' ')
            ->replaceMatches('/[^\pL\pM\pN\s]+/u', ' ')
            ->squish()
            ->toString();
    }

    private static function latinAlias(string $value): string
    {
        if(! function_exists('transliterator_transliterate') || ! preg_match('/[\p{Bengali}\p{Devanagari}]/u', $value)) {
            return '';
        }

        $alias = preg_replace_callback('/[\p{Bengali}\p{Devanagari}\p{M}]+/u', static function (array $match): string {
            $word = $match[0];
            $latin = transliterator_transliterate('Any-Latin; Latin-ASCII', str_replace('ং', 'ng', $word));

            if($latin === false) {
                return $word;
            }

            // In common Roman spellings, the inherent vowel after a final consonant is often dropped.
            if(str_ends_with($latin, 'a') && preg_match('/[क-हक़-य़ক-হড়-য়]$/u', $word)) {
                return substr($latin, 0, -1);
            }

            return $latin;
        }, $value);

        return self::normalize($alias ?? $value);
    }

    public static function keywords(mixed $value): array
    {
        if(is_array($value)) {
            return collect($value)
                ->flatten()
                ->map(fn ($item) => (string) $item)
                ->flatMap(fn (string $item) => preg_split('/[,|]+/', $item) ?: [])
                ->map(fn (string $item) => trim($item))
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        return collect(preg_split('/[,|]+/', (string) $value) ?: [])
            ->map(fn (string $item) => trim($item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
