<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\ChangeRemoteTodoState;
use App\Actions\DescribeTodoIssue;
use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\RemoteWriteGate;
use App\Services\RemoteMcp\OAuthStore;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Tool;

#[Description('Reopens a closed durable task and records the required note as an ordinary comment. Reopening an already open task changes nothing. Temporary tasks and rule records are refused. Returns full issue detail.')]
class RemoteReopenTodoTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_reopen';

    public function handle(Request $request, OAuthStore $store, ChangeRemoteTodoState $change, DescribeTodoIssue $describe): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), ['issueId', 'note']) !== []) {
            return Response::error('Remote todo_reopen accepts only issueId and note.');
        }
        $arguments = $request->validate([
            'issueId' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:65535'],
        ]);
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }
        try {
            $issue = $change->reopen((int) $arguments['issueId'], $arguments['note']);

            return Response::structured($describe->handle($issue->id));
        } catch (TodoRecordNotFoundException|TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issueId' => $schema->integer()->required()->description('The local issue id.'),
            'note' => $schema->string()->required()->description('The reason for reopening, required, up to 65535 characters.'),
        ];
    }
}
