<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\SetTodoOwner;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\RemoteWriteGate;
use App\Models\Issue;
use App\Services\RemoteMcp\OAuthStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Tool;

#[Description('Sets or clears the free-text owner of a task, plan or knowledge record: who is responsible for it. This is not a claim and does not stop anyone working on it. Null or blank clears it; at most 100 characters, no control characters. Shown as `owner` in todo_show.')]
class SetTodoOwnerTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_set_owner';

    public function handle(Request $request, OAuthStore $store, SetTodoOwner $setOwner): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        $arguments = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'owner' => ['present', 'nullable', 'string', 'max:1000'],
        ]);

        $issue = Issue::query()->find($arguments['id']);
        if (! $issue instanceof Issue) {
            return Response::error("No Todo issue with local id [{$arguments['id']}].");
        }
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }

        try {
            $issue = $setOwner->handle($issue, $arguments['owner']);
        } catch (TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured(['id' => $issue->id, 'owner' => $issue->owner]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The local issue id.')->required(),
            'owner' => $schema->string()->nullable()->description('The new owner, or null or blank to clear it.')->required(),
        ];
    }
}
