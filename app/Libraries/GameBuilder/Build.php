<?php

namespace App\Libraries\GameBuilder;

use App\Events\GameBuildCancelled;
use App\Events\GameBuildLog as EventsGameBuildLog;
use App\Events\GameBuildStarted;
use App\Facades\GameBridge;
use App\Libraries\DiscordBot;
use App\Models\GameBuild;
use App\Models\GameBuildLog;
use App\Models\GameBuildSecret;
use App\Models\GameBuildSetting;
use App\Models\GameBuildTestMerge;
use App\Models\GameServer;
use App\Models\PlayerAdmin;
use App\Services\GameBuilder;
use App\Services\Overseer;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use ZipArchive;

class Build implements RemoteBuildHandler
{
    private GameServer $server;

    private PlayerAdmin $admin;

    private GameBuild $model;

    private GameBuildSetting $settings;

    private $mapSwitch = false;

    public static $path = 'app/game-builder';

    private $rootDir;

    private $rootByondDir;

    private $rootRustgDir;

    private $rootByondTracyWriterDir;

    private $serverDir;

    private $buildDir;

    private $buildCdnDir;

    private $artifactsDir;

    private $maxArtifacts = 3;

    private $cdnTargetRoot = '/cdn';

    private $cdnTarget;

    private $cdnVersion = 1;

    private $testMergeConflicts = [];

    private $error = '';

    private $cancelled = false;

    private $cancelCacheKey;

    private $logs = [];

    private $lastLogFlush = 0;

    private $logFlushBatchTime = 1;

    /** The builder's final result event. */
    private ?array $remoteResult = null;

    public function __construct(GameServer $server, PlayerAdmin $admin, bool $mapSwitch = false)
    {
        $this->server = $server;
        $this->admin = $admin;
        $this->settings = GameBuildSetting::with(['map'])
            ->where('server_id', $server->server_id)
            ->first();

        $this->mapSwitch = $mapSwitch && $this->settings->map_id ? true : false;

        $this->rootDir = storage_path($this::$path);
        $this->rootByondDir = "{$this->rootDir}/byond";
        $this->rootRustgDir = "{$this->rootDir}/rustg";
        $this->rootByondTracyWriterDir = "{$this->rootDir}/byond-tracy-writer";
        $this->serverDir = "{$this->rootDir}/servers/{$server->server_id}";
        $this->buildDir = "{$this->serverDir}/build";
        $this->buildCdnDir = "{$this->serverDir}/buildcdn";
        $this->artifactsDir = "{$this->serverDir}/artifacts";

        if (app()->environment('local')) {
            $this->cdnTargetRoot = "{$this->rootDir}/cdn";
            if (File::missing($this->cdnTargetRoot)) {
                File::makeDirectory($this->cdnTargetRoot);
            }
        }
        $this->cdnTarget = "{$this->cdnTargetRoot}/{$server->server_id}";

        $this->cancelCacheKey = "GameBuild-{$this->server->server_id}-cancel";
        Cache::forget($this->cancelCacheKey);

        if (File::missing($this->rootDir)) {
            File::makeDirectory($this->rootDir);
        }

        $this->log("Created build object for {$server->server_id}");
    }

    private function flushLogs()
    {
        if (empty($this->logs)) {
            return;
        }
        $this->lastLogFlush = time();

        $logCount = count($this->logs);
        $logs = [];
        $limit = (int) config('reverb.servers.reverb.max_request_size');
        foreach ($this->logs as $log) {
            $newLogs = $logs;
            $newLogs[] = $log;
            if (strlen(json_encode($newLogs)) > $limit) {
                break;
            }
            $logs = $newLogs;
        }

        $dispatchCount = count($logs);
        array_splice($this->logs, 0, $dispatchCount);

        GameBuildLog::insert($logs);
        EventsGameBuildLog::dispatch($this->model->id, $logs);

        if ($dispatchCount < $logCount) {
            $this->flushLogs();
        }
    }

    public function log($msg, $type = 'out', ?string $group = null, bool $flush = false)
    {
        if (str_ends_with($msg, "\n")) {
            $msg = substr($msg, 0, -1);
        }
        $msg = trim($msg);

        if (empty($msg)) {
            return;
        }

        if (isset($this->model)) {
            $log = [
                'build_id' => $this->model->id,
                'log' => '',
                'type' => $type,
                'group' => $group,
                'created_at' => now()->toIso8601String(),
            ];

            $preLogSize = strlen(json_encode($log));
            $limit = (int) config('reverb.servers.reverb.max_request_size') - 1000;
            $msgLimit = $limit - $preLogSize;

            if (strlen($msg) <= $msgLimit) {
                // Message fits within limit
                $log['log'] = $msg;
                $this->logs[] = $log;
            } else {
                // Message is too long, split it
                $trimmedMsg = mb_strcut($msg, 0, $msgLimit - 3, 'UTF-8').'...';
                $log['log'] = $trimmedMsg;
                $this->logs[] = $log;

                // Get remaining text and create new log entry
                $remaining = '...'.mb_strcut($msg, $msgLimit - 3, strlen($msg), 'UTF-8');
                if (! empty(trim($remaining))) {
                    $this->log($remaining, $type, $group, $flush);
                }
            }
        }

        if ($flush || time() - $this->lastLogFlush > $this->logFlushBatchTime) {
            $this->flushLogs();
        }
    }

    public function runProcess(Process $process, bool $logOut = true, bool $logErr = true)
    {
        $line = '';
        $process->start(function ($type, $out) use (&$line, $logOut, $logErr) {
            if ($type === 'out' && ! $logOut) {
                return;
            }
            if ($type === 'err' && ! $logErr) {
                return;
            }
            if (! str_ends_with($out, "\n")) {
                $line .= $out;
            } else {
                $this->log(empty($line) ? $out : $line, $type);
                $line = '';
            }
        });
        $process->wait();
        if (! $process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }
    }

    public function checkCancelled()
    {
        if (Cache::has($this->cancelCacheKey)) {
            throw new CancelledException;
        }
    }

    public static function cancel(string $serverId, int $adminId, string $reason = '')
    {
        GameBuildCancelled::dispatch($serverId, $adminId, 'current');
        // The running job notices this and forwards the cancel to the game builder.
        Cache::set("GameBuild-$serverId-cancel", ['adminId' => $adminId, 'reason' => $reason]);
    }

    private function getBuildStamp()
    {
        return $this->model->id;
    }

    private function createModel()
    {
        $this->checkCancelled();
        $this->log('Creating model');

        $testMerges = GameBuildTestMerge::select([
            'pr_id', 'added_by', 'updated_by', 'commit', 'created_at', 'updated_at',
        ])
            ->where('setting_id', $this->settings->id)
            ->get();

        $gameBuild = new GameBuild;
        $gameBuild->server_id = $this->server->server_id;
        $gameBuild->started_by = $this->admin->id;
        $gameBuild->branch = $this->settings->branch;
        $gameBuild->map_switch = $this->mapSwitch;
        $gameBuild->map_id = $this->settings->map_id;
        $gameBuild->test_merges = $testMerges->toArray();
        $gameBuild->save();

        Cache::set("GameBuild-{$this->server->server_id}-build", $gameBuild->id, 600);

        $this->model = $gameBuild;
    }

    private function generateSecrets()
    {
        $this->checkCancelled();
        $this->log('Generating secrets');
        $secrets = GameBuildSecret::where(function ($query) {
            $query->whereNull('server_id')->whereNull('server_group_id');
        })
            ->orWhere('server_id', $this->server->id)
            ->orWhere('server_group_id', $this->server->group_id)
            ->get()->map(function ($secret) {
                $key = Str::upper($secret->key);

                return "$key {$secret->value}";
            })->toArray();

        $secrets[] = 'GOONHUB_URL '.config('app.url');
        $secrets[] = 'GOONHUB_API_ENDPOINT '.config('app.api_url');
        $secrets[] = 'GOONHUB_EVENTS_PASSWORD '.config('database.redis.events.password');

        return implode("\n", $secrets);
    }

    /**
     * Overseer requires runtime archives to contain a version directory
     *
     * @phpstan-impure
     */
    private function isValidRustgZip(string $path, string $version): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }
        $valid = $zip->locateName("$version/librust_g.so") !== false;
        $zip->close();

        return $valid;
    }

    private function cleanupArtifacts()
    {
        $this->log('Cleaning up old artifacts');
        $artifacts = collect(File::allFiles($this->artifactsDir))
            ->filter(function ($artifact) {
                return str_starts_with($artifact->getFilename(), 'game-') && $artifact->getExtension() === 'gz';
            })
            ->sortBy(function (SplFileInfo $artifact) {
                preg_match('/^game-(\d+)\.tar\.gz$/i', $artifact->getFilename(), $matches);

                return (int) $matches[1];
            })
            ->values();

        if ($artifacts->count() > $this->maxArtifacts) {
            for ($i = 0; $i < ($artifacts->count() - $this->maxArtifacts); $i++) {
                File::delete($artifacts[$i]);
            }
        }
    }

    private function deployCdn()
    {
        $this->checkCancelled();
        $this->log('Deploying CDN assets');

        if (! File::exists($this->cdnTarget)) {
            File::makeDirectory($this->cdnTarget);
        }
        $process = Process::fromShellCommandline("mv {$this->buildDir}/rsc.zip {$this->cdnTarget}/");
        $this->runProcess($process);
        if (File::exists("{$this->buildCdnDir}/browserassets/build") && ! File::isEmptyDirectory("{$this->buildCdnDir}/browserassets/build")) {
            $process = Process::fromShellCommandline(
                'rsync -rl --ignore-existing '.
                "{$this->buildCdnDir}/browserassets/build/* ".
                "{$this->cdnTarget}/"
            );
            $this->runProcess($process);
            // File::copy("{$this->buildCdnDir}/browserassets/build/manifest.json", "{$this->cdnTarget}/manifest.json");
            File::deleteDirectory("{$this->buildCdnDir}/browserassets/build");
        }
    }

    private function uploadArtifacts()
    {
        $this->checkCancelled();
        if (! App::isProduction()) {
            return;
        }
        $this->log('Checking what artifacts the remote server wants');
        $buildStamp = $this->getBuildStamp();
        $byondVersion = "{$this->settings->byond_major}.{$this->settings->byond_minor}";

        $toUpload = ['game' => false, 'byond' => false, 'rustg' => false];
        $res = app(Overseer::class)->checkBuild($this->server->overseer ?? '', [
            'server' => $this->server->server_id,
            'buildstamp' => $buildStamp,
            'byond' => $byondVersion,
            'rustg' => $this->settings->rustg_version,
        ]);
        if (isset($res['outdated'])) {
            $toUpload = array_merge($toUpload, array_intersect_key($res['outdated'], $toUpload));
        }

        if (in_array(true, $toUpload, true) === false) {
            $this->log('Remote server wants no new artifacts');

            return;
        }

        $files = [];
        if ($toUpload['game']) {
            $this->log('Attaching new game build artifact to upload');
            $files['build'] = "{$this->artifactsDir}/game-$buildStamp.tar.gz";
        }
        if ($toUpload['byond']) {
            $this->log('Attaching new byond artifact to upload');
            $files['byond'] = "{$this->rootByondDir}/$byondVersion.tar.gz";
        }
        if ($toUpload['rustg']) {
            $this->log('Attaching new rust-g artifact to upload');
            $files['rustg'] = "{$this->rootRustgDir}/{$this->settings->rustg_version}.zip";
        }
        $this->log('Uploading new artifacts to Overseer');
        app(Overseer::class)->uploadBuild($this->server->overseer ?? '', $this->server->server_id, $files);
    }

    /**
     * The goonstation-builder build request. See the goonstation-builder README.
     */
    private function remoteSpec(): array
    {
        $testMerges = GameBuildTestMerge::where('setting_id', $this->settings->id)
            ->get()
            ->map(fn (GameBuildTestMerge $testMerge) => array_filter([
                'prId' => $testMerge->pr_id,
                'commit' => $testMerge->commit ?: null,
            ]))
            ->values()
            ->all();

        $buildEnv = [];
        foreach (['DISCORD_BOT_URL', 'DISCORD_BOT_CRASH_KEY'] as $key) {
            $secret = GameBuildSecret::where('key', $key)->first();
            if ($secret) {
                $buildEnv[$key] = $secret->value;
            }
        }

        return RemoteBuildSpec::make($this->server, $this->settings, $this->model->id, [
            'mapSwitch' => $this->mapSwitch,
            'cdnVersion' => $this->cdnVersion,
            'testMerges' => $testMerges,
            'secrets' => $this->generateSecrets(),
            'buildEnv' => $buildEnv,
        ]);
    }

    /**
     * Run the build on the goonstation-builder service, then fetch its
     * artifacts into the places deployCdn() and uploadArtifacts() read from.
     */
    private function buildRemote()
    {
        $this->checkCancelled();
        $this->log('Sending build to the game builder');

        $remoteBuild = new RemoteBuild(app(GameBuilder::class), $this);
        ['id' => $id, 'result' => $result] = $remoteBuild->run($this->remoteSpec());
        $this->remoteResult = $result;

        switch ($result['status'] ?? null) {
            case 'succeeded':
                break;
            case 'cancelled':
                if (Cache::has($this->cancelCacheKey)) {
                    throw new CancelledException;
                }
                throw new RuntimeException('The game builder cancelled the build.');
            default:
                $error = $result['error'] ?? '';
                throw new RuntimeException(is_string($error) && $error !== '' ? $error : 'Build failed on the game builder.');
        }

        $this->downloadRemoteArtifacts($remoteBuild, $id, $result);
        $this->syncRemoteRuntimes();
    }

    private function downloadRemoteArtifacts(RemoteBuild $remoteBuild, string $id, array $result)
    {
        $this->checkCancelled();
        $this->log('Downloading artifacts from the game builder', group: 'Artifact Download');
        $buildStamp = $this->getBuildStamp();

        File::ensureDirectoryExists($this->artifactsDir);
        $gameArchive = "{$this->artifactsDir}/game-{$buildStamp}.tar.gz";

        if (RemoteBuildSpec::uploadsCdn()) {
            // The builder already uploaded the CDN assets and rsc.zip to R2.
            $remoteBuild->downloadArtifacts($id, $result, ['game.tar.gz' => $gameArchive]);
            $this->cleanupArtifacts();

            return;
        }

        File::ensureDirectoryExists($this->buildDir);
        File::ensureDirectoryExists($this->buildCdnDir);
        $cdnArchive = "{$this->buildCdnDir}/cdn-{$buildStamp}.tar.gz";

        $downloaded = $remoteBuild->downloadArtifacts($id, $result, [
            'game.tar.gz' => $gameArchive,
            'rsc.zip' => "{$this->buildDir}/rsc.zip",
            'cdn.tar.gz' => $cdnArchive,
        ], optional: ['cdn.tar.gz']);

        if (isset($downloaded['cdn.tar.gz'])) {
            // deployCdn() publishes browserassets/build.
            $this->log('Extracting CDN assets');
            $cdnBuild = "{$this->buildCdnDir}/browserassets/build";
            File::deleteDirectory($cdnBuild);
            File::makeDirectory($cdnBuild, recursive: true);
            try {
                $this->runProcess(new Process([
                    'tar', '-xzf', $cdnArchive, '-C', $cdnBuild, '--no-same-owner', '--no-same-permissions',
                ]));
            } finally {
                File::delete($cdnArchive);
            }
        }

        $this->cleanupArtifacts();
    }

    /**
     * Keep local copies of the runtimes this build uses, which
     * uploadArtifacts() and GameBuildArtifactsController serve from disk.
     */
    private function syncRemoteRuntimes()
    {
        $this->checkCancelled();
        $client = app(GameBuilder::class);
        $byondVersion = "{$this->settings->byond_major}.{$this->settings->byond_minor}";
        $rustgVersion = $this->settings->rustg_version;

        File::ensureDirectoryExists($this->rootByondDir);
        $byondArchive = "{$this->rootByondDir}/$byondVersion.tar.gz";
        if (File::missing($byondArchive)) {
            $this->log("Downloading BYOND $byondVersion from the game builder");
            $client->downloadRuntime("byond/$byondVersion.tar.gz", $byondArchive);
        }

        File::ensureDirectoryExists($this->rootRustgDir);
        $rustgArchive = "{$this->rootRustgDir}/$rustgVersion.zip";
        if (! $this->isValidRustgZip($rustgArchive, $rustgVersion)) {
            $this->log("Downloading Rust-G $rustgVersion from the game builder");
            $client->downloadRuntime("rustg/$rustgVersion.zip", $rustgArchive);
            if (! $this->isValidRustgZip($rustgArchive, $rustgVersion)) {
                File::delete($rustgArchive);
                throw new RuntimeException("Rust-G $rustgVersion zip does not contain $rustgVersion/librust_g.so");
            }
        }

        // The profiler is already inside the game archive; this copy only
        // backs the download endpoint, so a failed refresh isn't fatal.
        File::ensureDirectoryExists($this->rootByondTracyWriterDir);
        try {
            $client->downloadRuntime('byond-tracy-writer/latest.zip', "{$this->rootByondTracyWriterDir}/latest.zip");
        } catch (\Throwable $e) {
            $this->log('Failed to refresh byond-tracy-writer from the game builder: '.$e->getMessage());
        }
    }

    public function builderLog(string $line, string $type, ?string $group): void
    {
        $this->log($line, $type, $group);
    }

    public function builderCommit(string $commit): void
    {
        $this->model->commit = $commit;
        $this->model->save();
    }

    public function builderTestMerge(int $prId, string $commit, bool $merged, string $conflicts): void
    {
        // Pin the commit the builder used, so future builds don't silently
        // pick up new (unreviewed) commits.
        if ($commit !== '') {
            $testMerge = GameBuildTestMerge::where('setting_id', $this->settings->id)
                ->where('pr_id', $prId)
                ->first();
            if ($testMerge && ! $testMerge->commit) {
                $testMerge->commit = $commit;
                $testMerge->save();
            }
        }

        if (! $merged) {
            $this->testMergeConflicts[] = ['prId' => $prId, 'files' => $conflicts];
        }
    }

    public function start()
    {
        try {
            $this->lastLogFlush = time();
            $this->createModel();
            GameBuildStarted::dispatch($this->server->id, $this->model);

            $this->buildRemote();

            $this->log('Starting deployments', group: 'Deployment');
            if (! RemoteBuildSpec::uploadsCdn()) {
                $this->deployCdn();
            }
            $this->uploadArtifacts();

            if ($this->mapSwitch) {
                $this->notifyGameOfMapSwitch();
            }

        } catch (ProcessFailedException $e) {
            $process = $e->getProcess();
            $message = $process->getErrorOutput();
            if (! $message) {
                $message = $process->getOutput();
            }
            $this->log($message, group: 'error');
            $this->error = $message ? $message : true;

        } catch (CancelledException) {
            $cancelled = Cache::get($this->cancelCacheKey);
            Cache::forget($this->cancelCacheKey);

            $this->cancelled = true;
            $this->model->cancelled = true;
            $this->model->cancelled_by = $cancelled['adminId'];
            $this->model->cancelled_reason = $cancelled['reason'];
            $cancelledByAdmin = PlayerAdmin::firstWhere('id', $cancelled['adminId']);
            $cancelledByAdmin = $cancelledByAdmin->alias ?: $cancelledByAdmin->player->ckey;

            $logMessage = "Build cancelled by $cancelledByAdmin";
            if ($cancelled['reason']) {
                $logMessage .= ": {$cancelled['reason']}";
            }

            $this->log($logMessage, group: 'error-reset');

        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $logMessage = $e->getCode() === 69 ? 'Failed!' : $message;
            $this->log($logMessage, group: 'error');
            $this->error = $message ? $message : true;
        }

        $this->model->ended_at = now();
        $this->model->failed = (bool) $this->error;
        $this->model->save();

        $this->notifyDiscordBot();

        $this->log('Finished build', group: 'reset');
        $this->flushLogs();
    }

    private function notifyDiscordBot()
    {
        if (! App::isProduction()) {
            return;
        }
        $this->log('Notifying Discord bot', group: 'Discord Notification');

        $commit = $this->remoteResult['branchCommit'] ?? null;
        $author = $this->remoteResult['author'] ?? null;
        $message = $this->remoteResult['message'] ?? null;
        $data = [
            'server' => $this->server->server_id,
            'server_name' => $this->server->name,
            'last_compile' => $this->error,
            'branch' => $this->settings->branch,
            'author' => $author,
            'message' => $message,
            'mapSwitch' => $this->mapSwitch,
            'commit' => $commit,
            'error' => (bool) $this->error,
            'cancelled' => $this->cancelled,
            'mergeConflicts' => $this->testMergeConflicts,
        ];

        try {
            DiscordBot::export('wireci/build_finished', 'POST', $data);
        } catch (\Throwable $e) {
            $this->log($e->getMessage(), group: 'error');
        }
    }

    private function notifyGameOfMapSwitch()
    {
        $this->checkCancelled();
        if (! App::isProduction()) {
            return;
        }
        $this->log('Notifying game of map switch', group: 'Map Switch Notification');

        // TODO: some way to cancel bridge comm?
        GameBridge::server($this->server->server_id)
            ->force(true)
            ->priority('high')
            ->sendAndForget([
                'type' => 'mapSwitchDone',
                'map' => $this->error ? 'FAILED' : $this->settings->map_id,
            ]);
    }
}
