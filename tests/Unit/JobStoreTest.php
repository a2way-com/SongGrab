<?php

use SongGrab\Database;
use SongGrab\JobStore;

function songgrabStore(): array
{
    $dir = sys_get_temp_dir().'/songgrab-store-'.bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $store = new JobStore(new Database($dir.'/test.sqlite'));

    return [$store, $dir];
}

function removeSongGrabDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..' && is_file($dir.'/'.$entry)) {
            unlink($dir.'/'.$entry);
        }
    }
    rmdir($dir);
}

it('creates a job, claims it and finishes it when items are done', function () {
    [$store, $dir] = songgrabStore();

    $job = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    expect($job['status'])->toBe('queued')
        ->and($job['counts']['total'])->toBe(0);

    $claimed = $store->claimNextJob();
    expect($claimed['id'])->toBe($job['id'])
        ->and($claimed['status'])->toBe('running');

    // The only queued job is already running.
    expect($store->claimNextJob())->toBeNull();

    $itemId = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'Title', 0);
    $item = $store->nextQueuedItem($job['id']);
    expect($item['id'])->toBe($itemId)
        ->and($item['artists'])->toBe([]);

    $store->updateItem($itemId, [
        'status' => 'done',
        'title' => 'Title',
        'album' => 'Album',
        'artists' => ['Artist One', 'Artist Two'],
        'file' => 'Title.m4a',
        'finished_at' => time(),
    ]);
    $store->completeJob($job['id']);

    $finished = $store->getJob($job['id']);
    expect($finished['status'])->toBe('completed')
        ->and($finished['counts'])->toMatchArray(['total' => 1, 'done' => 1, 'failed' => 0, 'pending' => 0])
        ->and($finished['items'][0]['artists'])->toBe(['Artist One', 'Artist Two'])
        ->and($finished['items'][0]['file'])->toBe('Title.m4a');

    removeSongGrabDir($dir);
});

it('reuses an active job for the same URL and allows a new one once finished', function () {
    [$store, $dir] = songgrabStore();
    $url = 'https://www.youtube.com/watch?v=vid1';

    $first = $store->findOrCreateJob($url, 'video');
    $second = $store->findOrCreateJob($url, 'video');
    expect($second['id'])->toBe($first['id']);

    $store->claimNextJob();
    expect($store->findOrCreateJob($url, 'video')['id'])->toBe($first['id']);

    $store->failJob($first['id'], 'nope');
    $third = $store->findOrCreateJob($url, 'video');
    expect($third['id'])->not->toBe($first['id']);

    removeSongGrabDir($dir);
});

it('reports partial and failed jobs from their item statuses', function () {
    [$store, $dir] = songgrabStore();

    $job = $store->createJob('https://www.youtube.com/playlist?list=PL1', 'playlist');
    $store->claimNextJob();
    $one = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'One', 0);
    $two = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid2', 'vid2', 'Two', 1);
    $store->updateItem($one, ['status' => 'done', 'file' => 'One.m4a']);
    $store->updateItem($two, ['status' => 'failed', 'error' => 'boom']);
    $store->completeJob($job['id']);

    $finished = $store->getJob($job['id']);
    expect($finished['status'])->toBe('partial')
        ->and($finished['counts'])->toMatchArray(['done' => 1, 'failed' => 1, 'pending' => 0]);

    $allFailed = $store->createJob('https://www.youtube.com/watch?v=vid3', 'video');
    $store->claimNextJob();
    $item = $store->addItem($allFailed['id'], 'https://www.youtube.com/watch?v=vid3', 'vid3', '', 0);
    $store->updateItem($item, ['status' => 'failed', 'error' => 'nope']);
    $store->completeJob($allFailed['id']);

    expect($store->getJob($allFailed['id'])['status'])->toBe('failed');

    removeSongGrabDir($dir);
});

it('retries only failed items and ignores jobs with nothing to retry', function () {
    [$store, $dir] = songgrabStore();

    $job = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    $store->claimNextJob();
    $done = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'One', 0);
    $failed = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid2', 'vid2', 'Two', 1);
    $store->updateItem($done, ['status' => 'done', 'file' => 'One.m4a']);
    $store->updateItem($failed, ['status' => 'failed', 'error' => 'boom', 'started_at' => time()]);
    $store->completeJob($job['id']);

    expect($store->resetJobForRetry($job['id']))->toBeTrue();

    $retried = $store->getJob($job['id']);
    expect($retried['status'])->toBe('queued')
        ->and($retried['counts'])->toMatchArray(['done' => 1, 'failed' => 0, 'pending' => 1])
        ->and($retried['items'][1]['status'])->toBe('queued')
        ->and($retried['items'][1]['error'])->toBeNull();

    expect($store->resetJobForRetry($job['id']))->toBeFalse()
        ->and($store->resetJobForRetry(9999))->toBeFalse();

    $store->claimNextJob();
    $store->updateItem($failed, ['status' => 'failed', 'error' => 'again']);
    $store->completeJob($job['id']);
    expect($store->resetJobForRetry($job['id']))->toBeTrue();

    // A resolution failure has no items at all, but can still be retried.
    $empty = $store->createJob('https://www.youtube.com/playlist?list=PL1', 'playlist');
    $store->claimNextJob();
    $store->failJob($empty['id'], 'No playable videos');
    expect($store->resetJobForRetry($empty['id']))->toBeTrue()
        ->and($store->getJob($empty['id'])['status'])->toBe('queued');

    removeSongGrabDir($dir);
});

it('recovers interrupted work on worker start', function () {
    [$store, $dir] = songgrabStore();

    $job = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    $store->claimNextJob();
    $item = $store->addItem($job['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'One', 0);
    $store->updateItem($item, ['status' => 'downloading', 'started_at' => time()]);

    $store->recoverInterrupted();

    $recovered = $store->getJob($job['id']);
    expect($recovered['status'])->toBe('queued')
        ->and($recovered['items'][0]['status'])->toBe('queued');

    removeSongGrabDir($dir);
});

it('finds the most recent finished item for a video', function () {
    [$store, $dir] = songgrabStore();

    $old = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    $store->claimNextJob();
    $oldItem = $store->addItem($old['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'Old', 0);
    $store->updateItem($oldItem, ['status' => 'done', 'file' => 'Old.m4a']);
    $store->completeJob($old['id']);

    $new = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    $store->claimNextJob();
    $newItem = $store->addItem($new['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'New', 0);
    $store->updateItem($newItem, ['status' => 'failed', 'error' => 'x']);

    $found = $store->findCompletedItemByVideoId('vid1', $newItem);
    expect($found['file'])->toBe('Old.m4a');

    $store->updateItem($newItem, ['status' => 'done', 'file' => 'New.m4a']);
    $found = $store->findCompletedItemByVideoId('vid1', $newItem);
    expect($found['file'])->toBe('Old.m4a');

    $other = $store->createJob('https://www.youtube.com/watch?v=vid1', 'video');
    $store->claimNextJob();
    $otherItem = $store->addItem($other['id'], 'https://www.youtube.com/watch?v=vid1', 'vid1', 'Other', 0);
    $found = $store->findCompletedItemByVideoId('vid1', $otherItem);
    expect($found['file'])->toBe('New.m4a');

    removeSongGrabDir($dir);
});
