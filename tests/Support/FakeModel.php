<?php

namespace Tests\Support;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for the Anthropic Messages API for the duplicate check: every request is answered
 * with one report_matches call. Turns on the deployment key unless told otherwise.
 */
final class FakeModel
{
    /**
     * @param  list<array{gift_id: string, reason: string}|array{entry_id: string}>  $matches
     */
    public static function answers(array $matches, bool $deploymentKey = true, int $status = 200): void
    {
        config([
            'duplicate_check.enabled' => true,
            'duplicate_check.provider' => 'anthropic',
            'duplicate_check.monthly_budget_usd' => 5.0,
            'genai.providers.anthropic.api_key' => $deploymentKey ? 'sk-deployment-key' : null,
            'genai.providers.anthropic.model' => 'claude-opus-5-5',
        ]);
        Http::fake(['api.anthropic.com/*' => $status === 200
            ? Http::response([
                'id' => 'msg_test',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-opus-5-5',
                'content' => [['type' => 'tool_use', 'id' => 'toolu_test', 'name' => 'report_matches', 'input' => ['matches' => $matches]]],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
            ])
            : Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], $status)]);
    }

    /**
     * Replace the fake: the deployment key is rejected (401), any other key gets no matches.
     */
    public static function rejectDeploymentKey(): void
    {
        Http::swap(new Factory);
        Http::fake(static fn (Request $request) => ($request->header('x-api-key')[0] ?? null) === 'sk-deployment-key'
            ? Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)
            : Http::response(['content' => [['type' => 'tool_use', 'id' => 'toolu_test', 'name' => 'report_matches', 'input' => ['matches' => []]]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]));
    }

    /** @return list<Request> requests sent to the model */
    public static function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], Http::recorded(static fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com'))->all()));
    }
}
