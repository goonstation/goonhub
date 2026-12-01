<?php

namespace App\Libraries\GameBuilder;

/**
 * Receives what a remote build reports while it runs.
 */
interface RemoteBuildHandler
{
    /** A log line. $type is "out" or "err"; $group starts a UI log group. */
    public function builderLog(string $line, string $type, ?string $group): void;

    /** The commit being built, before test merges. */
    public function builderCommit(string $commit): void;

    /** A processed test merge. $commit is the PR commit used; $conflicts lists conflicting files. */
    public function builderTestMerge(int $prId, string $commit, bool $merged, string $conflicts): void;

    /**
     * Throw CancelledException if the build was cancelled in goonhub.
     *
     * @throws CancelledException
     */
    public function checkCancelled();
}
