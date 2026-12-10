<?php

namespace Tests\Feature\Domain\Concerns;

use App\Domain\Enums\IssueCode;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\ValidationResult;
use Carbon\CarbonImmutable;

/**
 * Apoio dos testes do `ProposalValidator` (F2-04): congela o "hoje" e fixa os limites de
 * `config/financeiro.php`, para o resultado não depender do dia em que o teste roda nem do `.env`.
 */
trait FixesProposalRules
{
    /** Hoje = 10/12/2026, meio-dia; limites no padrão: 7 dias, R$ 50.000, 60 parcelas, 60 meses, 10 minutos. */
    protected function fixarHojeELimites(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));

        config([
            'financeiro.rules.max_future_days' => 7,
            'financeiro.rules.high_value' => '50000',
            'financeiro.rules.warn_installments' => 60,
            'financeiro.rules.warn_months_ahead' => 60,
            'financeiro.rules.duplicate_window_minutes' => 10,
        ]);
    }

    /** @return list<string> os códigos encontrados, na ordem */
    protected function codigos(ValidationResult $resultado): array
    {
        return array_map(fn (ProposalIssue $i): string => $i->code->value, $resultado->issues);
    }

    /** Afirma que o resultado tem o problema (com um trecho da mensagem, se pedido) e o devolve. */
    protected function assertTem(IssueCode $codigo, ValidationResult $resultado, ?string $trecho = null): ProposalIssue
    {
        $this->assertTrue($resultado->has($codigo), "Faltou {$codigo->value}; veio: [".implode(', ', $this->codigos($resultado)).']');

        foreach ($resultado->issues as $problema) {
            if ($problema->code === $codigo) {
                if ($trecho !== null) {
                    $this->assertStringContainsString($trecho, $problema->message);
                }

                return $problema;
            }
        }

        $this->fail("Faltou {$codigo->value}.");
    }

    protected function assertNaoTem(IssueCode $codigo, ValidationResult $resultado): void
    {
        $this->assertFalse($resultado->has($codigo), "Não devia ter {$codigo->value}; veio: [".implode(', ', $this->codigos($resultado)).']');
    }

    protected function assertSemProblemas(ValidationResult $resultado): void
    {
        $this->assertSame([], $this->codigos($resultado), 'Não devia haver erro nem alerta.');
    }
}
