<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * `name` is not accepted: it is assembled from `first_name` and
     * `last_name` by the model on save, so accepting it would let a request
     * write a value the next save overwrites.
     *
     * `email` is optional here: an account signs in with its employee ID and
     * only needs an address to be able to reset its own password.
     *
     * `email_notifications` is `sometimes`, not `nullable`: an unchecked
     * switch posts `false`, and a request that simply omits the field — any
     * caller written before it existed — must leave the preference alone
     * rather than reset it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            'email_notifications' => ['sometimes', 'boolean'],
        ];
    }
}
