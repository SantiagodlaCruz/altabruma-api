<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Auth;

use Illuminate\Foundation\Http\FormRequest;

class ConvertGuestOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'public_tracking_token' => ['required', 'string', 'uuid'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }
}

