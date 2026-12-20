<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\CreateLabel;
use App\Actions\DescribeWorkOrder;
use App\Exceptions\TodoValidationException;
use App\Mcp\Tools\Concerns\RemoteWriteGate;
use App\Services\RemoteMcp\OAuthStore;
use App\Support\LabelName;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Tool;

#[Description('Creates one standalone label with a normalized name and optional description. Duplicate names and the rule label are refused. Names use lowercase and single spaces. Returns the new label id, name and description.')]
class RemoteCreateLabelTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_create_label';

    public function handle(Request $request, OAuthStore $store, CreateLabel $create): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), ['name', 'description']) !== []) {
            return Response::error('Remote todo_create_label accepts only name and description.');
        }
        $arguments = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        if (LabelName::normalize($arguments['name']) === DescribeWorkOrder::RULE_LABEL) {
            return Response::error('Rule labels cannot be created through the remote connector.');
        }
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }
        try {
            $label = $create->handle($arguments['name'], $arguments['description'] ?? null);
        } catch (TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::structured(['id' => $label->id, 'name' => $label->name, 'description' => $label->description]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Label name, at most 50 characters; rule is refused.'),
            'description' => $schema->string()->nullable()->description('Optional description, at most 100 characters.'),
        ];
    }
}
