<?php

namespace App\Http\Requests\Ledger;

use App\Actions\Ledger\Reach;
use App\Models\Movement;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Editar uma parcela e, se pedido, as seguintes ou a compra inteira. */
class MovementUpdateRequest extends MovementRequest
{
    private bool $keepsDescription = false;

    /**
     * A descrição que voltou igual à gravada é devolvida exatamente como está no banco, para não contar como mudança. O
     * navegador entrega as quebras de linha de um `textarea` como `\n`, e o legado pode ter `\r\n`.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $movement = $this->route('movement');
        $sent = $this->input('description');

        if (! $movement instanceof Movement || ! is_string($sent)) {
            return;
        }

        $stored = trim((string) $movement->description);

        if ($stored !== '' && self::comparable($stored) === self::comparable($sent)) {
            $this->keepsDescription = true;
            $this->merge(['description' => $stored]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $rules = [
            ...$this->movementRules(),
            'scope' => ['required', Rule::enum(Reach::class)],
        ];

        // O que já está gravado não é conferido de novo (como nos cadastros, F6-06): a coluna é `text` e o legado pode
        // passar de 255 caracteres; sem isto, nenhum outro campo desse lançamento poderia ser corrigido.
        if ($this->keepsDescription) {
            $rules['description'] = ['present', 'string'];
        }

        return $rules;
    }

    public function reach(): Reach
    {
        return Reach::from($this->validated('scope'));
    }

    private static function comparable(string $text): string
    {
        return Str::trim(str_replace("\r\n", "\n", $text));
    }
}
