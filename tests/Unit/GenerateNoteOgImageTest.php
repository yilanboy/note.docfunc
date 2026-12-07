<?php

declare(strict_types=1);

use App\Actions\GenerateNoteOgImage;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('generates valid webp bytes and mime type for a note', function () {
    Cache::flush();

    $image = app(GenerateNoteOgImage::class)->handle('SpecialKeyword Title');

    expect($image['mimeType'])->toBe('image/webp')
        ->and($image['bytes'])->toStartWith('RIFF')
        ->and($image['bytes'])->toContain('WEBP');
});

it('caches generated og image bytes by title hash', function () {
    Cache::flush();

    $title = 'SpecialKeyword Title';
    $cacheKey = 'og:note:'.hash('xxh128', $title);
    $action = app(GenerateNoteOgImage::class);

    $first = $action->handle($title);

    expect(Cache::has($cacheKey))->toBeTrue()
        ->and(Cache::get($cacheKey))->toBe($first['bytes']);

    Cache::put($cacheKey, 'cached-webp-bytes', now()->addMinute());

    $cached = $action->handle($title);

    expect($cached)->toBe([
        'bytes' => 'cached-webp-bytes',
        'mimeType' => 'image/webp',
    ]);

    $different = $action->handle('Different Title');

    expect($different['mimeType'])->toBe('image/webp')
        ->and($different['bytes'])->toStartWith('RIFF')
        ->and($different['bytes'])->toContain('WEBP')
        ->and(Cache::has('og:note:'.hash('xxh128', 'Different Title')))->toBeTrue();
});
