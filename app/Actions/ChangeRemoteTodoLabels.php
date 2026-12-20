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

class ChangeRemoteTodoLabels
{
    public function __construct(private readonly EnqueueGitHubPush $enqueue, private readonly ActivityRecorder $recorder) {}

    /**
     * @param  list<int>  $addLabelIds
     * @param  list<int>  $removeLabelIds
     */
    public function handle(int $issueId, array $addLabelIds = [], array $removeLabelIds = []): Issue
    {
        if (array_any([...$addLabelIds, ...$removeLabelIds], fn (int $id): bool => $id < 1)) {
            throw new TodoValidationException('Label ids must be positive integers.');
        }
        $addLabelIds = array_values(array_unique($addLabelIds));
        $removeLabelIds = array_values(array_unique($removeLabelIds));
        if ($addLabelIds === [] && $removeLabelIds === []) {
            throw new TodoValidationException('Provide at least one label to add or remove.');
        }
        if (array_intersect($addLabelIds, $removeLabelIds) !== []) {
            throw new TodoValidationException('A label cannot be both added and removed.');
        }

        return DB::transaction(function () use ($issueId, $addLabelIds, $removeLabelIds): Issue {
            $issue = Issue::query()->find($issueId);
            if (! $issue instanceof Issue) {
                throw new TodoRecordNotFoundException("No Todo issue with local id [{$issueId}].");
            }
            if (! $issue->is_available) {
                throw new TodoRecordUnavailableException('The selected issue is no longer available.');
            }
            if ($issue->is_temporary) {
                throw new TodoValidationException('Temporary task labels cannot be changed through the remote connector.');
            }
            $current = $issue->labels()->get();
            $isRule = fn (Label $label): bool => LabelName::normalize($label->name) === DescribeWorkOrder::RULE_LABEL;
            if (array_any($current->all(), $isRule)) {
                throw new TodoValidationException('Rule record labels cannot be changed through the remote connector.');
            }
            $requestedIds = [...$addLabelIds, ...$removeLabelIds];
            $requested = Label::query()->where('repository_id', $issue->repository_id)->where('is_available', true)->whereIn('id', $requestedIds)->get();
            if ($requested->count() !== count($requestedIds)) {
                throw new TodoValidationException('Every label must exist and be available in the issue repository.');
            }
            if (array_any($requested->all(), $isRule)) {
                throw new TodoValidationException('Rule labels cannot be changed through the remote connector.');
            }
            $currentIds = $current->pluck('id')->all();
            $added = array_values(array_diff($addLabelIds, $currentIds));
            $removed = array_values(array_intersect($removeLabelIds, $currentIds));
            if ($added === [] && $removed === []) {
                return $issue;
            }
            $kept = $current->reject(fn (Label $label): bool => in_array($label->id, $removed, true));
            $result = $kept->concat($requested->whereIn('id', $added));
            $issue->labels()->detach($removed);
            $issue->labels()->syncWithoutDetaching($added);
            $issue->update(['revision' => $issue->revision + 1]);
            $this->enqueue->handle('set_issue_labels', 'issue', $issue->id, ['add_label_ids' => $added, 'remove_label_ids' => $removed], 'issue:labels:'.$issue->id.':revision:'.$issue->revision);
            $this->recorder->change('ChangeRemoteTodoLabels', $issue, 'Changed labels', ['labels' => [
                'from' => $current->pluck('name')->sort()->values()->all(),
                'to' => $result->pluck('name')->sort()->values()->all(),
            ]]);

            return $issue;
        }, 3);
    }
}
