<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Support\Period;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Os filtros das listas de lançamentos e de recebimentos (F6-07), que vêm na própria URL. Competência é `AAAA-MM`,
 * como em todo o sistema. "Todos" nos selects chega como `all` (o select não aceita item vazio) e vale como sem filtro.
 */
abstract class LedgerFilterRequest extends FormRequest
{
    /** Os filtros de devedor, origem e categoria: o nome na URL de cada um. */
    protected const SELECTS = ['devedor'];

    protected function prepareForValidation(): void
    {
        foreach (static::SELECTS as $field) {
            if (in_array($this->input($field), ['all', ''], true)) {
                $this->merge([$field => null]);
            }
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        // Sem o ano 0000, que passaria aqui e quebraria ao virar competência.
        $period = ['nullable', 'string', 'regex:/^(?!0000)\d{4}-(0[1-9]|1[0-2])$/'];

        return [
            ...array_fill_keys(static::SELECTS, ['nullable', 'integer', 'min:1']),
            'de' => $period,
            'ate' => $period,
            'busca' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $from = $this->input('de');
                $to = $this->input('ate');

                // `AAAA-MM` compara certo como texto.
                if (is_string($from) && is_string($to) && $from > $to) {
                    $validator->errors()->add('ate', 'A competência final vem antes da inicial.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'devedor' => 'devedor',
            'origem' => 'origem',
            'categoria' => 'categoria',
            'de' => 'competência inicial',
            'ate' => 'competência final',
            'busca' => 'busca',
        ];
    }

    /**
     * O que está filtrado agora, para a tela devolver aos campos. Sem filtro = `null`.
     *
     * @return array<string, int|string|null>
     */
    public function filters(): array
    {
        $filters = [];

        foreach (static::SELECTS as $field) {
            $value = $this->validated($field);
            $filters[$field] = $value === null ? null : (int) $value;
        }

        foreach (['de', 'ate', 'busca'] as $field) {
            $value = $this->validated($field);
            $filters[$field] = $value === null || trim((string) $value) === '' ? null : trim((string) $value);
        }

        return $filters;
    }

    protected function periodOf(string $field): ?Period
    {
        $value = $this->filters()[$field];

        return $value === null ? null : Period::parse((string) $value);
    }

    protected function selected(string $field): ?int
    {
        $value = $this->filters()[$field];

        return $value === null ? null : (int) $value;
    }
}
