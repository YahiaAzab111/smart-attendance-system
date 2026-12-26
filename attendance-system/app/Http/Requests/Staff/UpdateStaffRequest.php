<?php

namespace App\Http\Requests\Staff;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isCoordinator() ?? false;
    }

    public function rules(): array
    {
        $staffId = $this->route('id');

        return [
            'name' => 'sometimes|required|string|max:255',
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->ignore($staffId)
                    ->whereNull('deleted_at'),
            ],
            'password' => 'nullable|string|min:6',
            'role' => ['sometimes', 'required', Rule::in(['doctor', 'teaching_assistant'])],
            'is_coordinator' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ];
    }
}
