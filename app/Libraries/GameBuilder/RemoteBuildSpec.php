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
            'cdn' => [
                'version' => $options['cdnVersion'] ?? 1,
                'baseUrl' => "https://cdn-{$serverId}.goonhub.com",
                'preloadRscUrl' => "http://cdn-{$serverId}.goonhub.com/rsc.zip",
            ],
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
}
