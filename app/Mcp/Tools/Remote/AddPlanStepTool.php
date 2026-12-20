<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\CreateTodoIssue;
use App\Actions\DescribeTodoIssue;
use App\Exceptions\TodoRecordNotFoundException;
use App\Exceptions\TodoRecordUnavailableException;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\RemoteWriteGate;
use App\Mcp\Tools\Concerns\StepArgument;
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

#[Description('Adds a step to an existing plan: a new child task under a plan-labelled parent, which inherits the plan\'s project and Group. Optional step fields (Done-when, Evidence, Files likely) and blockedBy sibling steps. A parent that is not a plan is refused. Pass idempotencyKey so a retried call returns the original step instead of adding a second one.')]
class AddPlanStepTool extends Tool implements Errable
{
    use RemoteWriteGate;

    public const string PLAN_LABEL = 'plan';

    protected string $name = 'todo_add_plan_step';

    public function handle(Request $request, OAuthStore $store, CreateTodoIssue $create, DescribeTodoIssue $describe): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        $arguments = $request->validate([
            'planId' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:256'],
            'body' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'idempotencyKey' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...StepArgument::rules(),
        ]);

        $plan = Issue::query()->where('is_available', true)->find($arguments['planId']);
        if (! $plan instanceof Issue || ! $plan->labels()->where('name', self::PLAN_LABEL)->where('is_available', true)->exists()) {
            return Response::error("Issue {$arguments['planId']} is not an available plan: todo_add_plan_step only adds steps under a plan-labelled issue.");
        }
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }

        $step = StepArgument::normalize($arguments);
        try {
            $issue = $create->handle(
                title: $arguments['title'],
                body: $arguments['body'] ?? null,
                parentId: $plan->id,
                idempotencyKey: $arguments['idempotencyKey'] ?? null,
                step: $step['step'],
                blockedBy: $step['blockedBy'],
            );
        } catch (TodoRecordNotFoundException|TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured($describe->handle($issue->id));
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'planId' => $schema->integer()->description('The local id of the plan (an issue labelled plan) to add the step to.')->required(),
            'title' => $schema->string()->description('The step title.')->required(),
            'body' => $schema->string()->nullable()->description('The step body: objective and notes.'),
            'idempotencyKey' => $schema->string()->nullable()->description('A caller-chosen key; retrying the same key returns the original step instead of adding another.'),
            ...StepArgument::schema($schema, 'Local ids of sibling steps in the same plan this step waits on; it is not ready until they all close. Self, cross-plan and cyclic edges are refused.'),
        ];
    }
}
