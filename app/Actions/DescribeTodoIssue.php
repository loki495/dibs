<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Models\GitHubProject;
use App\Models\Issue;
use App\Support\IssueSummary;
use App\Support\StepTemplate;
use App\Support\TrustedAuthors;

class DescribeTodoIssue
{
    public function __construct(private readonly TrustedAuthors $trust, private readonly DescribeIssueLinks $links) {}

    public const MAX_COMMENTS_PER_PAGE = 50;

    public const DEFAULT_COMMENTS_PER_PAGE = 20;

    /** @return array<string, mixed> */
    public function handle(int $id, bool $withComments = false, int $commentsPage = 1, int $commentsPerPage = self::DEFAULT_COMMENTS_PER_PAGE, ?int $maxBodyLength = null): array
    {
        $issue = Issue::query()->withCount(['children' => fn ($query) => $query->where('is_available', true)])
            ->with([
                'labels' => fn ($query) => $query->where('is_available', true),
                'projectItems' => fn ($query) => $query->where('is_available', true)
                    ->whereHas('project', fn ($project) => $project->where('is_available', true)),
                'projectItems.project', 'projectItems.groupOption', 'projectItems.priorityOption', 'projectItems.statusOption',
                'parent' => fn ($query) => $query->withCount(['children' => fn ($children) => $children->where('is_available', true)])->with(['labels' => fn ($labels) => $labels->where('is_available', true), 'projectItems' => fn ($items) => $items->where('is_available', true), 'projectItems.project', 'projectItems.groupOption', 'projectItems.priorityOption']),
                'children' => fn ($query) => $query->where('is_available', true)
                    ->withCount(['children as children_count' => fn ($grandchildren) => $grandchildren->where('is_available', true)])
                    ->with(['labels' => fn ($labels) => $labels->where('is_available', true), 'projectItems' => fn ($items) => $items->where('is_available', true), 'projectItems.project', 'projectItems.groupOption', 'projectItems.priorityOption']),
            ])->find($id);

        if (! $issue instanceof Issue) {
            throw new TodoRecordNotFoundException("No Todo issue with local id [{$id}].");
        }
        if (! $issue->is_available) {
            throw new TodoRecordUnavailableException("Issue #{$issue->github_number} (local id {$id}) is no longer available; it was removed or lost GitHub access.");
        }

        $body = $this->trust->allows($issue->author_login) ? $issue->body : null;
        $step = $this->step($issue, $body);
        $bodyTruncated = $maxBodyLength !== null && $body !== null && mb_strlen($body) > $maxBodyLength;
        if ($bodyTruncated) {
            $body = mb_substr($body, 0, $maxBodyLength).'…';
        }

        $result = [
            ...IssueSummary::from($issue, $this->trust),
            'body' => $body,
            'bodyTruncated' => $bodyTruncated,
            'owner' => $issue->owner,
            'parent' => $issue->parent instanceof Issue ? IssueSummary::from($issue->parent, $this->trust) : null,
            'children' => $issue->children->map(fn (Issue $child): array => IssueSummary::from($child, $this->trust))->all(),
            'memberships' => $issue->projectItems->map(fn ($item): array => [
                'area' => $item->project instanceof GitHubProject ? ['id' => $item->project->id, 'title' => $item->project->title] : null,
                'group' => $item->groupOption?->name,
                'priority' => $item->priorityOption?->name,
                'status' => $item->statusOption?->name,
                'planned' => $item->planned_on?->toDateString(),
                'due' => $item->due_on?->toDateString(),
            ])->all(),
            'links' => $this->links->outgoing($issue),
            'linkedBy' => $this->links->incoming($issue),
            'closing' => $this->closing($issue),
        ];

        if ($step !== null) {
            $result['step'] = $step;
        }

        if ($issue->children->isNotEmpty()) {
            $result['stepLint'] = $this->stepLint($issue);
        }

        if ($withComments) {
            $commentsPerPage = max(1, min($commentsPerPage, self::MAX_COMMENTS_PER_PAGE));
            $paginator = $issue->comments()->where('is_available', true)->orderBy('remote_created_at')->orderBy('id')
                ->paginate($commentsPerPage, ['*'], 'page', max(1, $commentsPage));
            $result['comments'] = [
                'items' => $paginator->getCollection()->map(fn ($comment): array => [
                    'id' => $comment->id, 'author' => $comment->author_login,
                    'body' => $this->trust->allows($comment->author_login) ? $comment->body : TrustedAuthors::withheld($comment->author_login),
                    'withheld' => ! $this->trust->allows($comment->author_login),
                    'createdAt' => $comment->remote_created_at?->toIso8601String(), 'revision' => $comment->revision,
                ])->all(),
                'page' => $paginator->currentPage(), 'perPage' => $paginator->perPage(),
                'total' => $paginator->total(), 'lastPage' => $paginator->lastPage(),
            ];
        }

        return $result;
    }

    /**
     * The most recent close, if the issue is currently closed: its reason, the note and references
     * from that close's closing comment (if a note was given), and when it closed. Reopening and
     * closing an issue again leaves its earlier closing comments in history but reports only the
     * latest one here, alongside the current `state_reason`.
     *
     * @return array{reason: ?string, note: ?string, references: ?list<string>, result: ?array<string, mixed>, closedAt: string}|null
     */
    private function closing(Issue $issue): ?array
    {
        if ($issue->state !== 'CLOSED') {
            return null;
        }

        $note = $issue->comments()->where('is_available', true)->closing()->latest('id')->first();

        return [
            'reason' => $issue->state_reason,
            'note' => $note !== null && $this->trust->allows($note->author_login) ? $note->body : null,
            'references' => $note?->references,
            'result' => $note?->result,
            'closedAt' => ($issue->closed_at ?? ($note !== null ? $note->created_at : $issue->updated_at))->toIso8601String(),
        ];
    }

    /**
     * A step's Done-when, Evidence and Files likely (field, else body line) and its blockers, or null when none is set.
     *
     * @return array{doneWhen: ?string, evidence: ?string, filesLikely: ?string, blockedBy: list<array{id: int, title: string, state: string}>}|null
     */
    private function step(Issue $issue, ?string $body): ?array
    {
        $values = StepTemplate::values($issue, $body);
        $blockedBy = $issue->blockedBy()->where('is_available', true)->get()
            ->map(fn (Issue $blocker): array => ['id' => $blocker->id, 'title' => $this->trust->title($blocker), 'state' => $blocker->state])->all();
        $step = ['doneWhen' => $values['doneWhen'], 'evidence' => $values['evidence'], 'filesLikely' => $values['filesLikely'], 'model' => $issue->step_model, 'effort' => $issue->step_effort, 'blockedBy' => $blockedBy];

        return $blockedBy === [] && $values['doneWhen'] === null && $values['evidence'] === null && $values['filesLikely'] === null && $issue->step_model === null && $issue->step_effort === null ? null : $step;
    }

    /**
     * Open leaf children whose body lacks a required step section (see StepTemplate).
     *
     * @return list<array{id: int, title: string, missing: list<string>}>
     */
    private function stepLint(Issue $plan): array
    {
        return $plan->children
            ->filter(fn (Issue $child): bool => $child->state === 'OPEN' && $child->children_count === 0 && $this->trust->allows($child->author_login))
            ->map(fn (Issue $child): array => ['id' => $child->id, 'title' => $child->title, 'missing' => StepTemplate::missing($child->body, $child)])
            ->filter(fn (array $row): bool => $row['missing'] !== [])
            ->values()
            ->all();
    }
}
