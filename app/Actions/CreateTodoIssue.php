<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\TodoValidationException;
use App\Models\GitHubProject;
use App\Models\Issue;
use App\Models\Label;
use App\Models\ProjectFieldOption;
use App\Models\ProjectItem;
use App\Services\Activity\ActivityRecorder;
use App\Support\ChildLimit;
use App\Support\PlanStepWarnings;
use App\Support\WriteWarnings;
use Illuminate\Support\Facades\DB;

class CreateTodoIssue
{
    public function __construct(
        private readonly ResolveIdempotentWrite $idempotent,
        private readonly ResolveGroupOption $resolveGroup,
        private readonly ResolveLabels $resolveLabels,
        private readonly ActivityRecorder $recorder,
        private readonly ResolveActiveRepository $activeRepository,
        private readonly SyncIssueLinks $syncLinks,
        private readonly SyncStepFields $syncStep,
        private readonly ChildLimit $childLimit,
        private readonly WriteWarnings $warnings,
        private readonly PlanStepWarnings $planWarnings,
    ) {}

    /**
     * @param  list<int>  $labelIds
     * @param  list<string>  $newLabelNames
     * @param  list<array{issueId: int, commentId?: ?int}>  $addLinks
     * @param  array<string, ?string>  $step  step fields (see SyncStepFields)
     * @param  list<int>|null  $blockedBy  sibling steps this one waits on; needs a parent
     * @param  list<int>|null  $allowedParentIds  batch-start parent snapshot; null for ordinary creation
     */
    public function handle(
        string $title,
        ?string $body = null,
        ?int $area = null,
        ?int $parentId = null,
        ?int $groupId = null,
        ?int $priorityId = null,
        array $labelIds = [],
        ?string $newGroupName = null,
        array $newLabelNames = [],
        ?string $idempotencyKey = null,
        array $addLinks = [],
        array $step = [],
        ?array $blockedBy = null,
        ?array $allowedParentIds = null,
        bool $temporary = false,
    ): Issue {
        $create = function () use ($title, $body, $area, $parentId, $groupId, $priorityId, $labelIds, $newGroupName, $newLabelNames, $addLinks, $step, $blockedBy, $allowedParentIds, $temporary): Issue {
            if ($parentId !== null && $allowedParentIds !== null && ! in_array($parentId, $allowedParentIds, true)) {
                throw new TodoValidationException('The selected parent must already exist before this batch starts.');
            }
            $parent = $parentId !== null && $parentId > 0 ? Issue::query()->where('is_available', true)->find($parentId) : null;
            if ($parentId !== null && $parentId > 0 && ! $parent instanceof Issue) {
                throw new TodoValidationException('The selected parent is no longer available. Refresh and try again.');
            }
            if ($parent instanceof Issue && $parent->is_temporary && ! $temporary) {
                throw new TodoValidationException('A temporary task can only have temporary children.');
            }
            if ($parent instanceof Issue) {
                $memberships = $parent->projectItems()->where('is_available', true)->whereNull('archived_at')
                    ->whereHas('project', fn ($query) => $query->where('is_available', true))
                    ->with('groupOption.field')->get();
                if ($area === null || $area === 0) {
                    if ($memberships->count() > 1) {
                        throw new TodoValidationException('The parent belongs to several areas. Choose an area explicitly.');
                    }
                    $area = $memberships->first()?->project_id;
                }
                $parentGroup = $memberships->firstWhere('project_id', $area)?->groupOption;
                if (($groupId === null || $groupId === 0) && ($newGroupName === null || trim($newGroupName) === '')
                    && $parentGroup instanceof ProjectFieldOption && $parentGroup->field->is_available
                    && $parentGroup->field->semantic_key === 'group' && $parentGroup->field->project_id === $area) {
                    $groupId = $parentGroup->id;
                }
            }
            if ($newGroupName !== null && trim($newGroupName) !== '' && ($area === null || $area === 0)) {
                throw new TodoValidationException('Choose an area before creating a Group.');
            }
            $project = $area !== null && $area > 0 ? GitHubProject::query()->where('is_available', true)->find($area) : null;
            if ($area !== null && $area > 0 && ! $project instanceof GitHubProject) {
                throw new TodoValidationException('The selected area is no longer available. Refresh and try again.');
            }
            $group = $groupId !== null && $groupId > 0 ? ProjectFieldOption::query()->with('field')->find($groupId) : null;
            if ($groupId !== null && $groupId > 0 && (! $group instanceof ProjectFieldOption || ! $project instanceof GitHubProject || $group->field->project_id !== $project->id)) {
                throw new TodoValidationException('The selected Group is no longer available in this area. Refresh and try again.');
            }
            $priority = $priorityId !== null && $priorityId > 0 ? ProjectFieldOption::query()->with('field')->find($priorityId) : null;
            if ($priorityId !== null && $priorityId > 0 && (! $priority instanceof ProjectFieldOption || ! $project instanceof GitHubProject || $priority->field->semantic_key !== 'priority' || $priority->field->project_id !== $project->id)) {
                throw new TodoValidationException('The selected Priority is no longer available in this area. Refresh and try again.');
            }
            $labels = Label::query()->where('is_available', true)->whereIn('id', $labelIds)->get();
            if ($labels->count() !== count($labelIds) || ($parent instanceof Issue && $labels->contains(fn (Label $label): bool => $label->repository_id !== $parent->repository_id))) {
                throw new TodoValidationException('One or more selected labels are no longer available. Refresh and try again.');
            }
            $repository = $this->activeRepository->handle();
            $limitWarning = $parent instanceof Issue && ! $temporary ? $this->childLimit->check($parent) : null;

            // attempts: 3 — same transient "database is locked" race against the scheduler's
            // push-queue drain as CompleteTodoTask; see that Action for the observed incident.
            $issue = DB::transaction(function () use ($title, $body, $project, $priority, $labels, $parent, $repository, $group, $newGroupName, $newLabelNames, $addLinks, $step, $blockedBy, $temporary): Issue {
                if ($newGroupName !== null && trim($newGroupName) !== '') {
                    $group = $this->resolveGroup->handle($project, $newGroupName, ! $temporary);
                }
                $labels = $this->resolveLabels->handle($repository, $labels, $newLabelNames, ! $temporary);
                $issue = Issue::create([
                    'repository_id' => $repository->id,
                    'is_temporary' => $temporary,
                    'github_node_id' => null,
                    'github_number' => null,
                    'title' => trim($title),
                    'body' => $body === null || $body === '' ? null : $body,
                    'state' => 'OPEN',
                    'revision' => 1,
                    'sibling_position' => 0,
                    'is_available' => true,
                    'last_seen_at' => now(),
                ]);
                $created = $this->recorder->diffModel($issue, ['title', 'body', 'state']);
                app(EnqueueGitHubPush::class)->handle('create_issue', 'issue', $issue->id, ['title' => $issue->title, 'body' => $issue->body], 'issue:create:'.$issue->id);
                if ($project instanceof GitHubProject) {
                    $item = ProjectItem::create([
                        'project_id' => $project->id,
                        'issue_id' => $issue->id,
                        'github_node_id' => null,
                        'content_type' => 'ISSUE',
                        'is_available' => true,
                        'group_option_id' => $group?->id,
                        'priority_option_id' => $priority?->id,
                        'last_seen_at' => now(),
                    ]);
                    app(EnqueueGitHubPush::class)->handle('add_project_membership', 'project_item', $item->id, [], 'project_item:create:'.$item->id);
                    if ($group instanceof ProjectFieldOption) {
                        app(EnqueueGitHubPush::class)->handle('set_project_item_group', 'project_item', $item->id, ['group_option_id' => $group->id], 'project_item:group:'.$item->id);
                    }
                    if ($priority instanceof ProjectFieldOption) {
                        app(EnqueueGitHubPush::class)->handle('set_project_item_priority', 'project_item', $item->id, ['priority_option_id' => $priority->id], 'project_item:priority:'.$item->id);
                    }
                }
                if ($labels->isNotEmpty()) {
                    $issue->labels()->syncWithoutDetaching($labels->pluck('id'));
                    app(EnqueueGitHubPush::class)->handle('add_issue_labels', 'issue', $issue->id, ['label_ids' => $labels->pluck('id')->all()], 'issue:labels:'.$issue->id);
                }
                if ($parent instanceof Issue) {
                    $siblingPosition = (int) Issue::query()->where('parent_issue_id', $parent->id)->max('sibling_position') + 1;
                    $issue->update(['parent_issue_id' => $parent->id, 'sibling_position' => $siblingPosition]);
                    app(EnqueueGitHubPush::class)->handle('set_issue_parent', 'issue', $issue->id, ['parent_issue_id' => $parent->id], 'issue:parent:'.$issue->id);
                }

                $this->syncLinks->handle($issue, $addLinks, []);
                $this->syncStep->handle($issue, $step, $blockedBy);

                $assigned = array_filter([
                    'area' => $project?->title,
                    'group' => $group?->name,
                    'priority' => $priority?->name,
                    'labels' => $labels->isEmpty() ? null : $labels->pluck('name')->sort()->values()->all(),
                    'parent' => $parent instanceof Issue ? $this->recorder->issueRef($parent->id) : null,
                ], fn (mixed $value): bool => $value !== null);
                $this->recorder->change('CreateTodoIssue', $issue, 'Created issue', $created + array_map(fn (mixed $to): array => ['from' => null, 'to' => $to], $assigned));

                return $issue;
            }, 3);
            if ($limitWarning !== null) {
                $this->warnings->add($limitWarning, $this->childLimit->key($parent));
            }
            $this->planWarnings->child($issue);

            return $issue;
        };

        if ($idempotencyKey === null || $idempotencyKey === '') {
            return $create();
        }

        return $this->idempotent->handle(
            $idempotencyKey,
            'issue',
            fn (int $id) => Issue::find($id),
            $create,
        );
    }
}
