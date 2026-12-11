<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ReportOutbox;
use App\Ai\Tools\Support\ReportRequest;
use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\ReportFormat;
use App\Domain\Reports\DebtReport;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportTooLargeException;
use App\Domain\Services\BalanceTotals;
use App\Domain\Services\ReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `generate_report` (seção 8.2): o relatório de dívidas (por devedor e competência, com lançamentos, recebimentos e saldo)
 * em PDF ou CSV. É de **leitura**: não grava nada e todo papel a recebe.
 *
 * A tool **só confere o pedido e lê os dados** ({@see ReportService::debts()}); o arquivo é gerado e enviado pelo
 * `AgentHandler` depois da resposta do modelo, a partir da {@see ReportOutbox} desta mensagem. Ao modelo volta um
 * resumo com os números (para ele não somar de cabeça) e a orientação de que o arquivo **ainda vai** ser enviado.
 *
 * Recorte sem nenhum registro não vira arquivo (um PDF escrito "Nenhum registro encontrado" não ajuda ninguém); recorte
 * grande demais (`financeiro.reports.max_rows`) volta como erro pedindo um filtro menor.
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
        return 'Gera o relatório de dívidas (por devedor e competência, com lançamentos, recebimentos e saldo) em PDF ou CSV; '
            .'o sistema envia o arquivo ao usuário no chat logo depois da sua resposta. É o único tipo de relatório que existe. '
            .'Sem member, inclui todos os devedores; sem período, todas as competências ("o relatório do Fulano de 2027" = period_from 2027-01 e period_to 2027-12).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'member' => $schema->string()->description('Devedor: nome ou id. Sem isso, o relatório inclui todos os devedores.'),
            'period_from' => $schema->string()->description('Competência inicial, inclusive: AAAA-MM. Sem período, vale tudo.'),
            'period_to' => $schema->string()->description('Competência final, inclusive: AAAA-MM.'),
            'format' => $schema->string()->enum(ReportFormat::class)->description('pdf (padrão: para ler e mandar a alguém) ou csv (planilha, para abrir no Excel).'),
        ];
    }

    protected function run(Request $request): array
    {
        $member = $this->args->entity($request, 'member', EntityKind::Member);
        $from = $this->args->period($request, 'period_from');
        $to = $this->args->period($request, 'period_to');
        $format = $this->args->enum($request, 'format', ReportFormat::class) ?? ReportFormat::Pdf;

        if ($this->outbox->isFull()) {
            throw new ToolInputException(sprintf('Já há %d relatórios a caminho nesta mensagem. Peça os outros em uma próxima mensagem.', ReportOutbox::MAX_PER_MESSAGE));
        }

        try {
            $report = $this->reports->debts(new ReportFilter($member[0] ?? null, $from, $to));
        } catch (ReportTooLargeException $e) {
            throw new ToolInputException($e->getMessage());
        }

        $totals = $report->totals;

        if ($report->isEmpty()) {
            return [
                'gerado' => false,
                'motivo' => 'Não há lançamentos nem recebimentos nesse recorte, então não há o que mostrar.',
                'devedor' => $this->who($member),
                'competencia' => $report->periodLabel(),
                'orientacao' => 'Nenhum arquivo será enviado. Conte isso ao usuário e ofereça outro recorte (outro período ou devedor).',
            ];
        }

        $pedido = new ReportRequest($report, $format);

        if (! $this->outbox->has($pedido)) {
            $this->outbox->add($pedido);
        }

        return ToolPresenter::compact([
            'gerado' => true,
            'relatorio' => DebtReport::TITLE,
            'formato' => $format->label(),
            'devedor' => $this->who($member),
            'competencia' => $report->periodLabel(),
            'qtd_lancamentos' => $totals->movementCount,
            'qtd_recebimentos' => $totals->receiptCount,
            'lancamentos' => $totals->movements->format(),
            'recebimentos' => $totals->receipts->format(),
            'saldo' => $totals->balance()->format(),
            'situacao' => $this->situation($totals),
            'orientacao' => 'O arquivo será enviado ao usuário pelo sistema logo depois da sua resposta: diga numa frase que o relatório está a caminho. '
                .'Não diga que já foi enviado e não repita a tabela. Se citar números, use só os daqui.',
        ]);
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
