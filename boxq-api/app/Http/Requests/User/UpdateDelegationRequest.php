<?php

namespace App\Http\Requests\User;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDelegationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('delegate', $this->user()) ?? false;
    }

    public function rules(): array
    {
        return [
            'delegated_to_id' => [
                'nullable',
                'string',
                Rule::exists('users', '_id'),
                Rule::notIn([(string) $this->user()?->getKey()]),
            ],
            'delegation_start' => ['nullable', 'date', 'required_with:delegated_to_id'],
            'delegation_end' => ['nullable', 'date', 'after_or_equal:delegation_start', 'required_with:delegated_to_id'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $delegateId = $this->input('delegated_to_id');

                if (! $delegateId) {
                    return;
                }

                $delegate = User::query()->find($delegateId);

                if (! $delegate || ! $delegate->isActive() || ! ($delegate->isManager() || $delegate->isAdmin())) {
                    $validator->errors()->add(
                        'delegated_to_id',
                        'Approvals can only be delegated to an active manager or administrator.'
                    );
                }
            },
        ];
    }
}
