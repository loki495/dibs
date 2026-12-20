<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\CreateTodoIssue;
use App\Actions\DescribeTodoIssue;
use App\Actions\DescribeWorkOrder;
use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\RemoteWriteGate;
use App\Models\Issue;
use App\Models\Label;
use App\Services\RemoteMcp\OAuthStore;
use App\Support\LabelName;
use App\Support\TodoCreationInput;
use App\Support\WriteWarnings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Tool;

#[Description('Creates one durable task or knowledge record. Apply research, lesson, decision or guide labels for knowledge. Rule labels and rule-labelled parents are refused. Set parentId to nest under an existing record; omitted or null area and groupId inherit the parent assignment. Explicit area and Group choices override inheritance. Pass idempotencyKey to return the original record on retry. Returns full issue detail and write warnings.')]
class RemoteCreateTodoTask extends Tool implements Errable
{
    use RemoteWriteGate;

    private const array FIELDS = ['title', 'body', 'parentId', 'area', 'groupId', 'labelIds', 'labelNames', 'idempotencyKey'];

    protected string $name = 'todo_create';

    public function handle(Request $request, OAuthStore $store, CreateTodoIssue $create, DescribeTodoIssue $describe, WriteWarnings $warnings): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), self::FIELDS) !== []) {
            return Response::error('Unsupported fields: remote todo_create accepts only '.implode(', ', self::FIELDS).'.');
        }
        $arguments = $request->validate(array_intersect_key(TodoCreationInput::rules(), array_fill_keys([...self::FIELDS, 'labelIds.*', 'labelNames.*'], true)));

        $isRule = fn (string $name): bool => LabelName::normalize($name) === DescribeWorkOrder::RULE_LABEL;
        $labelNames = $arguments['labelNames'] ?? [];
        $labelNames = [...$labelNames, ...Label::query()->whereIn('id', $arguments['labelIds'] ?? [])->pluck('name')->all()];
        if (array_any($labelNames, $isRule)) {
            return Response::error('Rule records cannot be created through the remote connector.');
        }
        $parent = isset($arguments['parentId']) ? Issue::query()->find($arguments['parentId']) : null;
        if ($parent instanceof Issue && array_any($parent->labels()->pluck('name')->all(), $isRule)) {
            return Response::error('Children of rule records cannot be created through the remote connector.');
        }
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }

        try {
            $issue = $create->handle(...TodoCreationInput::arguments($arguments));

            return Response::structured($warnings->attachTo($describe->handle($issue->id)));
        } catch (TodoRecordNotFoundException|TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required()->description('The task or knowledge record title.'),
            'body' => $schema->string()->nullable()->description('The canonical body or description.'),
            'parentId' => $schema->integer()->description('An existing local parent issue id. Rule-labelled parents are refused.'),
            'area' => $schema->integer()->nullable()->description('Project id. Omitted or null inherits the parent\'s sole active project; several projects require an explicit area.'),
            'groupId' => $schema->integer()->nullable()->description('Group option id in the effective area. Omitted or null inherits the parent\'s Group in that area.'),
            'labelIds' => $schema->array()->items($schema->integer())->description('Existing label ids to attach; rule labels are refused.'),
            'labelNames' => $schema->array()->items($schema->string())->description('Label names to match or create, normalized to lowercase single spaces. Rule labels are refused.'),
            'idempotencyKey' => $schema->string()->nullable()->description('A caller-chosen key; retrying it returns the original record.'),
        ];
    }
}
