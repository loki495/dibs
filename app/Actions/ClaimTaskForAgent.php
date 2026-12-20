<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\AgentSession;
use App\Models\Issue;
use App\Models\TaskClaim;
use App\Services\Process\LinuxProcessLiveness;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hardened claim acquisition. Binds a claim to the caller's own (pid, process start time) rather
 * than trusting a self-reported session string: the server reads /proc itself to confirm the pid
 * is real right now, then re-checks that same fact before ever treating an existing claim as
 * abandoned. A capability token (returned once, in plaintext, only here) is required to release or
 * renew the claim later — see AuthorizeAgentClaim.
 */
class ClaimTaskForAgent
{
    public function __construct(private readonly LinuxProcessLiveness $liveness, private readonly FindClaimPathOverlaps $overlaps, private readonly ReleaseStaleOrDeadClaim $releaseStaleOrDead) {}

    /**
     * @param  list<string>  $paths  absolute files/directories the work will touch; only reported against other live claims, never a lock
     * @return array{claim: TaskClaim, capability_token: string, is_verified_live: bool, overlaps: list<array{issueId: int, agentName: string, paths: list<string>}>}
     */
    public function handle(Issue $issue, string $agentName, int $pid, int $minutes = 30, array $paths = []): array
    {
        $agentName = trim($agentName);
        if (! $issue->is_available || $agentName === '' || $pid < 1 || $minutes < 1 || $minutes > 480) {
            throw new DomainException('A current task, agent name, a real process ID, and a claim length from 1 to 480 minutes are required.');
        }

        $paths = $this->overlaps->normalize($paths);

        // attempts: 3 — same transient "database is locked" race against the scheduler's
        // push-queue drain as CompleteTodoTask; see that Action for the observed incident.
        return DB::transaction(function () use ($issue, $agentName, $pid, $minutes, $paths): array {
            $existing = TaskClaim::query()->where('issue_id', $issue->id)->whereNull('released_at')->with('agentSession')->first();
            if ($existing instanceof TaskClaim) {
                $this->releaseStaleOrDead->handle($existing);
            }

            $active = TaskClaim::query()->where('issue_id', $issue->id)->whereNull('released_at')->exists();
            if ($active) {
                throw new DomainException('This task is currently claimed by another agent session.');
            }

            $startedAt = $this->liveness->startedAt($pid);
            $isVerifiedLive = $startedAt instanceof Carbon;
            $token = Str::random(40);
            $expiresAt = now()->addMinutes($minutes);

            $session = AgentSession::query()->create([
                'agent_name' => $agentName,
                'session_key' => (string) Str::uuid(),
                'host_identifier' => gethostname() ?: null,
                'pid' => $pid,
                'process_started_at' => $startedAt,
                'capability_token_hash' => hash('sha256', $token),
                'is_verified_live' => $isVerifiedLive,
                'last_seen_at' => now(),
                'expires_at' => $expiresAt,
            ]);

            $overlaps = $this->overlaps->handle($paths, $issue->id);
            $claim = TaskClaim::query()->create([
                'issue_id' => $issue->id, 'agent_session_id' => $session->id, 'expires_at' => $expiresAt, 'paths' => $paths === [] ? null : $paths,
            ]);

            return ['claim' => $claim, 'capability_token' => $token, 'is_verified_live' => $isVerifiedLive, 'overlaps' => $overlaps];
        }, 3);
    }
}
