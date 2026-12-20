<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Models\Issue;
use App\Services\Activity\ActivityRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Sets or clears an issue's free-text owner: who is responsible for it, separate from a claim, which binds to a
 * host process. Local only; never pushed to the GitHub mirror and not a revision of the canonical document.
 */
class SetTodoOwner
{
    public const int MAX_LENGTH = 100;

    public function __construct(private readonly ActivityRecorder $recorder) {}

    /** Null or blank text clears the owner. */
    public function handle(Issue $issue, ?string $owner): Issue
    {
        if (! $issue->is_available) {
            throw new TodoRecordUnavailableException("Issue #{$issue->github_number} (local id {$issue->id}) is no longer available; it was removed or lost GitHub access.");
        }

        // Only spaces are trimmed: trim()'s default set would silently drop NUL and other control characters.
        $owner = $owner === null || trim($owner, ' ') === '' ? null : $owner;
        if ($owner !== null) {
            if (preg_match('/\p{Cc}/u', $owner) !== 0) {
                throw new TodoValidationException('The owner must be valid UTF-8 text without control characters.');
            }
            $owner = trim($owner, ' ');
            if (mb_strlen($owner) > self::MAX_LENGTH) {
                throw new TodoValidationException('The owner may be at most '.self::MAX_LENGTH.' characters.');
            }
        }

        $previous = $issue->owner;
        if ($previous === $owner) {
            return $issue;
        }

        return DB::transaction(function () use ($issue, $owner, $previous): Issue {
            $issue->update(['owner' => $owner]);
            $this->recorder->change('SetTodoOwner', $issue, $owner === null ? 'Cleared owner' : 'Set owner', ['owner' => ['from' => $previous, 'to' => $owner]]);

            return $issue;
        });
    }
}
