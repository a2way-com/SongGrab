<?php

use SongGrab\YouTubeLink;

it('recognises the YouTube and YouTube Music link forms', function (string $input, string $kind, string $canonical) {
    $link = YouTubeLink::fromText($input);

    expect($link->kind)->toBe($kind)
        ->and($link->canonical)->toBe($canonical);
})->with([
    'watch' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'youtube music watch' => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ&si=abc', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'watch with playlist' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=RDdQw4w9WgXcQ', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'short link' => ['https://youtu.be/dQw4w9WgXcQ?t=42', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'mobile watch' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ', 'video', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'youtube playlist' => ['https://www.youtube.com/playlist?list=PL123abc_-', 'playlist', 'https://www.youtube.com/playlist?list=PL123abc_-'],
    'youtube music playlist' => ['https://music.youtube.com/playlist?list=OLAK5uy_abc123', 'playlist', 'https://music.youtube.com/playlist?list=OLAK5uy_abc123'],
]);

it('finds the first link inside shared text and trims trailing punctuation', function () {
    $link = YouTubeLink::fromText('Listen to this: https://music.youtube.com/watch?v=dQw4w9WgXcQ).');

    expect($link->videoId)->toBe('dQw4w9WgXcQ');
});

it('accepts a bare youtube link', function () {
    $link = YouTubeLink::fromText('music.youtube.com/watch?v=dQw4w9WgXcQ');

    expect($link->canonical)->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
});

it('rejects non-YouTube links and links without a video or playlist', function (string $input) {
    YouTubeLink::fromText($input);
})->with([
    'other host' => ['https://example.com/watch?v=dQw4w9WgXcQ'],
    'channel' => ['https://www.youtube.com/@someone'],
    'no video id' => ['https://www.youtube.com/watch'],
    'bad video id' => ['https://youtu.be/short'],
    'no list id' => ['https://www.youtube.com/playlist'],
])->throws(InvalidArgumentException::class);

it('throws for text without any link', function () {
    YouTubeLink::fromText('just some words');
})->throws(InvalidArgumentException::class, 'No YouTube or YouTube Music link found.');
