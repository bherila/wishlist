<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** ListLinks decides who may make a link. */
final class ListLinkRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['label' => ['nullable', 'string', 'max:80']];
    }
}
