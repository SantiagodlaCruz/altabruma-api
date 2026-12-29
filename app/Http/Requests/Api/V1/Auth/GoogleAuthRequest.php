<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use Illuminate\Foundation\Http\FormRequest;

class GoogleAuthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'credential' => ['required_without:access_token', 'nullable', 'string'],
            'access_token' => ['required_without:credential', 'nullable', 'string'],
        ];
    }
}
