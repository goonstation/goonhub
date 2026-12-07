<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * HTTP client for the goonstation-builder service (API v1).
 *
 * The API contract is documented in the goonstation-builder README.
 */
class GameBuilder
{
    public const API_VERSION = 1;

    public function health(): array
    {
        return $this->json($this->expect($this->request()->get($this->url('/v1/health')), 200));
    }

    /**
     * Fail unless the builder speaks the API version this client was written
     * for, and (with $cdnUpload) can upload CDN files to object storage.
     */
    public function assertCompatible(bool $cdnUpload = false): void
    {
        $health = $this->health();
        $version = $health['apiVersion'] ?? null;
        if ($version !== self::API_VERSION) {
            throw new RuntimeException('Game builder API version '.json_encode($version).' is not supported (expected '.self::API_VERSION.').');
        }
        if ($cdnUpload && ($health['cdnUpload'] ?? false) !== true) {
            throw new RuntimeException('The game builder has no CDN storage configured, but GAME_CDN_DRIVER is r2.');
        }
    }

    /** Start a build and return its builder id. */
    public function start(array $spec): string
    {
        $response = $this->expect($this->request()->post($this->url('/v1/builds'), $spec), 202);
        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('Game builder did not return a build id.');
        }

        return $id;
    }

    /**
     * Stream a build's events with seq > $after, calling $onEvent for each one
     * (heartbeats included). Returns when the builder closes the stream, which
     * it does after the result event. Exceptions thrown by $onEvent propagate.
     *
     * @param  callable(array): void  $onEvent
     */
    public function events(string $id, int $after, callable $onEvent): void
    {
        $response = $this->expect(
            $this->request()
                ->withOptions(['stream' => true, 'read_timeout' => (int) config('services.game_builder.read_timeout', 30)])
                ->get($this->url('/v1/builds/'.rawurlencode($id).'/events'), ['after' => $after]),
            200
        );

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        try {
            while (! $body->eof()) {
                $chunk = $body->read(8192);
                if ($chunk === '') {
                    if ($body->getMetadata('timed_out')) {
                        throw new RuntimeException('Game builder event stream timed out.');
                    }

                    continue;
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                    if (trim($line) === '') {
                        continue;
                    }
                    $event = json_decode($line, true);
                    if (! is_array($event) || ! isset($event['type']) || ! is_string($event['type'])) {
                        throw new RuntimeException('Invalid game builder event.');
                    }
                    $onEvent($event);
                }
            }
        } finally {
            $body->close();
        }
    }

    /** Whether the builder knows a build with this id (running or retained). */
    public function exists(string $id): bool
    {
        $response = $this->request()->get($this->url('/v1/builds/'.rawurlencode($id)));
        if ($response->status() === 404) {
            return false;
        }
        $this->expect($response, 200);

        return true;
    }

    /** Ask the builder to cancel a build. A build that already ended is not an error. */
    public function cancel(string $id): void
    {
        $response = $this->request()->delete($this->url('/v1/builds/'.rawurlencode($id)));
        if (! in_array($response->status(), [202, 404, 409], true)) {
            $this->fail($response);
        }
    }

    public function downloadArtifact(string $id, string $name, string $destination): void
    {
        $this->download('/v1/builds/'.rawurlencode($id).'/artifacts/'.rawurlencode($name), $destination);
    }

    /** @param  string  $path  e.g. "byond/516.1688.tar.gz", "rustg/3.4.0.zip", "byond-tracy-writer/latest.zip" */
    public function downloadRuntime(string $path, string $destination): void
    {
        $segments = array_map('rawurlencode', explode('/', $path));
        $this->download('/v1/runtimes/'.implode('/', $segments), $destination);
    }

    private function download(string $path, string $destination): void
    {
        $partial = $destination.'.part';
        try {
            $response = $this->request((int) config('services.game_builder.download_timeout', 300))
                ->sink($partial)
                ->get($this->url($path));
            $this->expect($response, 200);
            if (! @rename($partial, $destination)) {
                throw new RuntimeException('Cannot save game builder download.');
            }
        } finally {
            if (file_exists($partial)) {
                @unlink($partial);
            }
        }
    }

    private function request(?int $timeout = null): PendingRequest
    {
        $token = config('services.game_builder.token');
        if (! is_string($token) || trim($token) === '') {
            throw new RuntimeException('Game builder API token is not configured.');
        }

        return Http::withToken($token)->acceptJson()->withoutRedirecting()
            ->connectTimeout((int) config('services.game_builder.connect_timeout', 10))
            ->timeout($timeout ?? (int) config('services.game_builder.timeout', 30));
    }

    private function url(string $path): string
    {
        $base = rtrim(trim((string) config('services.game_builder.url')), '/');
        if ($base === '') {
            throw new RuntimeException('Game builder URL is not configured.');
        }

        return $base.$path;
    }

    private function expect(Response $response, int $status): Response
    {
        if ($response->status() !== $status) {
            $this->fail($response);
        }

        return $response;
    }

    private function fail(Response $response): never
    {
        // The builder is our own service; its error messages (e.g. spec
        // validation) are safe and useful to show in the build log.
        $error = null;
        if (! $response->header('Content-Type') || str_contains($response->header('Content-Type'), 'json')) {
            $data = json_decode((string) $response->body(), true);
            $error = is_array($data) && is_string($data['error'] ?? null) ? mb_strimwidth($data['error'], 0, 500, '...') : null;
        }
        throw new RuntimeException('Game builder request failed (HTTP '.$response->status().')'.($error ? ': '.$error : '.'));
    }

    private function json(Response $response): array
    {
        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Invalid game builder JSON.');
        }

        return $data;
    }
}
