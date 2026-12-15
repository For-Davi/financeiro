<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ReportOutbox;
use App\Ai\Tools\Support\ReportRequest;
use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\ReportFormat;
use App\Domain\Enums\ReportType;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportLayouts;
use App\Domain\Services\BalanceTotals;
use App\Domain\Services\ReportFiles;
use App\Domain\Services\ReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `generate_report` (seção 8.2): relatórios em PDF ou XLSX (planilha) de cinco tipos ({@see ReportType}): de dívidas
 * (por devedor e competência), por origem (a fatura), por categoria, extrato completo e saldo geral. É de **leitura**:
 * não grava nada e todo papel a recebe.
 *
 * A tool **só confere o pedido e lê os dados** ({@see ReportService::report()}); o arquivo é gerado e enviado pelo
 * `AgentHandler` depois da resposta do modelo, a partir da {@see ReportOutbox} desta mensagem. Ao modelo volta um
 * resumo com os números (para ele não somar de cabeça) e a orientação de que o arquivo **ainda vai** ser enviado.
 *
 * Recorte sem nenhum registro não vira arquivo (um PDF escrito "Nenhum registro encontrado" não ajuda ninguém). PDF com
 * linhas demais (`financeiro.reports.max_rows`) sai em XLSX, e o modelo recebe o aviso.
 */
final class GenerateReportTool extends ReadTool
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ToolArguments $args,
        private readonly ReportOutbox $outbox,
    ) {}

    public function name(): string
    {
        return 'generate_report';
    }

    public function description(): Stringable|string
    {
        $types = implode('; ', array_map(static fn (ReportType $t): string => $t->guidance(), ReportType::cases()));

        return 'Gera um relatório em PDF ou XLSX (planilha do Excel); o sistema envia o arquivo ao usuário no chat logo depois da sua resposta. '
            ."Tipos (type): {$types}. "
            .'Sem member, inclui todos os devedores; sem período, todas as competências ("o relatório do Fulano de 2027" = period_from 2027-01 e period_to 2027-12). '
            .'origin e category só valem com type origin ou category.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(ReportType::class)->description('Tipo do relatório. Sem isso, debts (por devedor e competência).'),
            'member' => $schema->string()->description('Devedor: nome ou id. Sem isso, o relatório inclui todos os devedores.'),
            'origin' => $schema->string()->description('Origem (cartão, banco): nome ou id. Só com type origin ou category.'),
            'category' => $schema->string()->description('Categoria: nome ou id. Só com type origin ou category.'),
            'period_from' => $schema->string()->description('Competência inicial, inclusive: AAAA-MM. Sem período, vale tudo.'),
            'period_to' => $schema->string()->description('Competência final, inclusive: AAAA-MM.'),
            'format' => $schema->string()->enum(ReportFormat::class)->description('pdf (padrão: para ler e mandar a alguém) ou xlsx (planilha, para abrir no Excel).'),
        ];
    }

    protected function run(Request $request): array
    {
        $type = $this->args->enum($request, 'type', ReportType::class) ?? ReportType::Debts;
        $member = $this->args->entity($request, 'member', EntityKind::Member);
        $origin = $this->args->entity($request, 'origin', EntityKind::Origin);
        $category = $this->args->entity($request, 'category', EntityKind::Category);
        $from = $this->args->period($request, 'period_from');
        $to = $this->args->period($request, 'period_to');
        $format = $this->args->enum($request, 'format', ReportFormat::class) ?? ReportFormat::Pdf;

        if (! $type->acceptsMovementFilters() && ($origin !== null || $category !== null)) {
            throw new ToolInputException('origin e category só valem com type origin ou category. Para as compras de um devedor numa origem ou categoria, use type origin ou category com member.');
        }

        if ($this->outbox->isFull()) {
            throw new ToolInputException(sprintf('Já há %d relatórios a caminho nesta mensagem. Peça os outros em uma próxima mensagem.', ReportOutbox::MAX_PER_MESSAGE));
        }

        $report = $this->reports->report($type, new ReportFilter($member[0] ?? null, $from, $to, $origin[0] ?? null, $category[0] ?? null));

        $context = [
            'relatorio' => $report->title(),
            'tipo' => $type->value,
            'devedor' => $this->who($member),
            'origem' => $origin[1] ?? null,
            'categoria' => $category[1] ?? null,
            'competencia' => $report->periodLabel(),
        ];

        if ($report->isEmpty()) {
            return ToolPresenter::compact([
                'gerado' => false,
                'motivo' => 'Não há lançamentos nem recebimentos nesse recorte, então não há o que mostrar.',
                ...$context,
                'orientacao' => 'Nenhum arquivo será enviado. Conte isso ao usuário e ofereça outro recorte (outro período, devedor, origem ou categoria).',
            ]);
        }

        $pedido = new ReportRequest($report, $format);

        if (! $this->outbox->has($pedido)) {
            $this->outbox->add($pedido);
        }

        // PDF grande demais sai em XLSX (ReportFiles): o modelo precisa saber para não prometer o PDF.
        $actual = ReportFiles::formatFor($report, $format);

        return ToolPresenter::compact([
            'gerado' => true,
            'formato' => $actual->label(),
            ...($actual === $format ? [] : ['aviso' => ReportFiles::limitNotice()]),
            ...$context,
            ...$this->numbers($report),
            'orientacao' => 'O arquivo será enviado ao usuário pelo sistema logo depois da sua resposta: diga numa frase que o relatório está a caminho. '
                .'Não diga que já foi enviado e não repita a tabela. Se citar números, use só os daqui.'
                .($actual === $format ? '' : ' Diga que ele vai em XLSX e por quê (campo aviso).'),
        ]);
    }

    /**
     * Os números do relatório para o modelo citar sem somar de cabeça. Os relatórios por origem e por categoria só têm
     * lançamentos (sem recebimento nem saldo).
     *
     * @return array<string, mixed>
     */
    private function numbers(DebtReport $report): array
    {
        $totals = $report->totals;

        if (! $report->type->hasReceipts()) {
            $groupsKey = $report->type === ReportType::Origin ? 'qtd_origens' : 'qtd_categorias';

            return [
                'qtd_lancamentos' => $totals->movementCount,
                $groupsKey => count(ReportLayouts::groups($report)),
                'total_lancamentos' => $totals->movements->format(),
            ];
        }

        return [
            'qtd_lancamentos' => $totals->movementCount,
            'qtd_recebimentos' => $totals->receiptCount,
            'lancamentos' => $totals->movements->format(),
            'recebimentos' => $totals->receipts->format(),
            'saldo' => $totals->balance()->format(),
            'situacao' => $this->situation($totals),
        ];
    }

    /** @param  array{0: int, 1: string}|null  $member */
    private function who(?array $member): string
    {
        return $member === null ? 'todos os devedores' : $member[1];
    }

    private function situation(BalanceTotals $totals): string
    {
        return match (true) {
            $totals->balance()->isPositive() => 'ainda deve',
            $totals->balance()->isNegative() => 'pagou a mais',
            default => 'quitado (saldo zero)',
        };
    }
}
