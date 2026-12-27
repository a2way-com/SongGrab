<?php

use SongGrab\Database;
use SongGrab\HttpApp;
use SongGrab\JobStore;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/songgrab-http-'.bin2hex(random_bytes(4));
    mkdir($this->dir, 0777, true);
    $this->store = new JobStore(new Database($this->dir.'/test.sqlite'));
    $this->app = new HttpApp($this->store, dirname(__DIR__, 2).'/public');
});

afterEach(function () {
    foreach (scandir($this->dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($this->dir.'/'.$entry)) {
            unlink($this->dir.'/'.$entry);
        }
    }
    rmdir($this->dir);
});

it('serves the app shell, manifest and service worker', function () {
    $index = $this->app->handle('GET', '/');
    expect($index->status)->toBe(200)
        ->and($index->headers['Content-Type'])->toContain('text/html')
        ->and($index->body)->toContain('<title>SongGrab</title>');

    $manifest = $this->app->handle('GET', '/manifest.webmanifest');
    expect($manifest->status)->toBe(200)
        ->and($manifest->headers['Content-Type'])->toBe('application/manifest+json; charset=utf-8');
    $decoded = json_decode($manifest->body, true);
    expect($decoded['name'])->toBe('SongGrab')
        ->and($decoded['display'])->toBe('standalone')
        ->and($decoded['share_target'])->toMatchArray([
            'action' => '/share',
            'method' => 'POST',
            'params' => ['title' => 'title', 'text' => 'text', 'url' => 'url'],
        ]);

    $sw = $this->app->handle('GET', '/sw.js');
    expect($sw->status)->toBe(200)
        ->and($sw->headers['Content-Type'])->toContain('javascript')
        ->and($sw->body)->toContain("addEventListener('fetch'");
});

it('answers health checks', function () {
    $response = $this->app->handle('GET', '/api/health');

    expect($response->status)->toBe(200)
        ->and(json_decode($response->body, true))->toBe(['status' => 'ok']);
});

it('queues a job from the JSON API and reuses an active job for the same link', function () {
    $first = $this->app->handle('POST', '/api/jobs', [], json_encode([
        'url' => 'https://music.youtube.com/watch?v=dQw4w9WgXcQ&si=abc',
    ]));

    expect($first->status)->toBe(201);
    $job = json_decode($first->body, true)['job'];
    expect($job['url'])->toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        ->and($job['kind'])->toBe('video')
        ->and($job['status'])->toBe('queued');

    $second = $this->app->handle('POST', '/api/jobs', [], json_encode([
        'url' => 'https://youtu.be/dQw4w9WgXcQ',
    ]));
    expect($second->status)->toBe(200)
        ->and(json_decode($second->body, true)['job']['id'])->toBe($job['id']);

    $list = $this->app->handle('GET', '/api/jobs');
    expect(json_decode($list->body, true)['jobs'])->toHaveCount(1);
});

it('rejects invalid API requests', function () {
    expect($this->app->handle('POST', '/api/jobs', [], '{}')->status)->toBe(422);

    $response = $this->app->handle('POST', '/api/jobs', [], json_encode(['url' => 'https://example.com/x']));
    expect($response->status)->toBe(422)
        ->and(json_decode($response->body, true)['error'])->toBe('Only YouTube and YouTube Music links are supported.');

    expect($this->app->handle('GET', '/api/jobs/999')->status)->toBe(404)
        ->and($this->app->handle('GET', '/api/nope')->status)->toBe(404)
        ->and($this->app->handle('GET', '/api/jobs')->headers['Cache-Control'])->toBe('no-store');
});

it('creates a job from an Android-style share POST and redirects to it', function () {
    $response = $this->app->handle('POST', '/share', [
        'title' => 'A song',
        'text' => 'https://music.youtube.com/watch?v=dQw4w9WgXcQ&si=abc',
        'url' => '',
    ]);

    expect($response->status)->toBe(303);
    $jobs = $this->store->listJobs();
    expect($jobs)->toHaveCount(1)
        ->and($response->headers['Location'])->toBe('/?job='.$jobs[0]['id']);
});

it('creates a playlist job from a shared YouTube Music playlist link', function () {
    $response = $this->app->handle('POST', '/share', [
        'url' => 'https://music.youtube.com/playlist?list=OLAK5uy_abc',
    ]);

    expect($response->status)->toBe(303);
    $jobs = $this->store->listJobs();
    expect($jobs[0]['kind'])->toBe('playlist')
        ->and($jobs[0]['url'])->toBe('https://music.youtube.com/playlist?list=OLAK5uy_abc');
});

it('redirects a bad share back to the app with a message', function () {
    $response = $this->app->handle('POST', '/share', ['text' => 'no link here']);

    expect($response->status)->toBe(303)
        ->and($response->headers['Location'])->toStartWith('/?share_error=')
        ->and(urldecode($response->headers['Location']))->toContain('No YouTube or YouTube Music link found.');
    expect($this->store->listJobs())->toBe([]);

    $nonPost = $this->app->handle('GET', '/share');
    expect($nonPost->status)->toBe(303)
        ->and($nonPost->headers['Location'])->toBe('/');
});

it('retries failed jobs through the API', function () {
    $created = json_decode($this->app->handle('POST', '/api/jobs', [], json_encode([
        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    ]))->body, true)['job'];

    $this->store->claimNextJob();
    $itemId = $this->store->addItem($created['id'], 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'dQw4w9WgXcQ', 'Title', 0);
    $this->store->updateItem($itemId, ['status' => 'failed', 'error' => 'nope']);
    $this->store->completeJob($created['id']);

    $retry = $this->app->handle('POST', "/api/jobs/{$created['id']}/retry");
    expect($retry->status)->toBe(200)
        ->and(json_decode($retry->body, true)['job']['status'])->toBe('queued')
        ->and(json_decode($retry->body, true)['job']['items'][0]['status'])->toBe('queued');

    expect($this->app->handle('POST', "/api/jobs/{$created['id']}/retry")->status)->toBe(409)
        ->and($this->app->handle('POST', '/api/jobs/999/retry')->status)->toBe(404);
});
