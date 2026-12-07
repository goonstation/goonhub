<?php

namespace Tests\Feature;

use App\Libraries\GameBuilder\CancelledException;
use App\Libraries\GameBuilder\RemoteBuild;
use App\Libraries\GameBuilder\RemoteBuildHandler;
use App\Libraries\GameBuilder\RemoteBuildSpec;
use App\Models\GameBuildSetting;
use App\Models\GameServer;
use App\Services\GameBuilder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class GameBuilderTest extends TestCase
{
    private string $directory;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = str_repeat('b', 64);
        config([
            'services.game_builder.url' => 'http://builder.test:8080/',
            'services.game_builder.token' => $this->token,
            'services.game_builder.reconnect_attempts' => 2,
        ]);
        Http::preventStrayRequests();
        Sleep::fake();
        $this->directory = sys_get_temp_dir().'/game-builder-test-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    private static function ndjson(array ...$events): string
    {
        return implode('', array_map(fn ($event) => json_encode($event)."\n", $events));
    }

    private static function stream(array ...$events)
    {
        return Http::response(self::ndjson(...$events), 200, ['Content-Type' => 'application/x-ndjson']);
    }

    private function handler(): RemoteBuildHandler
    {
        return new class implements RemoteBuildHandler
        {
            public array $logs = [];

            public array $commits = [];

            public array $merges = [];

            public bool $cancelled = false;

            public function builderLog(string $line, string $type, ?string $group): void
            {
                $this->logs[] = [$line, $type, $group];
            }

            public function builderCommit(string $commit): void
            {
                $this->commits[] = $commit;
            }

            public function builderTestMerge(int $prId, string $commit, bool $merged, string $conflicts): void
            {
                $this->merges[] = [$prId, $commit, $merged, $conflicts];
            }

            public function checkCancelled()
            {
                if ($this->cancelled) {
                    throw new CancelledException;
                }
            }
        };
    }

    public function test_requires_configuration(): void
    {
        config(['services.game_builder.token' => '']);
        $this->expectExceptionMessage('token is not configured');
        (new GameBuilder)->health();
    }

    public function test_start_posts_the_spec_with_the_token(): void
    {
        Http::fake(['builder.test:8080/v1/builds' => Http::response(['id' => '42'], 202)]);

        $id = (new GameBuilder)->start(['buildId' => 42, 'serverId' => 'main1']);

        $this->assertSame('42', $id);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'http://builder.test:8080/v1/builds'
            && $request->hasHeader('Authorization', 'Bearer '.$this->token)
            && $request['buildId'] === 42 && $request['serverId'] === 'main1');
    }

    public function test_start_reports_builder_errors(): void
    {
        Http::fake(['builder.test:8080/v1/builds' => Http::response(['error' => 'branch is invalid'], 422)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 422): branch is invalid');
        (new GameBuilder)->start([]);
    }

    public function test_incompatible_api_version_is_rejected(): void
    {
        Http::fake(['builder.test:8080/v1/health' => Http::response(['status' => 'ok', 'apiVersion' => 2])]);

        $this->expectExceptionMessage('API version 2 is not supported');
        (new GameBuilder)->assertCompatible();
    }

    public function test_cdn_upload_requires_builder_storage(): void
    {
        Http::fake(['builder.test:8080/v1/health' => Http::sequence()
            ->push(['apiVersion' => 1, 'cdnUpload' => false])
            ->push(['apiVersion' => 1, 'cdnUpload' => true])
            ->push(['apiVersion' => 1, 'cdnUpload' => false]),
        ]);
        $client = new GameBuilder;

        try {
            $client->assertCompatible(cdnUpload: true);
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no CDN storage configured', $e->getMessage());
        }
        $client->assertCompatible(cdnUpload: true);
        $client->assertCompatible();
    }

    public function test_remote_build_checks_cdn_storage_when_uploading(): void
    {
        Http::fake([
            'builder.test:8080/v1/health' => Http::response(['apiVersion' => 1, 'cdnUpload' => false]),
            'builder.test:8080/v1/builds' => Http::response(['id' => '1'], 202),
        ]);

        try {
            (new RemoteBuild(new GameBuilder, $this->handler()))->start(['cdn' => ['upload' => ['rscKey' => 'x']]]);
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no CDN storage configured', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_events_are_parsed_from_the_stream(): void
    {
        Http::fake(['builder.test:8080/v1/builds/42/events*' => self::stream(
            ['seq' => 4, 'type' => 'log', 'line' => 'hello'],
            ['type' => 'heartbeat'],
            ['seq' => 5, 'type' => 'result', 'status' => 'succeeded'],
        )]);

        $events = [];
        (new GameBuilder)->events('42', 3, function (array $event) use (&$events) {
            $events[] = $event['type'];
        });

        $this->assertSame(['log', 'heartbeat', 'result'], $events);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://builder.test:8080/v1/builds/42/events?after=3');
    }

    public function test_cancel_tolerates_builds_that_already_ended(): void
    {
        Http::fake(['builder.test:8080/v1/builds/*' => Http::sequence()
            ->push(['cancelled' => true], 202)
            ->push(['error' => 'build is not running'], 409)
            ->push(['error' => 'build not found'], 404)
            ->push(['error' => 'boom'], 500),
        ]);
        $client = new GameBuilder;
        $client->cancel('1');
        $client->cancel('1');
        $client->cancel('1');

        $this->expectExceptionMessage('HTTP 500');
        $client->cancel('1');
    }

    public function test_failed_download_leaves_no_file(): void
    {
        Http::fake(['builder.test:8080/v1/runtimes/*' => Http::response(['error' => 'not found'], 404)]);
        $destination = $this->directory.'/516.1688.tar.gz';

        try {
            (new GameBuilder)->downloadRuntime('byond/516.1688.tar.gz', $destination);
            $this->fail('download should have failed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
        }
        $this->assertFileDoesNotExist($destination);
        $this->assertFileDoesNotExist($destination.'.part');
    }

    public function test_remote_build_relays_events_and_returns_the_result(): void
    {
        Http::fake([
            'builder.test:8080/v1/health' => Http::response(['apiVersion' => 1]),
            'builder.test:8080/v1/builds' => Http::response(['id' => '7'], 202),
            'builder.test:8080/v1/builds/7/events*' => self::stream(
                ['seq' => 1, 'type' => 'log', 'stream' => 'out', 'group' => 'Repo', 'line' => 'Resetting repo'],
                ['seq' => 2, 'type' => 'commit', 'commit' => 'abc123'],
                ['seq' => 3, 'type' => 'testmerge', 'prId' => 12, 'commit' => 'def456', 'merged' => true],
                ['seq' => 4, 'type' => 'testmerge', 'prId' => 13, 'commit' => 'fed654', 'merged' => false, 'conflicts' => "a.dm\nb.dm"],
                ['seq' => 5, 'type' => 'log', 'stream' => 'err', 'line' => 'warning'],
                ['type' => 'heartbeat'],
                ['seq' => 6, 'type' => 'result', 'status' => 'succeeded', 'branchCommit' => 'abc123'],
            ),
        ]);
        $handler = $this->handler();

        $out = (new RemoteBuild(new GameBuilder, $handler))->run(['buildId' => 7]);

        $this->assertSame('7', $out['id']);
        $this->assertSame('succeeded', $out['result']['status']);
        $this->assertSame([['Resetting repo', 'out', 'Repo'], ['warning', 'err', null]], $handler->logs);
        $this->assertSame(['abc123'], $handler->commits);
        $this->assertSame([[12, 'def456', true, ''], [13, 'fed654', false, "a.dm\nb.dm"]], $handler->merges);
    }

    public function test_remote_build_resumes_after_a_dropped_stream(): void
    {
        Http::fake([
            'builder.test:8080/v1/health' => Http::response(['apiVersion' => 1]),
            'builder.test:8080/v1/builds' => Http::response(['id' => '7'], 202),
            'builder.test:8080/v1/builds/7/events*' => Http::sequence()
                ->pushResponse(self::stream(
                    ['seq' => 1, 'type' => 'log', 'line' => 'one'],
                    ['seq' => 2, 'type' => 'log', 'line' => 'two'],
                ))
                ->pushResponse(self::stream(
                    ['seq' => 3, 'type' => 'log', 'line' => 'three'],
                    ['seq' => 4, 'type' => 'result', 'status' => 'failed', 'error' => 'compile error'],
                )),
        ]);
        $handler = $this->handler();

        $out = (new RemoteBuild(new GameBuilder, $handler))->run([]);

        $this->assertSame('failed', $out['result']['status']);
        $lines = array_column($handler->logs, 0);
        $this->assertSame(['one', 'two', 'three'], array_values(array_filter($lines, fn ($line) => ! str_starts_with($line, 'Lost connection'))));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/events?after=0'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/events?after=2'));
    }

    public function test_remote_build_gives_up_after_repeated_failures(): void
    {
        Http::fake([
            'builder.test:8080/v1/health' => Http::response(['apiVersion' => 1]),
            'builder.test:8080/v1/builds' => Http::response(['id' => '7'], 202),
            'builder.test:8080/v1/builds/7/events*' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $this->expectExceptionMessage('Lost connection to the game builder');
        (new RemoteBuild(new GameBuilder, $this->handler()))->run([]);
    }

    public function test_cancelling_in_goonhub_cancels_the_remote_build(): void
    {
        Http::fake([
            'builder.test:8080/v1/health' => Http::response(['apiVersion' => 1]),
            'builder.test:8080/v1/builds' => Http::response(['id' => '9'], 202),
            'builder.test:8080/v1/builds/9/events*' => self::stream(
                ['seq' => 1, 'type' => 'log', 'line' => 'compiling'],
                ['type' => 'heartbeat'],
                ['seq' => 2, 'type' => 'result', 'status' => 'cancelled'],
            ),
            'builder.test:8080/v1/builds/9' => Http::response(['cancelled' => true], 202),
        ]);
        $handler = $this->handler();
        $handler->cancelled = true;

        try {
            (new RemoteBuild(new GameBuilder, $handler))->run([]);
            $this->fail('expected CancelledException');
        } catch (CancelledException) {
        }
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === 'http://builder.test:8080/v1/builds/9');
    }

    public function test_artifacts_are_downloaded_and_verified(): void
    {
        $game = 'game archive bytes';
        Http::fake([
            'builder.test:8080/v1/builds/5/artifacts/game.tar.gz' => Http::response($game),
            'builder.test:8080/v1/builds/5/artifacts/rsc.zip' => Http::response('tampered'),
        ]);
        $result = ['artifacts' => [
            ['name' => 'game.tar.gz', 'size' => strlen($game), 'sha256' => hash('sha256', $game)],
            ['name' => 'rsc.zip', 'size' => 3, 'sha256' => hash('sha256', 'rsc')],
        ]];
        $remote = new RemoteBuild(new GameBuilder, $this->handler());

        $downloaded = $remote->downloadArtifacts('5', $result, [
            'game.tar.gz' => $this->directory.'/game-5.tar.gz',
            'cdn.tar.gz' => $this->directory.'/cdn.tar.gz',
        ], optional: ['cdn.tar.gz']);
        $this->assertSame(['game.tar.gz' => $this->directory.'/game-5.tar.gz'], $downloaded);
        $this->assertStringEqualsFile($this->directory.'/game-5.tar.gz', $game);

        try {
            $remote->downloadArtifacts('5', $result, ['rsc.zip' => $this->directory.'/rsc.zip']);
            $this->fail('checksum mismatch should fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->directory.'/rsc.zip');

        $this->expectExceptionMessage('did not produce cdn.tar.gz');
        $remote->downloadArtifacts('5', $result, ['cdn.tar.gz' => $this->directory.'/cdn.tar.gz']);
    }

    public function test_exists_checks_the_builder_for_a_build_id(): void
    {
        Http::fake([
            'builder.test:8080/v1/builds/5' => Http::response(['id' => '5', 'running' => false]),
            'builder.test:8080/v1/builds/6' => Http::response(['error' => 'build not found'], 404),
        ]);
        $client = new GameBuilder;

        $this->assertTrue($client->exists('5'));
        $this->assertFalse($client->exists('6'));
    }

    public function test_spec_is_built_from_server_settings(): void
    {
        config(['goonhub.github_organization' => 'goonstation', 'goonhub.github_repo' => 'goonstation']);
        $server = new GameServer;
        $server->server_id = 'main1';
        $settings = new GameBuildSetting;
        $settings->branch = 'master';
        $settings->byond_major = 516;
        $settings->byond_minor = 1688;
        $settings->rustg_version = 'v7.1.1-G';
        $settings->rp_mode = false;
        $settings->map_id = 'COGMAP2';

        $warm = RemoteBuildSpec::make($server, $settings, 41);
        $this->assertSame([
            'buildId' => 41,
            'serverId' => 'main1',
            'mapSwitch' => false,
            'repo' => 'goonstation/goonstation',
            'branch' => 'master',
            'byond' => ['major' => 516, 'minor' => 1688],
            'rustgVersion' => 'v7.1.1-G',
            'rpMode' => false,
            'cdn' => [
                'version' => 1,
                'baseUrl' => 'https://cdn-main1.goonhub.com',
                'preloadRscUrl' => 'http://cdn-main1.goonhub.com/rsc.zip',
            ],
            'timezone' => 'UTC',
            'testMerges' => [],
            'config' => ['secrets' => ''],
            'mapId' => 'COGMAP2',
        ], $warm);

        $settings->map_id = null;
        $full = RemoteBuildSpec::make($server, $settings, 42, [
            'mapSwitch' => true,
            'testMerges' => [['prId' => 12, 'commit' => 'abc']],
            'secrets' => 'KEY value',
            'buildEnv' => ['DISCORD_BOT_URL' => 'https://bot'],
        ]);
        $this->assertArrayNotHasKey('mapId', $full);
        $this->assertTrue($full['mapSwitch']);
        $this->assertSame([['prId' => 12, 'commit' => 'abc']], $full['testMerges']);
        $this->assertSame(['secrets' => 'KEY value'], $full['config']);
        $this->assertSame(['DISCORD_BOT_URL' => 'https://bot'], $full['buildEnv']);
    }

    public function test_r2_spec_uploads_to_per_build_rsc_key(): void
    {
        config([
            'services.game_cdn.driver' => 'r2',
            'services.game_cdn.url' => 'https://cdn.goonhub.com/',
        ]);
        $server = new GameServer;
        $server->server_id = 'main1';
        $settings = new GameBuildSetting;
        $settings->branch = 'master';
        $settings->byond_major = 516;
        $settings->byond_minor = 1688;
        $settings->rustg_version = 'v7.1.1-G';

        $spec = RemoteBuildSpec::make($server, $settings, 42);

        $this->assertTrue(RemoteBuildSpec::uploadsCdn());
        $this->assertSame([
            'version' => 1,
            'baseUrl' => 'https://cdn.goonhub.com/main1',
            'preloadRscUrl' => 'https://cdn.goonhub.com/rsc/main1/42.zip',
            'upload' => ['assetsPrefix' => 'main1/', 'rscKey' => 'rsc/main1/42.zip'],
        ], $spec['cdn']);
    }
}
