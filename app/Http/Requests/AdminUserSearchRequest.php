<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AdminUserSearchRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['q' => 'required|string|min:2|max:120'];
    }
}
