#!/usr/bin/env php
<?php

declare(strict_types=1);

use SongGrab\Config;
use SongGrab\Database;
use SongGrab\EngineTrackDownloader;
use SongGrab\JobRunner;
use SongGrab\JobStore;
use SongGrab\YtDlpMetadata;

require dirname(__DIR__).'/vendor/autoload.php';

$log = static function (string $message): void {
    echo '['.date('Y-m-d H:i:s').'] '.$message.PHP_EOL;
};

try {
    $config = Config::fromEnv();
    $config->ensureDirectories();

    $database = new Database($config->databasePath());
    $jobs = new JobStore($database);
    $jobs->recoverInterrupted();

    $runner = new JobRunner(
        config: $config,
        jobs: $jobs,
        youtube: new YtDlpMetadata($config->ytDlpBinary, $config->cookiesFile()),
        downloader: new EngineTrackDownloader($config),
        logger: $log,
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'songgrab worker failed to start: '.$e->getMessage().PHP_EOL);
    exit(1);
}

$log('worker started (data: '.$config->dataDir.', output: '.$config->outputDir.')');

while (true) {
    try {
        if ($runner->runNext()) {
            continue;
        }
    } catch (Throwable $e) {
        $log('worker error: '.JobRunner::cleanError($e->getMessage()));
        sleep(2);

        continue;
    }

    sleep(1);
}
