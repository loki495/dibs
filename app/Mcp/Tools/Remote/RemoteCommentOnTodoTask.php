<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\CreateTodoComment;
use App\Actions\DescribeWorkOrder;
use App\Exceptions\TodoRecordNotFoundException;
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

#[Description('Adds a comment to a task, plan or knowledge record: supporting discussion, evidence or a checkpoint, never the canonical document itself. Comments on rule records are refused. Pass idempotencyKey so a retried call returns the original comment instead of adding a second one.')]
class RemoteCommentOnTodoTask extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_comment';

    public function handle(Request $request, OAuthStore $store, CreateTodoComment $create): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        $arguments = $request->validate([
            'issueId' => ['required', 'integer', 'min:1'],
            'body' => ['required', 'string', 'max:65535'],
            'idempotencyKey' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $issue = Issue::query()->find($arguments['issueId']);
        if ($issue instanceof Issue && $issue->labels()->where('name', DescribeWorkOrder::RULE_LABEL)->where('is_available', true)->exists()) {
            return Response::error('Rule records cannot be commented on through the remote connector.');
        }
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }

        try {
            $comment = $create->handle(issueId: $arguments['issueId'], body: $arguments['body'], idempotencyKey: $arguments['idempotencyKey'] ?? null);
        } catch (TodoRecordNotFoundException|TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured(['id' => $comment->id, 'issueId' => $comment->issue_id, 'body' => $comment->body, 'revision' => $comment->revision]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issueId' => $schema->integer()->description('The local issue id to comment on.')->required(),
            'body' => $schema->string()->description('The comment text.')->required(),
            'idempotencyKey' => $schema->string()->nullable()->description('A caller-chosen key; retrying the same key returns the original comment instead of adding another.'),
        ];
    }
}
