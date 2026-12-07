<?php
namespace App\Http\Requests;
use App\Rules\TelephoneIvoirien;
use Illuminate\Foundation\Http\FormRequest;
class RegisterRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array
    {
        return [
            'nom' => ['required','string','min:2','max:150'],
            'email' => ['required','email','max:255','unique:users,email'],
            'telephone' => ['required','string', new TelephoneIvoirien()],
            'password' => ['required','string','min:8','confirmed'],
            'ville' => ['sometimes','string','max:100'],
            'souhaite_livreur' => ['sometimes','boolean'],
            'zone' => ['required_if:souhaite_livreur,true','nullable','string','max:150'],
            'photo' => ['sometimes','nullable','string','max:255'],
        ];
    }
}
