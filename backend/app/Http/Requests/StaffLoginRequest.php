<?php

namespace App\Http\Requests;

use App\Rules\ValidPasswordBytes;
use Illuminate\Foundation\Http\FormRequest;

class StaffLoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', new ValidPasswordBytes],
        ];
    }
}
