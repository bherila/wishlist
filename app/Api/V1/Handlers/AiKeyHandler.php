<?php

namespace App\Api\V1\Handlers;

use App\Models\UserAiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * ai_key.*: the caller's own model key for the duplicate check (config/duplicate_check.php),
 * used when the deployment's key is blank or over its monthly budget. Stored encrypted; only its
 * last four characters are ever returned.
 */
final class AiKeyHandler extends Handler
{
    public function show(Request $request): JsonResponse
    {
        return $this->data($this->summary(UserAiKey::query()->find($this->actor($request)->id)));
    }

    public function update(Request $request): JsonResponse
    {
        $data = Validator::make($this->input($request), [
            'provider' => ['required', 'string', Rule::in(UserAiKey::PROVIDERS)],
            'api_key' => ['required', 'string', 'min:8', 'max:500', 'regex:/^\S+$/'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'region' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
        ])->validate();

        $key = UserAiKey::query()->updateOrCreate(['user_id' => $this->actor($request)->id], [
            'provider' => $data['provider'],
            'api_key' => $data['api_key'],
            'model' => $data['model'] ?? null,
            'region' => $data['provider'] === 'bedrock' ? ($data['region'] ?? null) : null,
        ]);

        return $this->data($this->summary($key));
    }

    public function destroy(Request $request): JsonResponse
    {
        UserAiKey::query()->whereKey($this->actor($request)->id)->delete();

        return $this->data($this->summary(null));
    }

    /** @return array<string, mixed> */
    private function summary(?UserAiKey $key): array
    {
        return ['configured' => $key !== null, ...($key?->summary() ?? ['provider' => null, 'model' => null, 'region' => null, 'key_ends_with' => null, 'updated_at' => null])];
    }
}
