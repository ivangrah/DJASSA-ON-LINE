<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCandidatureRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'ville' => ['sometimes', 'string', 'max:100'],
            'zone' => ['required', 'string', 'max:150'],
            'photo' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
