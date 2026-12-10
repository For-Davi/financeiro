<?php

namespace Tests\Feature\Telegram\Concerns;

use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Enums\AmountMode;
use App\Domain\Proposals\Proposal;
use App\Domain\Services\ValidationResult;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use App\Telegram\Formatters\Preview;
use App\Telegram\Formatters\PreviewFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Apoio dos testes do `PreviewFormatter` (F2-06): monta o preview de uma proposta e cria as
 * compras/recebimentos de exemplo. Só nomes fictícios.
 */
trait BuildsPreviews
{
    protected function prever(Proposal $proposta, ?ValidationResult $validacao = null): Preview
    {
        return (new PreviewFormatter)->format($proposta, $validacao ?? ValidationResult::of([]));
    }

    /** Junta as linhas esperadas com quebra de linha, para o teste mostrar a mensagem como ela sai. */
    protected function texto(string ...$linhas): string
    {
        return implode("\n", $linhas);
    }

    protected function devedor(string $nome = 'Beatriz'): Member
    {
        return Member::factory()->create(['name' => $nome]);
    }

    protected function origem(string $nome = 'Nubank'): Origin
    {
        return Origin::factory()->create(['name' => $nome]);
    }

    protected function categoria(string $nome = 'Mercado'): Category
    {
        return Category::factory()->create(['name' => $nome]);
    }

    /**
     * Uma compra: por padrão R$ 10 por parcela, à vista, 1ª parcela em 01/2027, comprada em 10/12/2026.
     */
    protected function compra(
        Member $devedor,
        string $valor = '10',
        int $parcelas = 1,
        AmountMode $modo = AmountMode::PerInstallment,
        ?Origin $origem = null,
        ?Category $categoria = null,
        ?string $descricao = null,
        string $periodo = '2027-01',
        string $data = '2026-12-10',
    ): NewMovements {
        return new NewMovements(
            Money::of($valor),
            $modo,
            $parcelas,
            Period::parse($periodo),
            CarbonImmutable::parse($data),
            $devedor->id,
            $origem?->id,
            $categoria?->id,
            $descricao,
        );
    }

    protected function recebimento(Member $devedor, string $valor = '300', string $periodo = '2026-12', string $data = '2026-12-10', ?string $descricao = null): NewReceipt
    {
        return new NewReceipt(Money::of($valor), Period::parse($periodo), CarbonImmutable::parse($data), $devedor->id, $descricao);
    }

    /** Arquiva direto no banco (`archived_at` não é preenchível em massa). */
    protected function arquivar(Model $entidade): void
    {
        $entidade->forceFill(['archived_at' => now()])->save();
    }
}
