<?php

namespace App\Libraries\GameBuilder;

use App\Models\GameBuildSetting;
use App\Models\GameServer;

/**
 * Builds the goonstation-builder build request (see the goonstation-builder
 * README) from a server's build settings.
 */
class RemoteBuildSpec
{
    /**
     * @param  array{mapSwitch?: bool, cdnVersion?: int, testMerges?: list<array{prId: int, commit?: string}>, secrets?: string, buildEnv?: array<string, string>}  $options
     */
    public static function make(GameServer $server, GameBuildSetting $settings, int $buildId, array $options = []): array
    {
        $serverId = $server->server_id;

        $spec = [
            'buildId' => $buildId,
            'serverId' => $serverId,
            'mapSwitch' => $options['mapSwitch'] ?? false,
            'repo' => config('goonhub.github_organization').'/'.config('goonhub.github_repo'),
            'branch' => $settings->branch,
            'byond' => ['major' => (int) $settings->byond_major, 'minor' => (int) $settings->byond_minor],
            'rustgVersion' => $settings->rustg_version,
            'rpMode' => (bool) $settings->rp_mode,
            'cdn' => self::cdn($serverId, $buildId, $options['cdnVersion'] ?? 1),
            'timezone' => now()->getTimezone()->getName(),
            'testMerges' => $options['testMerges'] ?? [],
            'config' => ['secrets' => $options['secrets'] ?? ''],
        ];
        if ($settings->map_id) {
            $spec['mapId'] = $settings->map_id;
        }
        if (! empty($options['buildEnv'])) {
            $spec['buildEnv'] = $options['buildEnv'];
        }

        return $spec;
    }

    /** Whether the builder uploads CDN files to R2 (GAME_CDN_DRIVER=r2). */
    public static function uploadsCdn(): bool
    {
        return config('services.game_cdn.driver') === 'r2';
    }

    private static function cdn(string $serverId, int $buildId, int $version): array
    {
        if (! self::uploadsCdn()) {
            // The old CDN host's nginx redirects rsc.zip over https to the
            // site root, so the preload has to stay on http here.
            return [
                'version' => $version,
                'baseUrl' => "https://cdn-{$serverId}.goonhub.com",
                'preloadRscUrl' => "http://cdn-{$serverId}.goonhub.com/rsc.zip",
            ];
        }

        // Every build gets its own rsc key, so a running round keeps its rsc
        // while the next build's is uploaded. Assets are content-hashed and
        // shared by every build of the server.
        $rscKey = "rsc/{$serverId}/{$buildId}.zip";
        $base = rtrim((string) config('services.game_cdn.url'), '/');

        return [
            'version' => $version,
            'baseUrl' => "{$base}/{$serverId}",
            'preloadRscUrl' => "{$base}/{$rscKey}",
            'upload' => [
                'assetsPrefix' => "{$serverId}/",
                'rscKey' => $rscKey,
            ],
        ];
    }
}
