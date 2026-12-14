<?php

namespace App\Http\Requests;

use App\Rules\ValidPasswordBytes;
use Illuminate\Foundation\Http\FormRequest;

class ResetStaffPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', new ValidPasswordBytes],
            'password' => ['required', 'string', 'min:12', 'confirmed', new ValidPasswordBytes],
        ];
    }
}
