<?php

namespace Tests\Feature\Legacy\Concerns;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Legado de mentira para os testes da importação (F1-06/F1-07) e da conciliação (F1-08).
 *
 * A conexão `legacy` é apontada para o próprio financeiro_test com o prefixo `legacy_`, então as
 * tabelas `legacy_members` etc. simulam o dump (com colunas de texto onde o legado antigo guardava
 * formatos velhos). Nenhum teste lê ou escreve o banco de staging real (dalle_cost_legacy).
 * Só nomes e valores fictícios.
 *
 * Chame `prepararLegadoFalso()` no setUp e `apagarLegadoFalso()` no tearDown.
 */
trait FakesLegacyDatabase
{
    private const TS = '2025-09-01 12:30:00';

    private const GRUPO = '3f2b8c1e-9a4d-4e6b-8c7f-1d2e3f4a5b6c';

    private const TABELAS = ['receipts', 'movements', 'origins', 'categories', 'members'];

    private function prepararLegadoFalso(): void
    {
        $padrao = config('database.default');
        config(['database.connections.legacy' => array_merge(
            config("database.connections.{$padrao}"),
            ['prefix' => 'legacy_'],
        )]);
        DB::purge('legacy');

        // Trava: estes testes só podem escrever no banco de testes, nunca no staging real.
        $this->assertSame('financeiro_test', DB::connection('legacy')->getDatabaseName());

        $this->criarTabelasDoLegado();
    }

    private function apagarLegadoFalso(): void
    {
        foreach (self::TABELAS as $tabela) {
            Schema::connection('legacy')->dropIfExists($tabela);
        }
        DB::purge('legacy');
    }

    private function criarTabelasDoLegado(): void
    {
        $schema = Schema::connection('legacy');

        foreach (self::TABELAS as $tabela) {
            $schema->dropIfExists($tabela);
        }

        $schema->create('members', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        $schema->create('origins', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('payday');
            $t->unsignedBigInteger('member_id')->nullable();
            $t->timestamps();
        });
        // Datas como texto: simulam também o formato antigo d/m/Y e valores inválidos.
        $schema->create('movements', function (Blueprint $t) {
            $t->id();
            $t->char('group_id', 36)->nullable();
            $t->decimal('value', 15, 2);
            $t->string('date_buy')->nullable();
            $t->string('period');
            $t->unsignedBigInteger('member_id')->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            $t->unsignedBigInteger('origin_id')->nullable();
            $t->longText('description')->nullable();
            $t->string('installment')->nullable();
            $t->timestamps();
        });
        $schema->create('receipts', function (Blueprint $t) {
            $t->id();
            $t->decimal('value', 15, 2);
            $t->string('period');
            $t->string('date_receipt')->nullable();
            $t->unsignedBigInteger('member_id')->nullable();
            $t->timestamps();
        });
    }

    private function legado(string $tabela): Builder
    {
        return DB::connection('legacy')->table($tabela);
    }

    /** @param  list<array<string, mixed>>  $linhas */
    private function inserir(string $tabela, array $linhas): void
    {
        $this->legado($tabela)->insert(array_map(
            fn (array $linha): array => $linha + ['created_at' => self::TS, 'updated_at' => self::TS],
            $linhas,
        ));
    }

    /** @param  array<string, mixed>  $extra */
    private function movimento(int $id, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'group_id' => null, 'value' => '10.00', 'date_buy' => '2026-12-10', 'period' => '2027-01',
            'member_id' => null, 'category_id' => null, 'origin_id' => null, 'description' => null, 'installment' => null,
        ];
    }

    /** Cenário limpo: IDs com buracos, parcelas com grupo, lançamento sem origem/categoria. */
    private function cenarioBasico(): void
    {
        $this->inserir('members', [
            ['id' => 1, 'name' => 'Fulano'], ['id' => 2, 'name' => 'Beatriz'], ['id' => 7, 'name' => 'Maria'],
        ]);
        $this->inserir('categories', [['id' => 1, 'name' => 'Mercado'], ['id' => 4, 'name' => 'Saúde']]);
        $this->inserir('origins', [
            ['id' => 1, 'name' => 'Nubank', 'payday' => '10', 'member_id' => 2],
            ['id' => 3, 'name' => 'Itaú', 'payday' => '5', 'member_id' => null],
        ]);
        $this->inserir('movements', [
            $this->movimento(1, ['group_id' => self::GRUPO, 'value' => '100.00', 'date_buy' => '2026-12-08', 'period' => '2027-02',
                'member_id' => 1, 'origin_id' => 3, 'category_id' => 4, 'description' => 'Consulta', 'installment' => '1/3']),
            $this->movimento(2, ['group_id' => self::GRUPO, 'value' => '100.00', 'date_buy' => '2026-12-08', 'period' => '2027-03',
                'member_id' => 1, 'origin_id' => 3, 'category_id' => 4, 'description' => 'Consulta', 'installment' => '2/3']),
            $this->movimento(3, ['group_id' => self::GRUPO, 'value' => '100.00', 'date_buy' => '2026-12-08', 'period' => '2027-04',
                'member_id' => 1, 'origin_id' => 3, 'category_id' => 4, 'description' => 'Consulta', 'installment' => '3/3']),
            $this->movimento(5, ['value' => '10.00', 'member_id' => 2, 'origin_id' => 1, 'category_id' => 1,
                'description' => 'Compra de exemplo', 'installment' => '1/1']),
            $this->movimento(9, ['value' => '80.00', 'date_buy' => '2026-11-15', 'period' => '2026-12', 'member_id' => 7]),
        ]);
        $this->inserir('receipts', [
            ['id' => 1, 'value' => '100.00', 'period' => '2026-12', 'date_receipt' => '2026-12-05', 'member_id' => 1],
            ['id' => 8, 'value' => '5.00', 'period' => '2027-01', 'date_receipt' => '2026-12-09', 'member_id' => 2],
        ]);
    }
}
