<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\TaskClaim;
use App\Services\Process\LinuxProcessLiveness;

class ReleaseStaleOrDeadClaim
{
    public function __construct(private readonly LinuxProcessLiveness $liveness) {}

    /**
     * Auto-releases an existing claim if its lease already expired, or — the actual
     * hardening — if its session claimed verified liveness but that exact (pid, start time) no longer
     * exists (the process died and its PID may since have been reused for something unrelated).
     * A claim whose liveness was never verifiable in the first place (weaker-assurance mode) is left
     * alone here; only an explicit lease expiry or a confirmed-dead verified process force a takeover.
     *
     * @return string|null the end reason when the claim was released, null when it was left alone
     */
    public function handle(TaskClaim $active): ?string
    {
        if ($active->expires_at->isPast()) {
            $active->update(['released_at' => now(), 'end_reason' => TaskClaim::END_STALE]);

            return TaskClaim::END_STALE;
        }
        $session = $active->agentSession;
        if ($session->is_verified_live && $session->pid !== null && $session->process_started_at !== null
            && $this->liveness->currentlyAlive($session->pid, $session->process_started_at) === false) {
            $active->update(['released_at' => now(), 'end_reason' => TaskClaim::END_DEAD]);

            return TaskClaim::END_DEAD;
        }

        return null;
    }
}
