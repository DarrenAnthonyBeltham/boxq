<?php

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user();
    }

    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array'],
            'preferences.email_on_status' => ['required', 'boolean'],
            'preferences.email_on_new' => ['required', 'boolean'],
        ];
    }
}
