<?php

namespace Database\Seeders;

use App\Domain\Enums\OriginKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\Receipt;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Dados FICTÍCIOS para desenvolvimento e demonstração (repositório público: nada real aqui).
 * Roda só de forma explícita: `php artisan db:seed --class=DemoSeeder`.
 *
 * 🔒 Trava: o banco `financeiro` vai receber os dados reais do legado (F1-06), então este
 * seeder recusa rodar fora de local/testing e recusa rodar se QUALQUER tabela de domínio
 * já tiver linhas (inclusive apagadas), para nunca misturar demonstração com dado real.
 *
 * O conjunto cobre de propósito os casos que o sistema precisa tratar: parcelas com arredondamento,
 * lançamento sem origem e sem categoria, entidade arquivada, dois "Ana" (nome ambíguo),
 * vencimentos 5 e 10 (ordem numérica), lançamento e recebimento apagados e pagamento a maior.
 */
class DemoSeeder extends Seeder
{
    /** Tabelas de domínio que precisam estar vazias. */
    private const TABELAS = ['members', 'categories', 'origins', 'movements', 'receipts'];

    public function run(): void
    {
        $this->garantirQueEhSeguro();

        DB::transaction(function (): void {
            [$fulano, $beatriz, $ciclano, $maria, $anaLima, $anaCosta] = $this->membros();
            [$mercado, $saude, $transporte, $lazer, $farmacia] = $this->categorias();
            [$nubank, $itau, $lote, $roxo] = $this->origens($beatriz, $fulano);

            $this->lancamentos(
                compact('fulano', 'beatriz', 'ciclano', 'maria', 'anaLima', 'anaCosta'),
                compact('mercado', 'saude', 'transporte', 'lazer', 'farmacia'),
                compact('nubank', 'itau', 'lote', 'roxo'),
            );
            $this->recebimentos($fulano, $beatriz, $maria);
        });

        $this->command?->info('Dados fictícios de demonstração criados.');
    }

    private function garantirQueEhSeguro(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'DemoSeeder só roda em ambiente local ou de testes (ambiente atual: '.app()->environment().').'
            );
        }

        foreach (self::TABELAS as $tabela) {
            if (DB::table($tabela)->exists()) {
                throw new RuntimeException(
                    "DemoSeeder recusado: a tabela {$tabela} já tem linhas. Ele só roda em banco de domínio vazio, "
                    .'para nunca misturar dados de demonstração com dados reais.'
                );
            }
        }
    }

    /** @return array{Member, Member, Member, Member, Member, Member} */
    private function membros(): array
    {
        $fulano = Member::factory()->withAliases('Ful')->create(['name' => 'Fulano']);
        $beatriz = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);
        $ciclano = Member::factory()->create(['name' => 'Ciclano']);
        $maria = Member::factory()->create(['name' => 'Maria']);
        // Duas "Ana": o NameResolver tem que pedir para escolher (PROJETO.md, regra 7.5).
        $anaLima = Member::factory()->create(['name' => 'Ana Lima']);
        $anaCosta = Member::factory()->create(['name' => 'Ana Costa']);
        Member::factory()->archived()->create(['name' => 'Beltrano']);

        return [$fulano, $beatriz, $ciclano, $maria, $anaLima, $anaCosta];
    }

    /** @return array{Category, Category, Category, Category, Category} */
    private function categorias(): array
    {
        $categorias = array_map(
            fn (string $nome): Category => Category::factory()->create(['name' => $nome]),
            ['Mercado', 'Saúde', 'Transporte', 'Lazer', 'Farmácia'],
        );
        Category::factory()->archived()->create(['name' => 'Antiga']);

        return $categorias;
    }

    /** @return array{Origin, Origin, Origin, Origin} */
    private function origens(Member $titularDoCartao, Member $titularDoArquivado): array
    {
        $nubank = Origin::factory()->for($titularDoCartao)->create([
            'name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10,
        ]);
        // Vencimento 5 e 10: a ordenação tem que ser numérica (no legado, "10" vinha antes de "5").
        $itau = Origin::factory()->bank()->create(['name' => 'Itaú', 'payday' => 5]);
        $lote = Origin::factory()->batch()->create(['name' => 'Lote Dezembro']);
        $roxo = Origin::factory()->for($titularDoArquivado)->archived()->create([
            'name' => 'Cartão Roxo', 'kind' => OriginKind::Card, 'payday' => 28,
        ]);

        return [$nubank, $itau, $lote, $roxo];
    }

    /**
     * @param  array<string, Member>  $m
     * @param  array<string, Category>  $c
     * @param  array<string, Origin>  $o
     */
    private function lancamentos(array $m, array $c, array $o): void
    {
        // O exemplo da seção 8.4: R$ 10 para a Beatriz no Nubank, pagar em janeiro/2027, compra em 10/12/2026.
        Movement::factory()->for($m['beatriz'])->for($o['nubank'])->for($c['mercado'])->create([
            'value' => '10.00', 'date_buy' => '2026-12-10', 'period' => '2027-01',
            'description' => 'Compra de exemplo',
        ]);

        // "3x de 150 pra beatriz no nubank, categoria mercado": 3 parcelas de 150,00 a partir de janeiro/2027.
        Movement::factory()->installments(3, '2027-01')
            ->for($m['beatriz'])->for($o['nubank'])->for($c['mercado'])
            ->state(['value' => '150.00', 'date_buy' => '2026-12-05', 'description' => 'Compra parcelada de exemplo'])
            ->create();

        // "300 em 3x pro fulano no itaú a partir de fevereiro": 3 parcelas de 100,00.
        Movement::factory()->installments(3, '2027-02')
            ->for($m['fulano'])->for($o['itau'])->for($c['saude'])
            ->state(['value' => '100.00', 'date_buy' => '2026-12-08', 'description' => 'Consulta (exemplo)'])
            ->create();

        // 100,00 em 3x: arredonda para baixo e a ÚLTIMA parcela absorve a diferença (regra 7.3).
        $grupo = (string) Str::uuid();
        foreach (['33.33', '33.33', '33.34'] as $i => $valor) {
            Movement::factory()
                ->installment($i + 1, 3, '2026-12', $grupo)
                ->for($m['maria'])->for($o['itau'])->for($c['farmacia'])
                ->create(['value' => $valor, 'date_buy' => '2026-11-20', 'description' => 'Remédio (exemplo)']);
        }

        Movement::factory()->for($m['fulano'])->for($o['nubank'])->for($c['transporte'])->create([
            'value' => '250.00', 'date_buy' => '2026-12-01', 'period' => '2026-12', 'description' => 'Passagem (exemplo)',
        ]);

        // Sem origem e sem categoria: existem no legado e o PDF antigo escondia da listagem.
        Movement::factory()->withoutOrigin()->withoutCategory()->for($m['ciclano'])->create([
            'value' => '80.00', 'date_buy' => '2026-11-15', 'period' => '2026-12', 'description' => 'Lançamento sem origem',
        ]);

        Movement::factory()->for($m['anaLima'])->for($o['lote'])->for($c['lazer'])->create([
            'value' => '45.90', 'date_buy' => '2026-12-02', 'period' => '2026-12', 'description' => 'Ingresso (exemplo)',
        ]);

        // Origem arquivada que continua em uso (RESTRICT: só arquiva, nunca exclui).
        Movement::factory()->for($m['fulano'])->for($o['roxo'])->for($c['mercado'])->create([
            'value' => '60.00', 'date_buy' => '2026-10-20', 'period' => '2026-11', 'description' => 'Compra antiga',
        ]);

        // Apagado (soft delete): some das consultas, mas continua no banco para o /desfazer.
        Movement::factory()->deleted()->for($m['anaCosta'])->for($o['lote'])->for($c['lazer'])->create([
            'value' => '30.00', 'date_buy' => '2026-12-03', 'period' => '2026-12', 'description' => 'Lançamento apagado',
        ]);
    }

    private function recebimentos(Member $fulano, Member $beatriz, Member $maria): void
    {
        Receipt::factory()->for($fulano)->create([
            'value' => '100.00', 'period' => '2026-12', 'date_receipt' => '2026-12-05', 'description' => 'Pix parcial',
        ]);
        Receipt::factory()->for($beatriz)->create([
            'value' => '5.00', 'period' => '2027-01', 'date_receipt' => '2026-12-09', 'description' => null,
        ]);
        // Pagamento a maior: o saldo de Fulano em 2027-02 fica NEGATIVO (pagou 400, devia 100).
        Receipt::factory()->for($fulano)->create([
            'value' => '400.00', 'period' => '2027-02', 'date_receipt' => '2026-12-09', 'description' => 'Adiantamento',
        ]);
        Receipt::factory()->deleted()->for($maria)->create([
            'value' => '10.00', 'period' => '2026-12', 'date_receipt' => '2026-12-06', 'description' => 'Recebimento apagado',
        ]);
    }
}
