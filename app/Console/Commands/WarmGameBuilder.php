<?php

namespace App\Console\Commands;

use App\Libraries\GameBuilder\RemoteBuild;
use App\Libraries\GameBuilder\RemoteBuildHandler;
use App\Libraries\GameBuilder\RemoteBuildSpec;
use App\Models\GameBuild;
use App\Models\GameServer;
use App\Services\GameBuilder;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/**
 * Warms the goonstation-builder service before switching game builds to it.
 *
 * For each server it runs a full build of the server's current settings on
 * the builder, which clones the mirrors and the server's checkout, installs
 * node_modules and the Python bootstrap venv, downloads BYOND and rust-g, and
 * runs a compile and CDN build as a smoke test. Test merges and secrets are
 * left out and the artifacts are never used. It works whatever
 * GAME_BUILDER_DRIVER is set to, as long as the builder URL and token are.
 */
class WarmGameBuilder extends Command
{
    protected $signature = 'gh:warm-game-builder
        {servers?* : Server ids to warm (default: every active server with build settings)}';

    protected $description = 'Warm the game builder service caches with a full build per server';

    public function handle(GameBuilder $client): int
    {
        $servers = $this->servers();
        if ($servers->isEmpty()) {
            $this->error('No matching servers with build settings.');

            return self::FAILURE;
        }

        try {
            $client->assertCompatible();
        } catch (Throwable $e) {
            $this->error('Cannot use the game builder: '.$e->getMessage());

            return self::FAILURE;
        }

        // Start every server first; the builder runs them as slots allow.
        $started = [];
        foreach ($servers as $server) {
            $buildId = $this->unusedBuildId($client, $server);
            if ($buildId === null) {
                $this->warn("{$server->server_id}: skipped, it has no past build whose id the builder hasn't already used. Its first real build will warm it instead.");

                continue;
            }
            try {
                $spec = RemoteBuildSpec::make($server, $server->gameBuildSetting, $buildId);
                $started[$server->server_id] = $client->start($spec);
                $this->info("{$server->server_id}: started warm-up build {$buildId}");
            } catch (Throwable $e) {
                $this->error("{$server->server_id}: could not start: {$e->getMessage()}");
            }
        }

        $failed = count($servers) - count($started);
        foreach ($started as $serverId => $id) {
            $remote = new RemoteBuild($client, $this->handler($serverId));
            try {
                $result = $remote->follow($id);
            } catch (Throwable $e) {
                $this->error("{$serverId}: lost the build: {$e->getMessage()}");
                $failed++;

                continue;
            }
            if (($result['status'] ?? null) === 'succeeded') {
                $this->info("{$serverId}: warm");
            } else {
                $failed++;
                $this->error("{$serverId}: warm-up build {$result['status']}".(empty($result['error']) ? '' : ":\n".$result['error']));
            }
        }

        if ($failed > 0) {
            $this->error("{$failed} server(s) were not warmed.");

            return self::FAILURE;
        }
        $this->info('All servers are warm.');

        return self::SUCCESS;
    }

    /** @return Collection<int, GameServer> */
    private function servers(): Collection
    {
        $query = GameServer::with('gameBuildSetting')->whereHas('gameBuildSetting');
        $ids = $this->argument('servers');
        if ($ids) {
            $query->whereIn('server_id', $ids);
        } else {
            $query->where('active', true);
        }

        return $query->orderBy('server_id')->get();
    }

    /**
     * A build id for the warm-up. The builder uses goonhub's GameBuild ids as
     * its own, so reuse one of the server's past build ids: goonhub never
     * hands those out again, and being lower than future ids, the builder
     * prunes the warm-up before real builds.
     */
    private function unusedBuildId(GameBuilder $client, GameServer $server): ?int
    {
        $ids = GameBuild::where('server_id', $server->server_id)
            ->orderByDesc('id')
            ->limit(20)
            ->pluck('id');
        foreach ($ids as $id) {
            if (! $client->exists((string) $id)) {
                return $id;
            }
        }

        return null;
    }

    private function handler(string $serverId): RemoteBuildHandler
    {
        return new class($this, $serverId) implements RemoteBuildHandler
        {
            public function __construct(private Command $command, private string $serverId) {}

            public function builderLog(string $line, string $type, ?string $group): void
            {
                // Step headings by default; every line with -v.
                if ($group !== null) {
                    $this->command->line("{$this->serverId}: [{$group}] {$line}");
                } elseif ($this->command->getOutput()->isVerbose()) {
                    $this->command->line("{$this->serverId}:   {$line}");
                }
            }

            public function builderCommit(string $commit): void
            {
                $this->command->line("{$this->serverId}: building {$commit}");
            }

            public function builderTestMerge(int $prId, string $commit, bool $merged, string $conflicts): void {}

            public function checkCancelled() {}
        };
    }
}
