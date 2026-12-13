<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\DescribeTodoIssue;
use App\Actions\ScaffoldTodoPlan as ScaffoldTodoPlanAction;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\StepArgument;
use App\Support\WriteWarnings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Tool;

#[Description('Plan child writes warn about missing Done-when, Evidence and Files likely; plans with 80 or more children suggest a themed sub-parent. Optional step model and effort are returned in details and work orders. Creates a plan issue together with its initial child task issues in one atomic call: if any child fails validation, nothing is created at all — never a plan with a partial set of children. Each child is scoped to the same area as the plan. groupId/priorityId set the plan issue\'s own Group/Priority; each child may override groupId or inherit the plan Group when omitted/null. Child Priority stays unset unless supplied. Apply the "plan" label via labelIds if the plan should read as a maintained plan document. Pass idempotencyKey to make a retried call return the original plan instead of duplicating it. The result carries stepLint: open child steps whose body lacks a required section (Done-when, Files likely, Evidence), by name — a flag, not a rejection.')]
class ScaffoldTodoPlan extends Tool implements Errable
{
    protected string $name = 'todo_scaffold_plan';

    public function handle(Request $request, ScaffoldTodoPlanAction $scaffold, DescribeTodoIssue $describe, WriteWarnings $warnings): Response|ResponseFactory
    {
        $arguments = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'area' => ['sometimes', 'integer', 'min:1'],
            'groupId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'priorityId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'labelIds' => ['sometimes', 'array'],
            'labelIds.*' => ['integer'],
            'newLabelName' => ['sometimes', 'nullable', 'string', 'max:50'],
            'children' => ['sometimes', 'array'],
            'children.*.title' => ['required', 'string', 'max:255'],
            'children.*.body' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'children.*.groupId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'children.*.priorityId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'children.*.labelIds' => ['sometimes', 'array'],
            'children.*.labelIds.*' => ['integer'],
            'children.*.addLinks' => ['sometimes', 'array', 'max:50'],
            'children.*.addLinks.*.issueId' => ['required', 'integer', 'min:1'],
            'children.*.addLinks.*.commentId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ...StepArgument::rules('children.*.'),
            'idempotencyKey' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $plan = $scaffold->handle(
                title: $arguments['title'],
                body: $arguments['body'] ?? null,
                area: $arguments['area'] ?? null,
                groupId: $arguments['groupId'] ?? null,
                priorityId: $arguments['priorityId'] ?? null,
                labelIds: $arguments['labelIds'] ?? [],
                newLabelName: $arguments['newLabelName'] ?? null,
                children: array_map(fn (array $child): array => [...$child, ...array_filter(StepArgument::normalize($child), fn (mixed $value): bool => $value !== null)], $arguments['children'] ?? []),
                idempotencyKey: $arguments['idempotencyKey'] ?? null,
            );
        } catch (TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured($warnings->attachTo($describe->handle($plan->id)));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->required()->description('The plan issue title.'),
            'body' => $schema->string()->nullable()->description('The plan\'s maintained objective/status/decisions document.'),
            'area' => $schema->integer()->description('A GitHub Project id; every child inherits it too.'),
            'groupId' => $schema->integer()->nullable()->description('A Group id (within `area`) for the plan. A child without its own groupId inherits this Group.'),
            'priorityId' => $schema->integer()->nullable()->description('A Priority id (within `area`) for the plan issue itself — independent of each child\'s own `priorityId`.'),
            'labelIds' => $schema->array()->items($schema->integer())->description('Existing label ids for the plan issue (e.g. a "plan" label).'),
            'newLabelName' => $schema->string()->nullable()->description('Create (or reuse, case-insensitively) a label by name for the plan issue.'),
            'children' => $schema->array()->items($schema->object([
                'title' => $schema->string()->required(),
                'body' => $schema->string()->nullable(),
                'groupId' => $schema->integer()->nullable()->description('An explicit child Group; omitted or null inherits the plan Group.'),
                'priorityId' => $schema->integer()->nullable(),
                'labelIds' => $schema->array()->items($schema->integer()),
                'addLinks' => $schema->array()->items($schema->object(['issueId' => $schema->integer()->required(), 'commentId' => $schema->integer()->nullable()]))->description('Explicit links for this child, same shape as todo_create addLinks.'),
                ...StepArgument::schema($schema, 'Positions (0-based) of EARLIER children in this same call that this step waits on; it is not ready until they all close.'),
            ]))->description('Initial child task issues, each nested under the new plan.'),
            'idempotencyKey' => $schema->string()->nullable()->description('A caller-chosen key; retrying the same key returns the original plan instead of duplicating it.'),
        ];
    }
}
