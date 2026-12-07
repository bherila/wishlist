<?php

namespace App\Http\Requests;

use App\Models\UserAiKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ai_key.update: the caller's own model key for the duplicate check. */
final class UpdateAiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::in(UserAiKey::PROVIDERS)],
            'api_key' => ['required', 'string', 'min:8', 'max:500', 'regex:/^\S+$/'],
            'model' => ['sometimes', 'nullable', 'string', 'max:100'],
            'region' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[a-z0-9-]+$/'],
        ];
    }
}
