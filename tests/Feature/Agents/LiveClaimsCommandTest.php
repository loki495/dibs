<?php

declare(strict_types=1);

use App\Actions\ClaimTaskForAgent;
use App\Models\Issue;
use App\Models\TaskClaim;
use Illuminate\Support\Facades\Artisan;

describe('batched live claims command', function (): void {
    it('returns live claims with task, parent and siblings while excluding inactive claims and secrets', function (): void {
        $parent = Issue::factory()->create(['title' => 'The plan']);
        $task = Issue::factory()->create(['parent_issue_id' => $parent->id, 'title' => 'The task']);
        $sibling = Issue::factory()->create(['parent_issue_id' => $parent->id, 'title' => 'Other step', 'state' => 'CLOSED']);
        $live = app(ClaimTaskForAgent::class)->handle($task, 'codex:session-123', getmypid(), 30);
        $expired = app(ClaimTaskForAgent::class)->handle(Issue::factory()->create(), 'expired', getmypid(), 30);
        $expired['claim']->update(['expires_at' => now()->subMinute()]);
        $released = app(ClaimTaskForAgent::class)->handle(Issue::factory()->create(), 'released', getmypid(), 30);
        $released['claim']->update(['released_at' => now()]);
        $dead = app(ClaimTaskForAgent::class)->handle(Issue::factory()->create(), 'dead', getmypid(), 30);
        $dead['claim']->agentSession->update(['process_started_at' => now()->subDays(30)]);
        $before = TaskClaim::query()->orderBy('id')->get()->toArray();

        expect(Artisan::call('todo:agent:live-claims'))->toBe(0);
        $output = Artisan::output();
        $rows = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['issueId'])->toBe($task->id)
            ->and($rows[0]['title'])->toBe('The task')
            ->and($rows[0]['state'])->toBe('OPEN')
            ->and($rows[0]['parent'])->toMatchArray(['id' => $parent->id, 'title' => 'The plan'])
            ->and(collect($rows[0]['siblings'])->keyBy('id')->all())->toMatchArray([
                $task->id => ['id' => $task->id, 'title' => 'The task', 'state' => 'OPEN'],
                $sibling->id => ['id' => $sibling->id, 'title' => 'Other step', 'state' => 'CLOSED'],
            ])
            ->and($rows[0]['agentName'])->toBe('codex:session-123')
            ->and($rows[0]['isCurrentlyAlive'])->toBeTrue()
            ->and($rows[0]['expiresAt'])->not->toBeEmpty()
            ->and($output)->not->toContain($live['capability_token'])
            ->and(strtolower($output))->not->toContain('capabilitytoken')
            ->and(TaskClaim::query()->orderBy('id')->get()->toArray())->toBe($before);
    });

    it('withholds untrusted task, parent and sibling titles', function (): void {
        $parent = Issue::factory()->create(['title' => 'private parent', 'author_login' => 'untrusted-person']);
        $task = Issue::factory()->create(['parent_issue_id' => $parent->id, 'title' => 'private task', 'author_login' => 'untrusted-person']);
        Issue::factory()->create(['parent_issue_id' => $parent->id, 'title' => 'private sibling', 'author_login' => 'untrusted-person']);
        app(ClaimTaskForAgent::class)->handle($task, 'codex', getmypid(), 30);

        expect(Artisan::call('todo:agent:live-claims'))->toBe(0);
        $output = Artisan::output();
        $rows = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($output)->not->toContain('private parent', 'private task', 'private sibling')
            ->and($rows[0]['title'])->toContain('withheld')
            ->and($rows[0]['parent']['title'])->toContain('withheld');
        foreach ($rows[0]['siblings'] as $sibling) {
            expect($sibling['title'])->toContain('withheld');
        }
    });

    it('returns an empty JSON array when no claims are live', function (): void {
        expect(Artisan::call('todo:agent:live-claims'))->toBe(0)
            ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->toBe([]);
    });
});
