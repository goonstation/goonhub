<?php

namespace App\Libraries\GameBuilder;

use App\Events\GameBuildCancelled;
use App\Events\GameBuildLog as EventsGameBuildLog;
use App\Events\GameBuildStarted;
use App\Exceptions\ByondOutageException;
use App\Facades\GameBridge;
use App\Helpers\QueryByond;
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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process as FacadesProcess;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use ZipArchive;

class Build implements RemoteBuildHandler
{
    private GameServer $server;

    private PlayerAdmin $admin;

    private Repo $repo;

    private GameBuild $model;

    private GameBuildSetting $settings;

    private $mapSwitch = false;

    public static $path = 'app/game-builder';

    private $rootDir;

    private $tmpDir = '/tmp';

    private $rootByondDir;

    private $rootRustgDir;

    private $rootByondTracyWriterDir;

    private $byondDir;

    private $serverDir;

    private $buildDir;

    private $buildCdnDir;

    private $artifactsDir;

    private $maxArtifacts = 3;

    private $cdnTargetRoot = '/cdn';

    private $cdnTarget;

    private $cdnVersion = 1;

    private $testMergeBranch;

    private $testMergeSuccesses = [];

    private $testMergeConflicts = [];

    private $error = '';

    private $cancelled = false;

    private $procCacheKey;

    private $cancelCacheKey;

    private $logs = [];

    private $lastLogFlush = 0;

    private $logFlushBatchTime = 1;

    /** Whether this build runs on the goonstation-builder service. */
    private bool $remote;

    /** The builder's final result event, for remote builds. */
    private ?array $remoteResult = null;

    public function __construct(GameServer $server, PlayerAdmin $admin, bool $mapSwitch = false)
    {
        $this->server = $server;
        $this->admin = $admin;
        $this->settings = GameBuildSetting::with(['map'])
            ->where('server_id', $server->server_id)
            ->first();

        $this->mapSwitch = $mapSwitch && $this->settings->map_id ? true : false;
        $this->remote = GameBuilder::enabled();

        $this->rootDir = storage_path($this::$path);
        $this->rootByondDir = "{$this->rootDir}/byond";
        $this->rootRustgDir = "{$this->rootDir}/rustg";
        $this->rootByondTracyWriterDir = "{$this->rootDir}/byond-tracy-writer";
        $this->serverDir = "{$this->rootDir}/servers/{$server->server_id}";
        $this->buildDir = "{$this->serverDir}/build";
        $this->buildCdnDir = "{$this->serverDir}/buildcdn";
        $this->artifactsDir = "{$this->serverDir}/artifacts";

        $byondVersion = "{$this->settings->byond_major}.{$this->settings->byond_minor}";
        $this->byondDir = "{$this->rootByondDir}/$byondVersion";

        if (app()->environment('local')) {
            $this->cdnTargetRoot = "{$this->rootDir}/cdn";
            if (File::missing($this->cdnTargetRoot)) {
                File::makeDirectory($this->cdnTargetRoot);
            }
        }
        $this->cdnTarget = "{$this->cdnTargetRoot}/{$server->server_id}";

        $this->procCacheKey = "GameBuild-{$this->server->server_id}-proc";
        Cache::forget($this->procCacheKey);
        $this->cancelCacheKey = "GameBuild-{$this->server->server_id}-cancel";
        Cache::forget($this->cancelCacheKey);

        if (File::missing($this->rootDir)) {
            File::makeDirectory($this->rootDir);
        }

        $this->repo = new Repo($this, $this->serverDir);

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
        Cache::set($this->procCacheKey, $process->getPid());
        $process->wait();
        Cache::forget($this->procCacheKey);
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
        Cache::set("GameBuild-$serverId-cancel", ['adminId' => $adminId, 'reason' => $reason]);
        $pid = Cache::get("GameBuild-$serverId-proc");
        if ($pid) {
            FacadesProcess::run("kill -9 $pid");
        }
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

    private function mergeTestMerges()
    {
        $this->checkCancelled();
        $this->log('Checking for test merges', group: 'Test Merges');
        $testMerges = GameBuildTestMerge::where('setting_id', $this->settings->id)
            ->get();

        if ($testMerges->isEmpty()) {
            $this->log('None found');

            return;
        }

        // Create and checkout testmerge branch if test merges found
        $this->testMergeBranch = 'testmerge-'.time();
        $this->repo->createAndCheckoutBranch($this->testMergeBranch);

        foreach ($testMerges as $testMerge) {
            if ($this->mergeTestMerge($testMerge)) {
                $this->testMergeSuccesses[] = $testMerge->pr_id;
            }
        }
    }

    private function mergeTestMerge(GameBuildTestMerge $testMerge)
    {
        $this->checkCancelled();
        $this->log("Merging PR #{$testMerge->pr_id}");
        $prBranch = "pr-{$testMerge->pr_id}";

        // This fetches the PR and makes a new branch at the latest HEAD
        $this->repo->fetchPr($testMerge->pr_id);
        $this->repo->checkout($prBranch);

        if ($testMerge->commit) {
            // Move the new PR branch to a specific commit if specified
            $this->repo->resetBranchToCommit($testMerge->commit);
        } else {
            // If no commit was specified, save whatever the latest HEAD commit is
            // This is so we don't always update to the latest on future merges, which introduces security risks
            $latestCommitHash = $this->repo->getHash();
            $testMerge->commit = $latestCommitHash;
            $testMerge->save();
        }

        // Move back to our primary test merge branch
        $this->repo->checkout($this->testMergeBranch);

        // Attempt to merge PR in, with handling to skip it if there are conflicts
        try {
            $this->repo->merge($prBranch);
        } catch (ProcessFailedException) {
            $conflictedFiles = $this->repo->getConflictedFiles();
            if ($conflictedFiles === '+secret' && $this->repo->resolveSecretConflict()) {
                $this->log('Merged conflict in +secret');
            } else {
                $this->log('Failed to merge due to conflicts');
                $this->testMergeConflicts[] = [
                    'prId' => $testMerge->pr_id,
                    'files' => $conflictedFiles,
                ];
                $this->repo->abortMerge();

                return false;
            }
        }

        $this->repo->commit("Testmerge $prBranch");

        return true;
    }

    private function generateBuildDefines()
    {
        $this->checkCancelled();
        $this->log('Generating build defines');
        $localHash = $this->repo->getHash();
        $localAuthor = $this->repo->getAuthor($localHash);
        $originHash = $this->repo->getHash($this->settings->branch);
        $originAuthor = $this->repo->getAuthor($originHash);
        $now = now();

        $defines = [
            '#define LIVE_SERVER',
            "var/global/vcs_revision = \"$localHash\"",
            "var/global/vcs_author = \"$localAuthor\"",
            "#define VCS_REVISION \"$localHash\"",
            "#define VCS_AUTHOR \"$localAuthor\"",
            "#define ORIGIN_REVISION \"$originHash\"",
            "#define ORIGIN_AUTHOR \"$originAuthor\"",
            "#define BUILD_TIME_TIMEZONE_ALPHA \"{$now->getTimezone()->getName()}\"",
            "#define BUILD_TIME_TIMEZONE_OFFSET {$now->getOffset()}",
            "#define BUILD_TIME_FULL \"{$now->toDateTimeString()}\"",
            "#define BUILD_TIME_YEAR {$now->year}",
            "#define BUILD_TIME_MONTH {$now->month}",
            "#define BUILD_TIME_DAY {$now->day}",
            "#define BUILD_TIME_HOUR {$now->hour}",
            "#define BUILD_TIME_MINUTE {$now->minute}",
            "#define BUILD_TIME_SECOND {$now->second}",
            "#define BUILD_TIME_UNIX {$now->unix()}",
            "#define PRELOAD_RSC_URL \"http://cdn-{$this->server->server_id}.goonhub.com/rsc.zip\"",
            "#define CDN_VERSION {$this->cdnVersion}",
        ];

        if ($this->settings->map_id) {
            $defines[] = "#define MAP_OVERRIDE_{$this->settings->map_id}";
        }
        if ($this->settings->rp_mode) {
            $defines[] = '#define RP_MODE';
        }
        if (! empty($this->testMergeSuccesses)) {
            $mergedPrIds = implode(',', $this->testMergeSuccesses);
            $defines[] = "#define TESTMERGE_PRS list($mergedPrIds)";

            foreach ($this->testMergeSuccesses as $prId) {
                $defines[] = "#define TESTMERGE_$prId";
            }
        }

        return implode("\n", $defines);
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

    private function prepareBuildDir()
    {
        $this->checkCancelled();
        $this->log('Preparing build directory', group: 'Build Preparation');

        // Ensure build dir exists and is empty
        if (File::exists($this->buildDir)) {
            File::deleteDirectory($this->buildDir, preserve: true);
        } else {
            File::makeDirectory($this->buildDir, recursive: true);
        }

        // Copy repo dir contents to build, without git history
        $this->log('Copying repository to build directory');
        $process = Process::fromShellCommandline("rsync -a --exclude=.git {$this->repo->repoDir}/ {$this->buildDir}");
        $this->runProcess($process);

        // Defines needed to compile the game correctly
        File::put("{$this->buildDir}/_std/__build.dm", $this->generateBuildDefines());

        // Merge various secret things into the main repo
        $this->log('Merging in secret repository config');
        File::copyDirectory("{$this->buildDir}/+secret/config", "{$this->buildDir}/config");

        // Add secret tokens to config
        File::append("{$this->buildDir}/config/config.txt", $this->generateSecrets());
    }

    private function updateByond()
    {
        $this->checkCancelled();
        $this->log('Checking for updates', group: 'Byond');
        $version = "{$this->settings->byond_major}.{$this->settings->byond_minor}";

        if (File::exists($this->byondDir)) {
            // Byond version already downloaded
            $this->log("Already downloaded $version");

            return;
        }

        $this->log('Updating');

        if (! File::exists($this->rootByondDir)) {
            File::makeDirectory($this->rootByondDir);
        }

        $workDir = $this->tmpDir.'/byond-'.time();
        File::makeDirectory($workDir, recursive: true);

        Http::sink("$workDir/byond.zip")
            ->get("https://byond-builds.dm-lang.org/{$this->settings->byond_major}/{$version}_byond_linux.zip");

        // try {
        //     QueryByond::query(
        //         "https://www.byond.com/download/build/{$this->settings->byond_major}/{$version}_byond_linux.zip",
        //         Http::sink("$workDir/byond.zip")
        //     );
        // } catch (ByondOutageException) {
        //     throw new \Exception('Byond is experiencing an outage, unable to download new version');
        // }

        $zip = new ZipArchive;
        $zip->open("$workDir/byond.zip");
        $zip->extractTo($workDir);
        $zip->close();
        File::moveDirectory("$workDir/byond", "$workDir/$version");
        // ZipArchive does not restore permissions
        shell_exec("chmod -R 770 $workDir/$version");

        $process = new Process([
            'tar', 'czf',
            "{$this->rootByondDir}/$version.tar.gz",
            $version,
        ], cwd: $workDir);
        $this->runProcess($process);

        shell_exec("mv $workDir/$version {$this->byondDir}");
        File::deleteDirectory($workDir);

        $this->log("Downloaded $version");
    }

    private function compile()
    {
        $this->checkCancelled();
        $this->log('Compiling', group: 'Compilation');

        // Debug: cause a compile error
        // File::append("{$this->buildDir}/code/world/world.dm", "\nthisProcDoesNotExist()");

        $process = new Process(
            ["{$this->byondDir}/bin/DreamMaker", 'goonstation.dme'],
            cwd: $this->buildDir,
            env: [
                'PATH' => "{$this->byondDir}/bin:".getenv('PATH'),
                'LD_LIBRARY_PATH' => "{$this->byondDir}/bin",
            ],
            timeout: 150 // 2.5 minutes
        );
        $this->runProcess($process);

        $this->log('Success');
    }

    private function updateRustg()
    {
        $this->checkCancelled();
        $this->log('Checking for updates', group: 'Rust-G');

        $version = $this->settings->rustg_version;
        $path = "{$this->rootRustgDir}/$version.zip";
        if ($this->isValidRustgZip($path, $version)) {
            // Rust-G version already downloaded
            $this->log("Already downloaded $version");

            return;
        }

        $this->log('Updating');

        if (! File::exists($this->rootRustgDir)) {
            File::makeDirectory($this->rootRustgDir);
        }

        Http::sink($path)
            ->connectTimeout(15)
            ->retry(3, 2000, throw: false)
            ->get("https://rustg.goonhub.com/$version.zip")
            ->throw();

        if (! $this->isValidRustgZip($path, $version)) {
            File::delete($path);
            throw new \Exception("Rust-G $version zip does not contain $version/librust_g.so");
        }

        $this->log("Downloaded $version");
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

    private function updateByondTracyWriter()
    {
        $this->checkCancelled();
        $this->log('Checking for updates', group: 'BYOND Tracy Writer');

        $artifactPath = "{$this->rootByondTracyWriterDir}/latest.zip";
        $this->log('Refreshing latest artifact');

        if (! File::exists($this->rootByondTracyWriterDir)) {
            File::makeDirectory($this->rootByondTracyWriterDir);
        }

        // Download to a temp file so a failed refresh never destroys the last good artifact
        $tmpPath = "$artifactPath.tmp";
        File::delete($tmpPath);

        try {
            Http::sink($tmpPath)
                ->connectTimeout(15)
                ->timeout(120)
                ->retry(3, 2000, throw: false)
                ->throw()
                ->get('https://byond-tracy-writer.goonhub.com/latest.zip');
            File::move($tmpPath, $artifactPath);
        } catch (\Throwable $e) {
            File::delete($tmpPath);
            if (! File::exists($artifactPath)) {
                throw $e;
            }
            $this->log('Download failed, using previously cached byond-tracy-writer: '.$e->getMessage());
        }

        // Unpacked into the build so the profiler is deployed with the Byond version it was built for
        $zip = new ZipArchive;
        $zip->open($artifactPath);
        $zip->extractTo($this->buildDir);
        $zip->close();

        $this->log('Downloaded latest byond-tracy-writer');
    }

    private function buildCdn()
    {
        $this->checkCancelled();
        $this->log('Building CDN', group: 'CDN');
        // if (File::exists($this->buildCdnDir)) {
        //     $process = Process::fromShellCommandline(
        //         "find . -type f \( ".
        //             '! -path "./node_modules/*" '.
        //             '! -path "./build/*" '.
        //             '! -path "./tgui/*" '.
        //         "\) -exec diff -q {} \"{$this->buildDir}/browserassets/\"{} \;",
        //         "{$this->buildCdnDir}/browserassets"
        //     );
        //     $process->run();
        //     $hasBrowserAssetsChanges = (bool) $process->getErrorOutput();

        //     $process = Process::fromShellCommandline(
        //         "find . -type f \( ".
        //             '! -path "./.yarn/*" '.
        //             '! -path "./.pnp.cjs" '.
        //         "\) -exec diff -q {} \"{$this->buildDir}/tgui/\"{} \;",
        //         "{$this->buildCdnDir}/tgui"
        //     );
        //     $process->run();
        //     $hasTguiChanges = (bool) $process->getErrorOutput();

        //     if (! $hasBrowserAssetsChanges && ! $hasTguiChanges) {
        //         // CDN files haven't changed, avoid rebuilding
        //         $this->log('No changes');

        //         return;
        //     }
        // } else {
        //     File::makeDirectory($this->buildCdnDir);
        // }

        if (File::missing($this->buildCdnDir)) {
            File::makeDirectory($this->buildCdnDir);
        }

        $this->log('Preparing build directory');

        // Backup node modules
        File::moveDirectory("{$this->buildCdnDir}/browserassets/node_modules", "{$this->buildCdnDir}/browserassets_modules");
        // Clean up old files
        File::deleteDirectory("{$this->buildCdnDir}/browserassets");
        File::deleteDirectory("{$this->buildCdnDir}/tgui");
        File::deleteDirectory("{$this->buildCdnDir}/+secret");
        // Transfer new files
        File::moveDirectory("{$this->buildDir}/browserassets", "{$this->buildCdnDir}/browserassets");
        File::moveDirectory("{$this->buildDir}/tgui", "{$this->buildCdnDir}/tgui");
        if (File::exists("{$this->buildDir}/+secret/browserassets")) {
            File::copyDirectory("{$this->buildDir}/+secret/browserassets", "{$this->buildCdnDir}/+secret/browserassets");
        }
        // Copy +secret/tgui so tgui build can find secret interfaces relative to its workspace root
        if (File::exists("{$this->buildDir}/+secret/tgui")) {
            File::copyDirectory("{$this->buildDir}/+secret/tgui", "{$this->buildCdnDir}/+secret/tgui");
        }
        // Restore node modules backup
        File::moveDirectory("{$this->buildCdnDir}/browserassets_modules", "{$this->buildCdnDir}/browserassets/node_modules");

        $this->log('Building');

        $process = Process::fromShellCommandline(
            'npm install --no-progress --quiet',
            cwd: "{$this->buildCdnDir}/browserassets",
            timeout: 120
        );
        $this->runProcess($process);

        $process = Process::fromShellCommandline(
            'npm run tgui:manifest',
            cwd: "{$this->buildCdnDir}/browserassets",
            env: ['NODE_ENV' => 'production']
        );
        $this->runProcess($process);

        File::move(
            "{$this->buildCdnDir}/browserassets/build/tgui-manifest.json",
            "{$this->buildCdnDir}/tgui/packages/tgui/goonstation/cdn-manifest.json"
        );

        $yarnEnv = [
            'YARN_ENABLE_COLORS' => false,
            'YARN_ENABLE_PROGRESS_BARS' => false,
            'YARN_ENABLE_TELEMETRY' => false,
        ];

        $process = Process::fromShellCommandline(
            'bin/tgui --clean',
            cwd: "{$this->buildCdnDir}/tgui",
            env: $yarnEnv
        );
        $this->runProcess($process);

        $process = Process::fromShellCommandline(
            'bin/tgui --build',
            cwd: "{$this->buildCdnDir}/tgui",
            env: $yarnEnv
        );
        $this->runProcess($process);

        if (File::exists("{$this->buildCdnDir}/+secret/browserassets/src")) {
            $this->log('Copying secret browserassets');
            $process = Process::fromShellCommandline(
                "rsync -rl {$this->buildCdnDir}/+secret/browserassets/src/ {$this->buildCdnDir}/browserassets/src/"
            );
            $this->runProcess($process);
        }

        $process = Process::fromShellCommandline(
            'npm run build',
            cwd: "{$this->buildCdnDir}/browserassets",
            env: [
                'NODE_ENV' => 'production',
                'CDN_VERSION' => $this->cdnVersion,
                'CDN_BASE_URL' => "https://cdn-{$this->server->server_id}.goonhub.com",
            ]
        );
        $this->runProcess($process);

        $manifest = "{$this->buildCdnDir}/browserassets/build/manifest.json";
        if (File::exists($manifest)) {
            File::copy($manifest, "{$this->buildDir}/cdn-manifest.json");
        }

        $this->log('Built');
    }

    private function createGameArtifacts()
    {
        $this->checkCancelled();
        $this->log('Creating game artifacts', group: 'Game Artifact');
        $buildStamp = $this->getBuildStamp();

        // Dump test merge PR details to json files that the game can later read for whatever
        $this->log('Dumping test merge pull request details');
        File::makeDirectory("{$this->buildDir}/testmerges");
        foreach ($this->testMergeSuccesses as $prId) {
            try {
                Http::sink("{$this->buildDir}/testmerges/$prId.json")
                    ->get("https://api.github.com/repos/goonstation/goonstation/pulls/$prId");
            } catch (\Throwable) {
                // dont care if this fails
            }
        }

        // Stamp runtime tool versions so the game startup script can pick the right stuff
        $this->log('Generating .env.build');
        $buildEnv = [
            "BUILDSTAMP=$buildStamp",
            "BYOND_MAJOR_VERSION={$this->settings->byond_major}",
            "BYOND_MINOR_VERSION={$this->settings->byond_minor}",
            "RUSTG_VERSION={$this->settings->rustg_version}",
        ];
        $discordBotUrl = GameBuildSecret::where('key', 'DISCORD_BOT_URL')->first();
        $discordBotCrashKey = GameBuildSecret::where('key', 'DISCORD_BOT_CRASH_KEY')->first();
        if ($discordBotUrl) {
            $buildEnv[] = "DISCORD_BOT_URL={$discordBotUrl->value}";
        }
        if ($discordBotCrashKey) {
            $buildEnv[] = "DISCORD_BOT_CRASH_KEY={$discordBotCrashKey->value}";
        }
        File::put("{$this->buildDir}/.env.build", implode("\n", $buildEnv));

        $this->log('Creating rsc.zip');
        $zip = new ZipArchive;
        $zip->open("{$this->buildDir}/rsc.zip", ZipArchive::CREATE);
        $zip->addFile("{$this->buildDir}/goonstation.rsc", 'goonstation.rsc');
        $zip->close();

        if (File::missing($this->artifactsDir)) {
            File::makeDirectory($this->artifactsDir);
        }

        // What to include in the deployed game
        $include = [
            'goonstation.dmb', 'goonstation.rsc', 'buildByond.conf', '.env.build', 'cdn-manifest.json',
            'libprof.so',
            'assets', 'config', 'strings', 'sound', 'tools', 'testmerges',
            '+secret/assets', '+secret/strings', '+secret/icons',
        ];
        $this->log('Creating new game build artifact archive');
        $process = new Process([
            'tar', '--exclude=tools/bootstrap/.cache',
            '--warning=no-failed-read', '--ignore-failed-read', '-czf',
            "{$this->artifactsDir}/game-$buildStamp.tar.gz",
            ...$include,
        ], cwd: $this->buildDir);
        $this->runProcess($process);

        $this->cleanupArtifacts();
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
        $serverId = $this->server->server_id;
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

        $spec = [
            'buildId' => $this->model->id,
            'serverId' => $serverId,
            'mapSwitch' => $this->mapSwitch,
            'repo' => config('goonhub.github_organization').'/'.config('goonhub.github_repo'),
            'branch' => $this->settings->branch,
            'byond' => ['major' => (int) $this->settings->byond_major, 'minor' => (int) $this->settings->byond_minor],
            'rustgVersion' => $this->settings->rustg_version,
            'rpMode' => (bool) $this->settings->rp_mode,
            'cdn' => [
                'version' => $this->cdnVersion,
                'baseUrl' => "https://cdn-{$serverId}.goonhub.com",
                'preloadRscUrl' => "http://cdn-{$serverId}.goonhub.com/rsc.zip",
            ],
            'timezone' => now()->getTimezone()->getName(),
            'testMerges' => $testMerges,
            'config' => ['secrets' => $this->generateSecrets()],
        ];
        if ($this->settings->map_id) {
            $spec['mapId'] = $this->settings->map_id;
        }
        if ($buildEnv) {
            $spec['buildEnv'] = $buildEnv;
        }

        return $spec;
    }

    /**
     * Run the build on the goonstation-builder service, then fetch its
     * artifacts into the same places a local build leaves them.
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
        File::ensureDirectoryExists($this->buildDir);
        File::ensureDirectoryExists($this->buildCdnDir);
        $cdnArchive = "{$this->buildCdnDir}/cdn-{$buildStamp}.tar.gz";

        $downloaded = $remoteBuild->downloadArtifacts($id, $result, [
            'game.tar.gz' => "{$this->artifactsDir}/game-{$buildStamp}.tar.gz",
            'rsc.zip' => "{$this->buildDir}/rsc.zip",
            'cdn.tar.gz' => $cdnArchive,
        ], optional: ['cdn.tar.gz']);

        if (isset($downloaded['cdn.tar.gz'])) {
            // deployCdn() publishes browserassets/build, as after a local CDN build.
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
        // pick up new (unreviewed) commits. Same rule as a local build.
        if ($commit !== '') {
            $testMerge = GameBuildTestMerge::where('setting_id', $this->settings->id)
                ->where('pr_id', $prId)
                ->first();
            if ($testMerge && ! $testMerge->commit) {
                $testMerge->commit = $commit;
                $testMerge->save();
            }
        }

        if ($merged) {
            $this->testMergeSuccesses[] = $prId;
        } else {
            $this->testMergeConflicts[] = ['prId' => $prId, 'files' => $conflicts];
        }
    }

    private function buildFull()
    {
        $this->checkCancelled();
        $this->repo->fetch();
        $this->repo->reset();

        $this->model->commit = $this->repo->getHash();
        $this->model->save();

        $this->mergeTestMerges();
        $this->updateByond();
        $this->prepareBuildDir();

        $this->compile();
        $this->updateRustg();
        $this->updateByondTracyWriter();
        $this->buildCdn();
    }

    private function buildMapSwitch()
    {
        $this->checkCancelled();
        $this->model->commit = $this->repo->getHash();
        $this->model->save();

        $this->mergeTestMerges();
        $this->updateByond();
        $this->prepareBuildDir();
        $this->compile();
        $this->updateRustg();
        $this->updateByondTracyWriter();
    }

    public function start()
    {
        try {
            $this->lastLogFlush = time();
            $this->createModel();
            GameBuildStarted::dispatch($this->server->id, $this->model);

            if ($this->remote) {
                $this->buildRemote();
            } else {
                $this->log('Starting build');

                if ($this->mapSwitch) {
                    $this->log('Detected map switch');
                }

                $this->log('Resetting repo', group: 'Repo');
                $this->repo->init();
                $this->repo->checkoutRemote($this->settings->branch);

                if ($this->mapSwitch) {
                    $this->buildMapSwitch();
                } else {
                    $this->buildFull();
                }

                $this->createGameArtifacts();
            }

            $this->log('Starting deployments', group: 'Deployment');
            $this->deployCdn();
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

        } catch (ProcessSignaledException|CancelledException) {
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

        if ($this->remote) {
            $commit = $this->remoteResult['branchCommit'] ?? null;
            $author = $this->remoteResult['author'] ?? null;
            $message = $this->remoteResult['message'] ?? null;
        } else {
            $commit = $this->repo->getHash($this->settings->branch);
            $author = $this->repo->getAuthor($commit);
            $message = $this->repo->getMessage($commit);
        }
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
