<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Queries\MovementReader;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Movement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `list_installments` (seção 8.2): as parcelas de uma compra, a partir do id de qualquer uma delas ou do id do grupo.
 *
 * ⚠️ O sistema **não marca parcela como paga**: recebimento é por devedor e competência, e uma competência junta
 * parcelas de várias compras. Por isso "pagas/restantes" aqui é pelo calendário: cada parcela é `passada`, do
 * `mes_atual` ou `futura`. Quem quiser saber se o devedor quitou um mês usa `get_balance`. O `aviso` lembra o modelo.
 */
final class ListInstallmentsTool extends ReadTool
{
    /** Parcelas listadas; as somas valem para todas (uma compra pode ter até 1000). */
    private const MAX_ROWS = 60;

    public function __construct(private readonly MovementReader $reader) {}

    public function name(): string
    {
        return 'list_installments';
    }

    public function description(): Stringable|string
    {
        return 'Lista as parcelas de uma compra, em ordem, a partir do id de um lançamento (movement_id) ou do id do grupo (group_id). '
            .'Diz quais competências já passaram e quais faltam. O sistema não registra qual parcela foi paga.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'movement_id' => $schema->integer()->description('Id de qualquer parcela da compra (como devolvido por query_movements).'),
            'group_id' => $schema->string()->description('Id (uuid) do grupo de parcelas.'),
        ];
    }

    protected function run(Request $request): array
    {
        $movementId = $request->filled('movement_id') ? $request->integer('movement_id') : null;
        $groupId = trim((string) $request->string('group_id')) ?: null;

        if ($movementId === null && $groupId === null) {
            throw new ToolInputException('Informe movement_id (id de uma parcela) ou group_id (id do grupo).');
        }

        $rows = $this->reader->installments($movementId, $groupId);
        $today = Period::fromDate(now());

        // Antes do mês de hoje × do mês de hoje em diante. Competência ilegível conta como "em diante".
        $buckets = [
            'antes' => ['quantidade' => 0, 'soma' => Money::zero()],
            'depois' => ['quantidade' => 0, 'soma' => Money::zero()],
        ];
        $total = Money::zero();

        foreach ($rows as $row) {
            $value = Money::of($row->value);
            $key = Period::tryParse($row->period)?->isBefore($today) ? 'antes' : 'depois';

            $total = $total->add($value);
            $buckets[$key] = ['quantidade' => $buckets[$key]['quantidade'] + 1, 'soma' => $buckets[$key]['soma']->add($value)];
        }

        $first = $rows[0];

        return ToolPresenter::compact([
            'grupo' => $first->group_id,
            'devedor' => ToolPresenter::text($first->member?->name, 60),
            'origem' => ToolPresenter::text($first->origin?->name, 60),
            'descricao' => ToolPresenter::text($first->description),
            'mes_atual' => $today->label(),
            'total_de_parcelas' => count($rows),
            'soma_de_todas' => $total->format(),
            'antes_do_mes_atual' => ['quantidade' => $buckets['antes']['quantidade'], 'soma' => $buckets['antes']['soma']->format()],
            'do_mes_atual_em_diante' => ['quantidade' => $buckets['depois']['quantidade'], 'soma' => $buckets['depois']['soma']->format()],
            'parcelas' => array_map(fn (Movement $row): array => ToolPresenter::compact([
                'id' => $row->id,
                'parcela' => ToolPresenter::text($row->installment, 20),
                'competencia' => ToolPresenter::period($row->period),
                'valor' => Money::of($row->value)->format(),
                'situacao' => $this->situation($row, $today),
            ]), array_slice($rows, 0, self::MAX_ROWS)),
            'aviso' => 'O sistema não marca parcela como paga: recebimentos são por devedor e competência. Para saber se um mês foi quitado, use get_balance.'
                .(count($rows) > self::MAX_ROWS ? sprintf(' Mostrando as primeiras %d de %d parcelas; as somas valem para todas.', self::MAX_ROWS, count($rows)) : ''),
        ]);
    }

    private function situation(Movement $row, Period $today): ?string
    {
        $period = Period::tryParse($row->period);

        return match (true) {
            $period === null => null,
            $period->isBefore($today) => 'passada',
            $period->equals($today) => 'mes_atual',
            default => 'futura',
        };
    }
}
