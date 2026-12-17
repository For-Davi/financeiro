<?php

namespace App\Http\Requests\Ledger;

use App\Domain\Queries\InstallmentKind;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\MovementOrder;
use App\Domain\Support\Money;
use App\Domain\Support\MoneyParser;
use App\Domain\Support\ParseException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Filtros e ordem da lista de lançamentos, todos na URL: devedor, origem, categoria, competência (`de`/`ate`), data da
 * compra (`compra_de`/`compra_ate`, `AAAA-MM-DD`), valor (`valor_de`/`valor_ate`, como se digita: `1.250,50`), tipo de
 * compra (`parcelas`: `parceladas` ou `avista`), texto da descrição e `ordem` (os valores de {@see MovementOrder}; sem
 * ela vale a competência mais nova primeiro, como sempre foi).
 */
class MovementIndexRequest extends LedgerFilterRequest
{
    protected const SELECTS = ['devedor', 'origem', 'categoria'];

    /** Os campos novos que chegam como texto e voltam aos campos da tela do jeito que vieram. */
    private const EXTRA = ['compra_de', 'compra_ate', 'valor_de', 'valor_ate'];

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        // "Todas" no select chega como `all` (o select não aceita item vazio) e vale como sem filtro.
        if (in_array($this->input('parcelas'), ['all', ''], true)) {
            $this->merge(['parcelas' => null]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2999-12-31'];
        $money = ['nullable', 'string', 'max:40', $this->validMoney(...)];

        return [
            ...parent::rules(),
            'compra_de' => $date,
            'compra_ate' => $date,
            'valor_de' => $money,
            'valor_ate' => $money,
            'parcelas' => ['nullable', Rule::enum(InstallmentKind::class)],
            'ordem' => ['nullable', Rule::enum(MovementOrder::class)],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                $from = $this->input('compra_de');
                $to = $this->input('compra_ate');

                // `AAAA-MM-DD` compara certo como texto.
                if (is_string($from) && is_string($to) && $from > $to) {
                    $validator->errors()->add('compra_ate', 'A data final da compra vem antes da inicial.');
                }

                $min = MoneyParser::tryParse(is_string($this->input('valor_de')) ? $this->input('valor_de') : null);
                $max = MoneyParser::tryParse(is_string($this->input('valor_ate')) ? $this->input('valor_ate') : null);

                if ($min !== null && $max !== null && $min->compare($max) > 0) {
                    $validator->errors()->add('valor_ate', 'O valor máximo é menor que o mínimo.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'compra_de' => 'data inicial da compra',
            'compra_ate' => 'data final da compra',
            'valor_de' => 'valor mínimo',
            'valor_ate' => 'valor máximo',
            'parcelas' => 'tipo de compra',
            'ordem' => 'ordem',
        ];
    }

    /**
     * O que está filtrado agora, para a tela devolver aos campos; sem filtro = `null`. `ordem` volta sempre (a padrão,
     * quando a URL não traz), porque o seletor precisa de um item marcado.
     *
     * @return array<string, int|string|null>
     */
    public function filters(): array
    {
        $filters = parent::filters();

        foreach (self::EXTRA as $field) {
            $value = $this->validated($field);
            $filters[$field] = $value === null || trim((string) $value) === '' ? null : trim((string) $value);
        }

        $filters['parcelas'] = $this->kind()?->value;
        $filters['ordem'] = $this->order()->value;

        return $filters;
    }

    public function order(): MovementOrder
    {
        $order = $this->validated('ordem');

        return is_string($order) ? (MovementOrder::tryFrom($order) ?? MovementOrder::PeriodDesc) : MovementOrder::PeriodDesc;
    }

    public function toFilter(): MovementFilter
    {
        return new MovementFilter(
            memberId: $this->selected('devedor'),
            originId: $this->selected('origem'),
            categoryId: $this->selected('categoria'),
            periodFrom: $this->periodOf('de'),
            periodTo: $this->periodOf('ate'),
            dateBuyFrom: $this->dateOf('compra_de'),
            dateBuyTo: $this->dateOf('compra_ate'),
            minValue: $this->moneyOf('valor_de'),
            maxValue: $this->moneyOf('valor_ate'),
            text: $this->filters()['busca'],
            kind: $this->kind(),
        );
    }

    private function kind(): ?InstallmentKind
    {
        $kind = $this->validated('parcelas');

        return is_string($kind) ? InstallmentKind::tryFrom($kind) : null;
    }

    private function dateOf(string $field): ?CarbonImmutable
    {
        $value = $this->filters()[$field];

        return $value === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', (string) $value);
    }

    private function moneyOf(string $field): ?Money
    {
        $value = $this->filters()[$field];

        return $value === null ? null : MoneyParser::parse((string) $value);
    }

    private function validMoney(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            MoneyParser::parse((string) $value);
        } catch (ParseException $e) {
            $fail($e->getMessage());
        }
    }
}
