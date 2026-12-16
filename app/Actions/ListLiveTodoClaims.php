<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Issue;
use App\Models\TaskClaim;
use App\Support\TrustedAuthors;

class ListLiveTodoClaims
{
    public function __construct(
        private readonly DescribeTodoClaim $describe,
        private readonly TrustedAuthors $trusted,
    ) {}

    /** @return list<array<string, mixed>> */
    public function handle(): array
    {
        $claims = TaskClaim::query()
            ->whereNull('released_at')
            ->where('expires_at', '>', now())
            ->with(['agentSession', 'issue.parent.children'])
            ->get();

        $result = [];
        foreach ($claims as $claim) {
            $description = $this->describe->describe($claim);
            $issue = $claim->issue;
            if ($description['isCurrentlyAlive'] === false || ! $issue instanceof Issue || ! $issue->is_available) {
                continue;
            }

            $parent = $issue->parent;
            $siblings = $parent?->children
                ->filter(fn (Issue $sibling): bool => (bool) $sibling->is_available)
                ->map(fn (Issue $sibling): array => [
                    'id' => $sibling->id,
                    'title' => $this->trusted->title($sibling),
                    'state' => $sibling->state,
                ])->values()->all() ?? [];

            $result[] = [
                'issueId' => $issue->id,
                'title' => $this->trusted->title($issue),
                'state' => $issue->state,
                'parent' => $parent === null ? null : ['id' => $parent->id, 'title' => $this->trusted->title($parent)],
                'siblings' => $siblings,
                'agentName' => $description['agentName'],
                'isVerifiedLive' => $description['isVerifiedLive'],
                'isCurrentlyAlive' => $description['isCurrentlyAlive'],
                'recordedLiveness' => $description['recordedLiveness'],
                'displayAlive' => $description['displayAlive'],
                'expiresAt' => $description['expiresAt'],
            ];
        }

        return $result;
    }
}
