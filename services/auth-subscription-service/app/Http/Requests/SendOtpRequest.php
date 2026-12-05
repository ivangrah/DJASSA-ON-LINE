<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Demande d'envoi d'un code OTP de vérification d'e-mail. */
class SendOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:254'],
        ];
    }
}
