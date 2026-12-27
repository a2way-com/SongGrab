<?php

namespace SongGrab;

use InvalidArgumentException;

/**
 * JSON API, Android share-target endpoint and app shell routing.
 */
final class HttpApp
{
    public function __construct(
        private readonly JobStore $jobs,
        private readonly string $publicDir,
    ) {}

    /**
     * @param  array<string, mixed>  $form  parsed POST fields (for /share)
     * @param  array<string, mixed>  $query  parsed query string
     */
    public function handle(string $method, string $path, array $form = [], string $rawBody = '', array $query = []): Response
    {
        $method = strtoupper($method);
        $path = '/'.trim(rawurldecode($path), '/');

        if ($path === '/') {
            return $this->index();
        }

        if ($path === '/manifest.webmanifest' && $method === 'GET') {
            return $this->asset('manifest.webmanifest', 'application/manifest+json; charset=utf-8');
        }

        if ($path === '/sw.js' && $method === 'GET') {
            return $this->asset('sw.js', 'text/javascript; charset=utf-8');
        }

        if ($path === '/api/health' && $method === 'GET') {
            return Response::json(['status' => 'ok']);
        }

        if ($path === '/api/jobs') {
            if ($method === 'GET') {
                $limit = isset($query['limit']) ? (int) $query['limit'] : 25;

                return Response::json(['jobs' => $this->jobs->listJobs($limit)]);
            }
            if ($method === 'POST') {
                return $this->createJobFromJson($rawBody);
            }

            return Response::json(['error' => 'Method not allowed.'], 405);
        }

        if (preg_match('~^/api/jobs/(\d+)$~', $path, $matches) === 1 && $method === 'GET') {
            $job = $this->jobs->getJob((int) $matches[1]);

            return $job === null
                ? Response::json(['error' => 'Job not found.'], 404)
                : Response::json(['job' => $job]);
        }

        if (preg_match('~^/api/jobs/(\d+)/retry$~', $path, $matches) === 1) {
            if ($method !== 'POST') {
                return Response::json(['error' => 'Method not allowed.'], 405);
            }

            return $this->retryJob((int) $matches[1]);
        }

        if ($path === '/share') {
            if ($method !== 'POST') {
                return Response::redirect('/');
            }

            return $this->share($form);
        }

        if (str_starts_with($path, '/api/')) {
            return Response::json(['error' => 'Not found.'], 404);
        }

        return Response::text('Not found', 404);
    }

    private function index(): Response
    {
        $path = rtrim($this->publicDir, '/').'/index.html';
        if (! is_file($path)) {
            return Response::text('App shell is missing.', 500);
        }

        return Response::html((string) file_get_contents($path));
    }

    private function asset(string $name, string $contentType): Response
    {
        $path = rtrim($this->publicDir, '/').'/'.$name;
        if (! is_file($path)) {
            return Response::text('Not found', 404);
        }

        return new Response(200, (string) file_get_contents($path), [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache',
        ]);
    }

    private function createJobFromJson(string $rawBody): Response
    {
        $payload = json_decode($rawBody, true);
        if (! is_array($payload) || ! is_string($payload['url'] ?? null)) {
            return Response::json(['error' => 'Send a link in the "url" field.'], 422);
        }

        try {
            $link = YouTubeLink::fromText($payload['url']);
        } catch (InvalidArgumentException $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }

        $existing = $this->jobs->findActiveJobByUrl($link->canonical);
        if ($existing !== null) {
            return Response::json(['job' => $existing], 200);
        }

        $job = $this->jobs->createJob($link->canonical, $link->kind);

        return Response::json(['job' => $job], 201);
    }

    private function retryJob(int $id): Response
    {
        if ($this->jobs->getJob($id) === null) {
            return Response::json(['error' => 'Job not found.'], 404);
        }
        if (! $this->jobs->resetJobForRetry($id)) {
            return Response::json(['error' => 'This job has nothing to retry.'], 409);
        }

        return Response::json(['job' => $this->jobs->getJob($id)]);
    }

    /**
     * Android share target: the installed PWA POSTs title, text and url here.
     * Create the job, then send the browser to the app with 303 so a reload
     * never creates a second job.
     *
     * @param  array<string, mixed>  $form
     */
    private function share(array $form): Response
    {
        $parts = [];
        foreach (['url', 'text', 'title'] as $key) {
            if (is_string($form[$key] ?? null) && trim($form[$key]) !== '') {
                $parts[] = $form[$key];
            }
        }

        try {
            $link = YouTubeLink::fromText(implode(' ', $parts));
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/?share_error='.rawurlencode($e->getMessage()));
        }

        $job = $this->jobs->findActiveJobByUrl($link->canonical) ?? $this->jobs->createJob($link->canonical, $link->kind);

        return Response::redirect('/?job='.$job['id']);
    }
}
