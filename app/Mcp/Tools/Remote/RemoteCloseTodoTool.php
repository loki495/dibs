<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\ChangeRemoteTodoState;
use App\Actions\CloseTodoIssue;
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

#[Description('Closes a durable task with a required closing note and an optional reason (COMPLETED or NOT_PLANNED, default COMPLETED). Closing an already closed task changes nothing. Temporary tasks and rule records are refused. Returns full issue detail.')]
class RemoteCloseTodoTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_close';

    public function handle(Request $request, OAuthStore $store, ChangeRemoteTodoState $change, DescribeTodoIssue $describe): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), ['issueId', 'note', 'reason']) !== []) {
            return Response::error('Remote todo_close accepts only issueId, note and reason.');
        }
        $arguments = $request->validate([
            'issueId' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:65535'],
            'reason' => ['sometimes', 'filled', 'string', 'in:COMPLETED,NOT_PLANNED'],
        ]);
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }
        try {
            $issue = $change->close((int) $arguments['issueId'], $arguments['note'], $arguments['reason'] ?? CloseTodoIssue::REASON_COMPLETED);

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
            'note' => $schema->string()->required()->description('The closing note, required, up to 65535 characters.'),
            'reason' => $schema->string()->enum(['COMPLETED', 'NOT_PLANNED'])->description('Why it closed; defaults to COMPLETED.'),
        ];
    }
}
