<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Models\Issue;
use App\Models\Label;
use App\Services\Activity\ActivityRecorder;
use App\Support\LabelName;
use Illuminate\Support\Facades\DB;

class ChangeRemoteTodoState
{
    public function __construct(
        private readonly CloseTodoIssue $close,
        private readonly ReopenTodoIssue $reopen,
        private readonly CreateTodoComment $comment,
        private readonly ActivityRecorder $recorder,
    ) {}

    public function close(int $issueId, string $note, string $reason = CloseTodoIssue::REASON_COMPLETED): Issue
    {
        return DB::transaction(function () use ($issueId, $note, $reason): Issue {
            $issue = $this->guard($issueId, $note);
            if ($issue->state === 'CLOSED') {
                return $issue;
            }
            $oldReason = $issue->state_reason;
            $this->close->handle($issue, $reason, trim($note));
            $this->recorder->change('CloseTodoIssue', $issue, 'Closed issue', [
                'state' => ['from' => 'OPEN', 'to' => 'CLOSED'],
                'state_reason' => ['from' => $oldReason, 'to' => $reason],
            ]);

            return $issue;
        }, 3);
    }

    public function reopen(int $issueId, string $note): Issue
    {
        return DB::transaction(function () use ($issueId, $note): Issue {
            $issue = $this->guard($issueId, $note);
            if ($issue->state === 'OPEN') {
                return $issue;
            }
            $oldReason = $issue->state_reason;
            $this->reopen->handle($issue);
            $this->comment->handle($issue->id, $note);
            $this->recorder->change('ReopenTodoIssue', $issue, 'Reopened issue', [
                'state' => ['from' => 'CLOSED', 'to' => 'OPEN'],
                'state_reason' => ['from' => $oldReason, 'to' => null],
            ]);

            return $issue;
        }, 3);
    }

    private function guard(int $issueId, string $note): Issue
    {
        $issue = Issue::query()->find($issueId);
        if (! $issue instanceof Issue) {
            throw new TodoRecordNotFoundException("No Todo issue with local id [{$issueId}].");
        }
        if (! $issue->is_available) {
            throw new TodoRecordUnavailableException('The selected issue is no longer available.');
        }
        if ($issue->is_temporary) {
            throw new TodoValidationException('Temporary tasks cannot be closed or reopened through the remote connector.');
        }
        if (array_any($issue->labels()->get()->all(), fn (Label $label): bool => LabelName::normalize($label->name) === DescribeWorkOrder::RULE_LABEL)) {
            throw new TodoValidationException('Rule records cannot be closed or reopened through the remote connector.');
        }
        if (trim($note) === '') {
            throw new TodoValidationException('A note is required.');
        }

        return $issue;
    }
}
