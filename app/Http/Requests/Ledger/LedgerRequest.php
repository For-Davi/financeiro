<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Support\Money;
use App\Domain\Support\MoneyParser;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Gravar um lançamento ou recebimento no painel (F6-07). O formulário manda sempre o registro inteiro, por isso os
 * campos opcionais são `present` (um pedido sem o campo não pode apagar o que estava gravado). Quem pode chamar é
 * decidido na ROTA (`role:admin`). Aqui só o formato (o valor é lido como no bot: `R$ 1.250,50`, `10`…); os limites
 * da seção 7.1 (valor mínimo, parcelas de 1 a 1000, devedor arquivado…) são do `ProposalValidator`, com as mesmas
 * mensagens do bot.
 */
abstract class LedgerRequest extends FormRequest
{
    /** O select não aceita item vazio: "sem origem" e "sem categoria" chegam como `none`. */
    public const NONE = 'none';

    protected function prepareForValidation(): void
    {
        foreach (['origin_id', 'category_id'] as $field) {
            if ($this->input($field) === self::NONE) {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * Os campos que lançamento e recebimento têm em comum.
     *
     * @return array<string, list<mixed>>
     */
    protected function commonRules(): array
    {
        return [
            'value' => ['required', 'string', 'max:40', $this->validMoney(...)],
            'period' => ['required', 'string', 'max:10', $this->validPeriod(...)],
            'member_id' => ['required', 'integer', Rule::exists(Member::class, 'id')],
            'description' => ['present', 'nullable', 'string', 'max:255'],
            // A assinatura dos alertas que a pessoa já viu (veja `Confirmation`).
            'confirm' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return list<string> uma data `AAAA-MM-DD` que existe */
    protected function dateRules(): array
    {
        return ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];
    }

    public function confirmation(): ?string
    {
        $confirm = $this->validated('confirm');

        return $confirm === null ? null : (string) $confirm;
    }

    protected function moneyField(): Money
    {
        return MoneyParser::parse((string) $this->validated('value'));
    }

    protected function periodField(): Period
    {
        return Period::parse((string) $this->validated('period'));
    }

    protected function dateField(string $field): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->validated($field));
    }

    protected function optionalId(string $field): ?int
    {
        $id = $this->validated($field);

        return $id === null ? null : (int) $id;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'value' => 'valor',
            'mode' => 'forma do valor',
            'quantity' => 'quantidade de parcelas',
            'date_buy' => 'data da compra',
            'date_receipt' => 'data do recebimento',
            'period' => 'competência',
            'member_id' => 'devedor',
            'origin_id' => 'origem',
            'category_id' => 'categoria',
            'description' => 'descrição',
            'scope' => 'alcance',
        ];
    }

    private function validMoney(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            MoneyParser::parse((string) $value);
        } catch (ParseException $e) {
            $fail($e->getMessage());
        }
    }

    private function validPeriod(string $attribute, mixed $value, Closure $fail): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $value) !== 1 || Period::tryParse((string) $value) === null) {
            // A tela manda `AAAA-MM` sozinha a partir do `mm/aaaa` digitado; este texto é para quem fala com a rota direto.
            $fail('A competência precisa ser um mês no formato mm/aaaa, como 01/2027.');
        }
    }
}
