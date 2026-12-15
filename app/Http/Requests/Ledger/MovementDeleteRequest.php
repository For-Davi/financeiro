<?php

namespace App\Http\Requests\Ledger;

use App\Actions\Ledger\Reach;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Apagar uma parcela e, se pedido, as seguintes ou a compra inteira (soft delete: nada some do banco). */
class MovementDeleteRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['scope' => ['required', Rule::enum(Reach::class)]];
    }

    public function reach(): Reach
    {
        return Reach::from($this->validated('scope'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['scope' => 'alcance'];
    }
}
