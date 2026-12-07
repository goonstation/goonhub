<?php

namespace App\Libraries\GameBuilder;

use App\Services\GameBuilder;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Runs a build on the goonstation-builder service: starts it, relays its
 * event stream to a handler (reconnecting where the stream left off if the
 * connection drops), forwards cancellation, and downloads its artifacts.
 */
class RemoteBuild
{
    private int $lastSeq = 0;

    private ?array $result = null;

    public function __construct(
        private GameBuilder $client,
        private RemoteBuildHandler $handler,
    ) {}

    /**
     * Start the build and follow it to the end.
     *
     * @return array{id: string, result: array} The builder's build id and final result event.
     *
     * @throws CancelledException if the build was cancelled in goonhub (the builder is told to stop).
     */
    public function run(array $spec): array
    {
        $id = $this->start($spec);

        return ['id' => $id, 'result' => $this->follow($id)];
    }

    /** Check the builder's API version and start a build, returning its id. */
    public function start(array $spec): string
    {
        $this->client->assertCompatible(isset($spec['cdn']['upload']));

        return $this->client->start($spec);
    }

    /**
     * Follow a started build to the end and return its result event.
     *
     * @throws CancelledException if the build was cancelled in goonhub (the builder is told to stop).
     */
    public function follow(string $id): array
    {
        $this->lastSeq = 0;
        $this->result = null;
        $maxAttempts = (int) config('services.game_builder.reconnect_attempts', 5);
        $failures = 0;
        while ($this->result === null) {
            try {
                $this->client->events($id, $this->lastSeq, function (array $event) use ($id, &$failures) {
                    $failures = 0;
                    $this->handle($id, $event);
                });
                if ($this->result === null) {
                    throw new RuntimeException('Event stream ended before the build finished.');
                }
            } catch (CancelledException $e) {
                throw $e;
            } catch (Throwable $e) {
                if (++$failures > $maxAttempts) {
                    throw new RuntimeException('Lost connection to the game builder: '.$e->getMessage(), previous: $e);
                }
                $this->handler->builderLog('Lost connection to the game builder, reconnecting ('.$e->getMessage().')', 'err', null);
                Sleep::for(min(2 ** $failures, 10))->seconds();
                $this->cancelIfRequested($id);
            }
        }

        return $this->result;
    }

    private function handle(string $id, array $event): void
    {
        if (isset($event['seq']) && is_int($event['seq'])) {
            $this->lastSeq = max($this->lastSeq, $event['seq']);
        }

        switch ($event['type']) {
            case 'log':
                $this->handler->builderLog(
                    (string) ($event['line'] ?? ''),
                    ($event['stream'] ?? 'out') === 'err' ? 'err' : 'out',
                    isset($event['group']) && is_string($event['group']) ? $event['group'] : null,
                );
                break;
            case 'commit':
                if (is_string($event['commit'] ?? null)) {
                    $this->handler->builderCommit($event['commit']);
                }
                break;
            case 'testmerge':
                $this->handler->builderTestMerge(
                    (int) ($event['prId'] ?? 0),
                    (string) ($event['commit'] ?? ''),
                    (bool) ($event['merged'] ?? false),
                    (string) ($event['conflicts'] ?? ''),
                );
                break;
            case 'result':
                $this->result = $event;

                return;
        }

        $this->cancelIfRequested($id);
    }

    private function cancelIfRequested(string $id): void
    {
        try {
            $this->handler->checkCancelled();
        } catch (CancelledException $e) {
            try {
                $this->client->cancel($id);
            } catch (Throwable $cancelError) {
                $this->handler->builderLog('Failed to cancel the build on the game builder: '.$cancelError->getMessage(), 'err', null);
            }
            throw $e;
        }
    }

    /**
     * Download artifacts listed in a successful result and verify their size
     * and checksum. Artifacts without a destination are skipped; a destination
     * whose artifact the build didn't produce is an error, unless optional.
     *
     * @param  array<string, string>  $destinations  artifact name => local path
     * @param  list<string>  $optional  artifact names that may be absent
     * @return array<string, string> artifact name => path, for the artifacts downloaded
     */
    public function downloadArtifacts(string $id, array $result, array $destinations, array $optional = []): array
    {
        $listed = [];
        foreach ($result['artifacts'] ?? [] as $artifact) {
            if (is_array($artifact) && is_string($artifact['name'] ?? null)) {
                $listed[$artifact['name']] = $artifact;
            }
        }

        $downloaded = [];
        foreach ($destinations as $name => $path) {
            if (! isset($listed[$name])) {
                if (in_array($name, $optional, true)) {
                    continue;
                }
                throw new RuntimeException("Game builder did not produce {$name}.");
            }
            $this->client->downloadArtifact($id, $name, $path);
            $this->verify($path, $listed[$name]);
            $downloaded[$name] = $path;
        }

        return $downloaded;
    }

    private function verify(string $path, array $artifact): void
    {
        $size = filesize($path);
        $hash = hash_file('sha256', $path);
        if ($size !== ($artifact['size'] ?? null) || ! hash_equals((string) ($artifact['sha256'] ?? ''), (string) $hash)) {
            @unlink($path);
            throw new RuntimeException("Downloaded {$artifact['name']} does not match the game builder's checksum.");
        }
    }
}
