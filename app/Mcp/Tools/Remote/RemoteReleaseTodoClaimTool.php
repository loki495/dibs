<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Remote;

use App\Actions\ReleaseRemoteStaleClaim;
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

#[Description('Releases another agent\'s claim on a task only when its lease has expired or its holder process is verified dead. A note is required and is saved as an ordinary comment. Live claims, rule records and temporary tasks are refused. The remote connector never holds claims.')]
class RemoteReleaseTodoClaimTool extends Tool implements Errable
{
    use RemoteWriteGate;

    protected string $name = 'todo_release_claim';

    public function handle(Request $request, OAuthStore $store, ReleaseRemoteStaleClaim $release): Response|ResponseFactory
    {
        if (($refusal = $this->refuseWithoutScope()) instanceof Response) {
            return $refusal;
        }
        if (array_diff(array_keys($request->all()), ['issueId', 'note']) !== []) {
            return Response::error('Remote todo_release_claim accepts only issueId and note.');
        }
        $arguments = $request->validate([
            'issueId' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:65535'],
        ]);
        if (($refusal = $this->refuseOverRate($store)) instanceof Response) {
            return $refusal;
        }
        try {
            $claim = $release->handle((int) $arguments['issueId'], $arguments['note']);

            return Response::structured([
                'issueId' => $claim->issue_id,
                'claimId' => $claim->id,
                'released' => true,
            ]);
        } catch (TodoRecordNotFoundException|TodoRecordUnavailableException|TodoValidationException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issueId' => $schema->integer()->required()->description('The local issue id.'),
            'note' => $schema->string()->required()->description('Why the claim is being released, required, up to 65535 characters.'),
        ];
    }
}
