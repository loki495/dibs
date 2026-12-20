<?php

declare(strict_types=1);

use App\Actions\ClaimTaskForAgent;
use App\Actions\ReleaseStaleOrDeadClaim;
use App\Models\Issue;
use App\Models\TaskClaim;
use App\Services\Process\LinuxProcessLiveness;
use Illuminate\Support\Facades\DB;

/**
 * Creates a live claim and returns the in-memory model a caller would have read earlier,
 * with its agentSession loaded.
 */
function releaseRaceClaim(bool $expired = false): TaskClaim
{
    $issue = Issue::factory()->create();
    $claim = app(ClaimTaskForAgent::class)->handle($issue, 'local-test-holder', getmypid(), 30)['claim'];
    expect($claim->agentSession->is_verified_live)->toBeTrue();
    if ($expired) {
        $claim->update(['expires_at' => now()->subMinute()]);
    }

    return TaskClaim::query()->findOrFail($claim->id)->load('agentSession');
}

function releaseRaceHolderDead(): void
{
    test()->mock(LinuxProcessLiveness::class)->shouldReceive('currentlyAlive')->andReturn(false);
}

function releaseRaceStoredRow(TaskClaim $claim): object
{
    return DB::table('task_claims')->where('id', $claim->id)->first();
}

it('releases an expired lease as stale and reflects it on the passed model', function (): void {
    $claim = releaseRaceClaim(expired: true);

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $stored = releaseRaceStoredRow($claim);
    expect($reason)->toBe(TaskClaim::END_STALE)
        ->and($stored->released_at)->not->toBeNull()
        ->and($stored->end_reason)->toBe(TaskClaim::END_STALE)
        ->and($claim->released_at)->not->toBeNull()
        ->and($claim->end_reason)->toBe(TaskClaim::END_STALE);
});

it('releases a verified holder whose process is gone as dead and reflects it on the passed model', function (): void {
    $claim = releaseRaceClaim();
    releaseRaceHolderDead();

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $stored = releaseRaceStoredRow($claim);
    expect($reason)->toBe(TaskClaim::END_DEAD)
        ->and($stored->released_at)->not->toBeNull()
        ->and($stored->end_reason)->toBe(TaskClaim::END_DEAD)
        ->and($claim->released_at)->not->toBeNull()
        ->and($claim->end_reason)->toBe(TaskClaim::END_DEAD);
});

it('does not release on the stale path when a concurrent heartbeat already extended the stored lease', function (): void {
    $claim = releaseRaceClaim(expired: true);
    $extended = now()->addMinutes(30)->format('Y-m-d H:i:s');
    DB::table('task_claims')->where('id', $claim->id)->update(['expires_at' => $extended]);
    $before = releaseRaceStoredRow($claim);

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $after = releaseRaceStoredRow($claim);
    expect($reason)->toBeNull()
        ->and($after->released_at)->toBeNull()
        ->and($after->end_reason)->toBeNull()
        ->and($after->expires_at)->toBe($extended)
        ->and($after)->toEqual($before);
});

it('does not overwrite a release another process already made on the stale path', function (): void {
    $claim = releaseRaceClaim(expired: true);
    $releasedAt = now()->subSeconds(10)->format('Y-m-d H:i:s');
    DB::table('task_claims')->where('id', $claim->id)->update(['released_at' => $releasedAt, 'end_reason' => TaskClaim::END_RELEASED]);
    $before = releaseRaceStoredRow($claim);

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $after = releaseRaceStoredRow($claim);
    expect($reason)->toBeNull()
        ->and($after->released_at)->toBe($releasedAt)
        ->and($after->end_reason)->toBe(TaskClaim::END_RELEASED)
        ->and($after)->toEqual($before);
});

it('does not release on the dead path when a concurrent heartbeat changed the stored lease', function (): void {
    $claim = releaseRaceClaim();
    releaseRaceHolderDead();
    $extended = now()->addMinutes(60)->format('Y-m-d H:i:s');
    DB::table('task_claims')->where('id', $claim->id)->update(['expires_at' => $extended]);
    $before = releaseRaceStoredRow($claim);

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $after = releaseRaceStoredRow($claim);
    expect($reason)->toBeNull()
        ->and($after->released_at)->toBeNull()
        ->and($after->end_reason)->toBeNull()
        ->and($after->expires_at)->toBe($extended)
        ->and($after)->toEqual($before);
});

it('does not overwrite a release another process already made on the dead path', function (): void {
    $claim = releaseRaceClaim();
    releaseRaceHolderDead();
    $releasedAt = now()->subSeconds(10)->format('Y-m-d H:i:s');
    DB::table('task_claims')->where('id', $claim->id)->update(['released_at' => $releasedAt, 'end_reason' => TaskClaim::END_RELEASED]);
    $before = releaseRaceStoredRow($claim);

    $reason = app(ReleaseStaleOrDeadClaim::class)->handle($claim);

    $after = releaseRaceStoredRow($claim);
    expect($reason)->toBeNull()
        ->and($after->released_at)->toBe($releasedAt)
        ->and($after->end_reason)->toBe(TaskClaim::END_RELEASED)
        ->and($after)->toEqual($before);
});
