<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\ChangeRemoteTodoLabels;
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

#[Description('Adds and removes existing label ids atomically, preserving unrelated labels. Requires a nonempty delta with no label in both lists. Labels must be available in the issue repository. Temporary tasks, rule records and rule labels are refused. Returns full issue detail.')]
class RemoteUpdateLabelsTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_update_labels';

    public function handle(Request $request, OAuthStore $store, ChangeRemoteTodoLabels $change, DescribeTodoIssue $describe): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), ['issueId', 'addLabelIds', 'removeLabelIds']) !== []) {
            return Response::error('Remote todo_update_labels accepts only issueId, addLabelIds and removeLabelIds.');
        }
        $arguments = $request->validate([
            'issueId' => ['required', 'integer', 'min:1'],
            'addLabelIds' => ['sometimes', 'array', 'list'],
            'addLabelIds.*' => ['integer', 'min:1'],
            'removeLabelIds' => ['sometimes', 'array', 'list'],
            'removeLabelIds.*' => ['integer', 'min:1'],
        ]);
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }
        try {
            $issue = $change->handle(
                (int) $arguments['issueId'],
                array_map(intval(...), $arguments['addLabelIds'] ?? []),
                array_map(intval(...), $arguments['removeLabelIds'] ?? []),
            );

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
            'addLabelIds' => $schema->array()->items($schema->integer())->description('Existing label ids to attach.'),
            'removeLabelIds' => $schema->array()->items($schema->integer())->description('Existing label ids to detach.'),
        ];
    }
}
