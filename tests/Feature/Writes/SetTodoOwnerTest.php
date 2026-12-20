<?php

declare(strict_types=1);

use App\Actions\DescribeTodoIssue;
use App\Actions\GetIssueDetails;
use App\Actions\SetTodoOwner;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Models\ChangeLog;
use App\Models\GitHubPushQueueItem;
use App\Models\Issue;
use Illuminate\Support\Facades\Http;

it('sets a trimmed owner, records the change and queues no GitHub push', function (): void {
    Http::fake();
    $issue = Issue::factory()->create(['revision' => 4]);

    $updated = app(SetTodoOwner::class)->handle($issue, '  Andres  ');

    expect($updated->owner)->toBe('Andres')
        ->and($issue->refresh()->owner)->toBe('Andres')
        ->and($issue->revision)->toBe(4)
        ->and(app(DescribeTodoIssue::class)->handle($issue->id)['owner'])->toBe('Andres')
        ->and(ChangeLog::query()->where('action', 'SetTodoOwner')->sole()->changes)->toBe(['owner' => ['from' => null, 'to' => 'Andres']])
        ->and(GitHubPushQueueItem::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('clears the owner with null or blank text', function (?string $value): void {
    $issue = Issue::factory()->create(['owner' => 'Claude']);

    app(SetTodoOwner::class)->handle($issue, $value);

    expect($issue->refresh()->owner)->toBeNull()
        ->and(app(DescribeTodoIssue::class)->handle($issue->id)['owner'])->toBeNull()
        ->and(ChangeLog::query()->where('action', 'SetTodoOwner')->sole()->changes)->toBe(['owner' => ['from' => 'Claude', 'to' => null]]);
})->with(['null' => [null], 'blank' => ['   ']]);

it('records nothing when the owner is unchanged', function (): void {
    $issue = Issue::factory()->create(['owner' => 'Andres']);

    app(SetTodoOwner::class)->handle($issue, 'Andres');

    expect(ChangeLog::query()->where('action', 'SetTodoOwner')->exists())->toBeFalse();
});

it('refuses control characters, invalid UTF-8 and text over the length limit without changing anything', function (string $value): void {
    $issue = Issue::factory()->create(['owner' => 'Andres']);

    expect(fn () => app(SetTodoOwner::class)->handle($issue, $value))->toThrow(TodoValidationException::class);

    expect($issue->refresh()->owner)->toBe('Andres')
        ->and(ChangeLog::query()->where('action', 'SetTodoOwner')->exists())->toBeFalse();
})->with([
    'newline' => ["Andres\nClaude"],
    'escape' => ["Andres\e[31m"],
    'nul' => ["Andres\0"],
    'invalid utf-8' => ["Andr\xC3s"],
    'too long' => [str_repeat('a', SetTodoOwner::MAX_LENGTH + 1)],
]);

it('accepts text at the length limit, counted in characters', function (): void {
    $issue = Issue::factory()->create();
    $owner = str_repeat('é', SetTodoOwner::MAX_LENGTH);

    app(SetTodoOwner::class)->handle($issue, $owner);

    expect($issue->refresh()->owner)->toBe($owner);
});

it('refuses an unavailable issue', function (): void {
    $issue = Issue::factory()->create(['is_available' => false]);

    expect(fn () => app(SetTodoOwner::class)->handle($issue, 'Andres'))->toThrow(TodoRecordUnavailableException::class);
    expect($issue->refresh()->owner)->toBeNull();
});

it('shows the owner in the workspace detail', function (): void {
    $issue = Issue::factory()->create(['owner' => 'Andres']);

    expect(app(GetIssueDetails::class)->handle($issue->id)['owner'])->toBe('Andres');
});
