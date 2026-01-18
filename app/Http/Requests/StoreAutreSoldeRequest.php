<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAutreSoldeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // We'll perform role checks in the controller, so allow here.
        return auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'utilisateur_id' => ['required', 'integer', 'exists:utilisateurs,id'],
            'montant' => ['required', 'numeric', 'min:0.01'],
            'type_transaction' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'raison' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'utilisateur_id.required' => "L'identifiant de l'utilisateur est requis.",
            'montant.required' => 'Le montant est requis.',
            'montant.min' => 'Le montant doit être supérieur à 0.',
        ];
    }
}
