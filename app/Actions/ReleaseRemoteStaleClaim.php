<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Models\Issue;
use App\Models\Label;
use App\Models\TaskClaim;
use App\Services\Activity\ActivityRecorder;
use App\Support\LabelName;
use Illuminate\Support\Facades\DB;

class ReleaseRemoteStaleClaim
{
    public function __construct(
        private readonly ReleaseStaleOrDeadClaim $release,
        private readonly CreateTodoComment $comment,
        private readonly ActivityRecorder $recorder,
    ) {}

    public function handle(int $issueId, string $note): TaskClaim
    {
        return DB::transaction(function () use ($issueId, $note): TaskClaim {
            $issue = Issue::query()->find($issueId);
            if (! $issue instanceof Issue) {
                throw new TodoRecordNotFoundException("No Todo issue with local id [{$issueId}].");
            }
            if (! $issue->is_available) {
                throw new TodoRecordUnavailableException('The selected issue is no longer available.');
            }
            if ($issue->is_temporary) {
                throw new TodoValidationException('Claims on temporary tasks cannot be released through the remote connector.');
            }
            if (array_any($issue->labels()->get()->all(), fn (Label $label): bool => LabelName::normalize($label->name) === DescribeWorkOrder::RULE_LABEL)) {
                throw new TodoValidationException('Claims on rule records cannot be released through the remote connector.');
            }
            if (trim($note) === '') {
                throw new TodoValidationException('A note is required.');
            }
            $claim = TaskClaim::query()->where('issue_id', $issue->id)->whereNull('released_at')->with('agentSession')->first();
            if (! $claim instanceof TaskClaim) {
                throw new TodoValidationException('This task has no claim to release.');
            }
            $agentName = $claim->agentSession->agent_name;
            $endReason = $this->release->handle($claim);
            if ($endReason === null) {
                throw new TodoValidationException('This claim cannot be released remotely: its lease has not expired and its holder is not verified dead.');
            }
            $this->comment->handle($issue->id, $note);
            $this->recorder->change('ReleaseRemoteStaleClaim', $issue, 'Released stale claim', [
                'claim' => ['from' => "claim {$claim->id} held by {$agentName}", 'to' => $endReason],
            ]);

            return $claim->refresh();
        }, 3);
    }
}
