<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\TaskClaim;

class DescribeTodoClaim
{
    public function __construct(private readonly ResolveClaimLiveness $liveness) {}

    /** @return array<string, mixed>|null */
    public function handle(int $issueId): ?array
    {
        $claim = TaskClaim::query()->where('issue_id', $issueId)->whereNull('released_at')->with(['agentSession', 'issue'])->first();
        if (! $claim instanceof TaskClaim) {
            return null;
        }

        return $this->describe($claim);
    }

    /** @return array<string, mixed> */
    public function describe(TaskClaim $claim): array
    {
        $session = $claim->agentSession;
        $liveness = $this->liveness->handle($claim);

        return [
            'claimId' => $claim->id,
            'issueId' => $claim->issue_id,
            'temporary' => (bool) $claim->issue?->is_temporary,
            'agentName' => $session->agent_name,
            'host' => $session->host_identifier,
            'pid' => $session->pid,
            'processStartedAt' => $session->process_started_at?->toAtomString(),
            'isVerifiedLive' => $session->is_verified_live,
            'isCurrentlyAlive' => $liveness['isCurrentlyAlive'],
            'recordedLiveness' => $liveness['recordedLiveness'],
            'displayAlive' => $liveness['displayAlive'],
            'isExpired' => $claim->expires_at->isPast(),
            'lastSeenAt' => $session->last_seen_at->toAtomString(),
            'expiresAt' => $claim->expires_at->toAtomString(),
        ];
    }
}
