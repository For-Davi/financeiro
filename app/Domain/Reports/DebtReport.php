<?php

namespace App\Domain\Reports;

use App\Domain\Enums\ReportType;
use App\Domain\Services\BalanceTotals;
use App\Domain\Support\Period;
use Carbon\CarbonImmutable;

/**
 * Os dados de um relatório: por devedor e, dentro dele, por competência, com lançamentos, recebimentos e saldo.
 * Só dados (dinheiro em `Money`, bcmath): quem desenha é a view do PDF e quem monta a planilha é o {@see ReportXlsx}.
 *
 * **Todos os tipos de relatório** ({@see ReportType}) leem esta mesma estrutura; o que muda é o recorte (os relatórios por
 * origem e por categoria não têm recebimentos) e o desenho, que reagrupa as linhas com o {@see ReportLayouts}. Por isso
 * PDF e planilha nunca mostram números diferentes, e o nome da classe é o do primeiro relatório (o do legado).
 */
final readonly class DebtReport
{
    /** O título do relatório de dívidas (o tipo `debts`); os outros tipos têm o seu em {@see ReportType::title()}. */
    public const TITLE = 'Relatório de Dívidas';

    /** @param  list<MemberStatement>  $members  pelo nome (sem acento e caixa), "sem devedor" por último */
    public function __construct(
        public CarbonImmutable $generatedAt,
        public ?Period $from,
        public ?Period $to,
        public ?string $memberName,
        public array $members,
        public BalanceTotals $totals,
        public ReportType $type = ReportType::Debts,
        public ?string $originName = null,
        public ?string $categoryName = null,
    ) {}

    public function title(): string
    {
        return $this->type->title();
    }

    /**
     * O recorte em português, na ordem em que aparece no cabeçalho: `Devedor`, `Origem` e `Categoria` (só quando o tipo
     * ou o filtro as pedem) e `Competências`.
     *
     * @return array<string, string>
     */
    public function scope(): array
    {
        $scope = ['Devedor' => $this->memberName ?? 'todos'];

        if ($this->type === ReportType::Origin || $this->originName !== null) {
            $scope['Origem'] = $this->originName ?? 'todas';
        }

        if ($this->type === ReportType::Category || $this->categoryName !== null) {
            $scope['Categoria'] = $this->categoryName ?? 'todas';
        }

        $scope['Competências'] = $this->periodLabel();

        return $scope;
    }

    /** As competências do recorte em português: "01/2027 a 12/2027", "a partir de 01/2027", "até 12/2027" ou "todas". */
    public function periodLabel(): string
    {
        return match (true) {
            $this->from !== null && $this->to !== null => $this->from->equals($this->to) ? $this->from->label() : $this->from->label().' a '.$this->to->label(),
            $this->from !== null => 'a partir de '.$this->from->label(),
            $this->to !== null => 'até '.$this->to->label(),
            default => 'todas',
        };
    }

    /** Nenhum lançamento nem recebimento no recorte. */
    public function isEmpty(): bool
    {
        return $this->totals->isEmpty();
    }
}
