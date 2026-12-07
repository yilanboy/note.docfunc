<?php

declare(strict_types=1);

use App\Services\NoteRepository;
use Illuminate\Filesystem\Filesystem;

it('changes fingerprint when note content changes even with identical mtime', function () {
    $tempDir = sys_get_temp_dir().'/notes-fingerprint-'.uniqid('', true);
    $categoryDir = $tempDir.'/testing';
    $notePath = $categoryDir.'/01-sample.md';
    $fixedMtime = 1700000000;

    mkdir($categoryDir, 0777, true);
    file_put_contents($notePath, "# First\n\nBody v1\n");
    touch($notePath, $fixedMtime);

    try {
        config(['notes.path' => $tempDir]);
        $repository = app(NoteRepository::class);

        $before = $repository->fingerprint();

        file_put_contents($notePath, "# First\n\nBody v2\n");
        touch($notePath, $fixedMtime);

        $after = $repository->fingerprint();

        expect($after)->not->toBe($before);
    } finally {
        app(Filesystem::class)->deleteDirectory($tempDir);
    }
});

it('changes fingerprint when a note is renamed even with identical content and mtime', function () {
    $tempDir = sys_get_temp_dir().'/notes-rename-'.uniqid('', true);
    $categoryDir = $tempDir.'/testing';
    $firstPath = $categoryDir.'/01-first.md';
    $secondPath = $categoryDir.'/01-renamed.md';
    $fixedMtime = 1700000000;
    $contents = "# Same Title\n\nSame body.\n";

    mkdir($categoryDir, 0777, true);
    file_put_contents($firstPath, $contents);
    touch($firstPath, $fixedMtime);

    try {
        config(['notes.path' => $tempDir]);
        $repository = app(NoteRepository::class);

        $before = $repository->fingerprint();

        rename($firstPath, $secondPath);
        touch($secondPath, $fixedMtime);

        $after = $repository->fingerprint();

        expect($after)->not->toBe($before);
    } finally {
        app(Filesystem::class)->deleteDirectory($tempDir);
    }
});
