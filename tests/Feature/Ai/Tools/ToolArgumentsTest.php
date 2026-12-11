<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\ToolInputException;
use App\Domain\Enums\EntityKind;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\MovementOrder;
use App\Domain\Queries\ReceiptFilter;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

/**
 * Argumentos que o modelo manda → tipos de domínio (F3-03). O que não se entende vira erro em português,
 * nunca palpite. Roda no banco financeiro_test (ver a trava em Tests\TestCase). Só nomes fictícios.
 */
class ToolArgumentsTest extends TestCase
{
    use RefreshDatabase;

    private ToolArguments $args;

    protected function setUp(): void
    {
        parent::setUp();

        $this->args = app(ToolArguments::class);
    }

    /** @param  array<string, mixed>  $argumentos */
    private function req(array $argumentos): Request
    {
        return new Request($argumentos);
    }

    private function erroAoResolver(string $nome, EntityKind $tipo = EntityKind::Member): string
    {
        try {
            $this->args->entity($this->req(['member' => $nome]), 'member', $tipo);
            $this->fail('deveria recusar');
        } catch (ToolInputException $e) {
            return $e->getMessage();
        }
    }

    // ── entidades ──────────────────────────────────────────────────────────────

    public function test_nome_exato_ignora_acento_e_caixa_e_devolve_id_e_nome(): void
    {
        $jose = Member::factory()->create(['name' => 'José']);

        $this->assertSame([$jose->id, 'José'], $this->args->entity($this->req(['member' => '  JOSE ']), 'member', EntityKind::Member));
    }

    public function test_apelido_tambem_resolve(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz', 'aliases' => ['Bia']]);

        $this->assertSame($bia->id, $this->args->entity($this->req(['member' => 'bia']), 'member', EntityKind::Member)[0]);
    }

    public function test_id_so_com_digitos_vale_como_id_mesmo_de_arquivado(): void
    {
        $velho = Member::factory()->archived()->create(['name' => 'Antigo']);

        $this->assertSame([$velho->id, 'Antigo'], $this->args->entity($this->req(['member' => (string) $velho->id]), 'member', EntityKind::Member));
        $this->assertSame($velho->id, $this->args->entity($this->req(['member' => $velho->id]), 'member', EntityKind::Member)[0], 'número JSON também');
    }

    public function test_cadastro_arquivado_e_achado_pelo_nome(): void
    {
        $velho = Member::factory()->archived()->create(['name' => 'Antigo']);

        $this->assertSame($velho->id, $this->args->entity($this->req(['member' => 'antigo']), 'member', EntityKind::Member)[0]);
    }

    public function test_origem_e_categoria_resolvem_pelos_proprios_cadastros(): void
    {
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $mercado = Category::factory()->create(['name' => 'Mercado']);

        $this->assertSame($nubank->id, $this->args->entity($this->req(['origin' => 'nubank']), 'origin', EntityKind::Origin)[0]);
        $this->assertSame($mercado->id, $this->args->entity($this->req(['category' => 'MERCADO']), 'category', EntityKind::Category)[0]);
    }

    public function test_argumento_ausente_ou_em_branco_e_ignorado(): void
    {
        $this->assertNull($this->args->entity($this->req([]), 'member', EntityKind::Member));
        $this->assertNull($this->args->entity($this->req(['member' => '   ']), 'member', EntityKind::Member));
        $this->assertNull($this->args->entity($this->req(['member' => null]), 'member', EntityKind::Member));
    }

    public function test_id_que_nao_existe_e_recusado(): void
    {
        $this->assertSame(
            'Não existe devedor com o id 999. Use find_entities para achar pelo nome.',
            $this->erroAoResolver('999'),
        );
    }

    public function test_nome_inexistente_manda_conferir_e_oferecer_criar(): void
    {
        Member::factory()->create(['name' => 'Beatriz']);

        $erro = $this->erroAoResolver('Zacarias');

        $this->assertStringContainsString('Não achei devedor chamado "Zacarias"', $erro);
        $this->assertStringContainsString('find_entities', $erro);
        $this->assertStringContainsString('ofereça criar', $erro);
    }

    public function test_nome_repetido_lista_os_dois_com_id_e_manda_perguntar(): void
    {
        $a = Member::factory()->create(['name' => 'Ana']);
        $b = Member::factory()->create(['name' => 'Ana']);

        $erro = $this->erroAoResolver('ana');

        $this->assertStringContainsString('Mais de um cadastro de devedor se chama "ana"', $erro);
        $this->assertStringContainsString("#{$a->id} Ana", $erro);
        $this->assertStringContainsString("#{$b->id} Ana", $erro);
        $this->assertStringContainsString('Pergunte ao usuário', $erro);
    }

    public function test_nome_so_parecido_nunca_e_escolhido_sozinho(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);

        $erro = $this->erroAoResolver('beatris');

        $this->assertStringContainsString('Não achei devedor chamado exatamente "beatris"', $erro);
        $this->assertStringContainsString("Parecidos: #{$bia->id} Beatriz", $erro);
        $this->assertStringContainsString('Confirme com o usuário', $erro);
    }

    public function test_parecido_arquivado_vem_marcado(): void
    {
        Member::factory()->archived()->create(['name' => 'Beatriz']);

        $this->assertStringContainsString('Beatriz (arquivado)', $this->erroAoResolver('beatris'));
    }

    // ── período, data, valor, enum, limite ─────────────────────────────────────

    public function test_periodo_aceita_os_dois_formatos(): void
    {
        $this->assertSame('2027-01', $this->args->period($this->req(['period_from' => '2027-01']), 'period_from')->value());
        $this->assertSame('2027-01', $this->args->period($this->req(['period_from' => '01/2027']), 'period_from')->value());
        $this->assertNull($this->args->period($this->req([]), 'period_from'));
    }

    public function test_periodo_data_e_valor_ilegiveis_citam_o_campo(): void
    {
        foreach ([
            ['period', 'period_from', 'banana'],
            ['date', 'date_buy_from', '31/02/2027'],
            ['money', 'min_value', '10,555'],
        ] as [$metodo, $campo, $valor]) {
            try {
                $this->args->{$metodo}($this->req([$campo => $valor]), $campo);
                $this->fail("{$campo} deveria ser recusado");
            } catch (ToolInputException $e) {
                $this->assertStringStartsWith("{$campo}: ", $e->getMessage());
            }
        }
    }

    public function test_data_e_valor_validos(): void
    {
        $this->assertSame('2026-12-10', $this->args->date($this->req(['d' => '10/12/2026']), 'd')->format('Y-m-d'));
        $this->assertSame('1250.50', $this->args->money($this->req(['v' => 'R$ 1.250,50']), 'v')->amount());
        $this->assertSame('10.50', $this->args->money($this->req(['v' => 10.5]), 'v')->amount(), 'número JSON também');
    }

    public function test_enum_valido_ausente_e_invalido(): void
    {
        $this->assertSame(MovementOrder::ValueDesc, $this->args->enum($this->req(['order' => 'value_desc']), 'order', MovementOrder::class));
        $this->assertNull($this->args->enum($this->req([]), 'order', MovementOrder::class));

        $this->expectException(ToolInputException::class);
        $this->expectExceptionMessage('order deve ser um destes: period_asc, period_desc, date_buy_asc, date_buy_desc, value_asc, value_desc.');

        $this->args->enum($this->req(['order' => 'aleatoria']), 'order', MovementOrder::class);
    }

    public function test_limite_usa_o_padrao_e_fica_dentro_da_faixa(): void
    {
        $this->assertSame(25, $this->args->limit($this->req([]), 25, 100));
        $this->assertSame(10, $this->args->limit($this->req(['limit' => 10]), 25, 100));
        $this->assertSame(1, $this->args->limit($this->req(['limit' => 0]), 25, 100));
        $this->assertSame(1, $this->args->limit($this->req(['limit' => -3]), 25, 100));
        $this->assertSame(100, $this->args->limit($this->req(['limit' => 5000]), 25, 100));
    }

    // ── filtros completos ──────────────────────────────────────────────────────

    public function test_filtro_de_lancamentos_monta_o_dominio_e_conta_o_que_foi_aplicado(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $mercado = Category::factory()->create(['name' => 'Mercado']);

        $parsed = $this->args->movementFilter($this->req([
            'member' => 'beatriz', 'origin' => 'nubank', 'category' => 'mercado',
            'period_from' => '2027-01', 'period_to' => '2027-02',
            'date_buy_from' => '10/12/2026', 'date_buy_to' => '11/12/2026',
            'min_value' => '10,00', 'max_value' => 'R$ 20,00', 'text' => '  tênis  ',
        ]));

        $filtro = $parsed->filter;
        $this->assertInstanceOf(MovementFilter::class, $filtro);
        $this->assertSame([$bia->id, $nubank->id, $mercado->id], [$filtro->memberId, $filtro->originId, $filtro->categoryId]);
        $this->assertSame(['2027-01', '2027-02'], [$filtro->periodFrom->value(), $filtro->periodTo->value()]);
        $this->assertSame('tênis', $filtro->text);

        $this->assertSame([
            "devedor: Beatriz (#{$bia->id})",
            "origem: Nubank (#{$nubank->id})",
            "categoria: Mercado (#{$mercado->id})",
            'competência de 01/2027 a 02/2027',
            'data da compra de 10/12/2026 a 11/12/2026',
            'valor por parcela de R$ 10,00 a R$ 20,00',
            'descrição contém "tênis"',
        ], $parsed->applied);
    }

    public function test_filtro_vazio_nao_aplica_nada(): void
    {
        $parsed = $this->args->movementFilter($this->req([]));

        $this->assertSame([], $parsed->applied);
        $this->assertEquals(new MovementFilter, $parsed->filter);
    }

    public function test_intervalos_de_um_lado_so_ou_de_um_dia_so_sao_descritos(): void
    {
        $this->assertSame(['competência a partir de 01/2027'], $this->args->movementFilter($this->req(['period_from' => '2027-01']))->applied);
        $this->assertSame(['competência até 01/2027'], $this->args->movementFilter($this->req(['period_to' => '2027-01']))->applied);
        $this->assertSame(['competência 01/2027'], $this->args->movementFilter($this->req(['period_from' => '2027-01', 'period_to' => '2027-01']))->applied);
    }

    public function test_intervalo_invertido_e_recusado_pelo_dominio(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A competência inicial vem depois da final.');

        $this->args->movementFilter($this->req(['period_from' => '2027-03', 'period_to' => '2027-01']));
    }

    public function test_grupo_que_nao_e_uuid_e_recusado(): void
    {
        $this->expectException(ToolInputException::class);
        $this->expectExceptionMessage('installment_group deve ser o id (uuid)');

        $this->args->movementFilter($this->req(['installment_group' => 'tenis']));
    }

    public function test_filtro_de_recebimentos(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz']);

        $parsed = $this->args->receiptFilter($this->req([
            'member' => 'Beatriz', 'date_from' => '01/03/2027', 'date_to' => '31/03/2027', 'min_value' => '100',
        ]));

        $this->assertInstanceOf(ReceiptFilter::class, $parsed->filter);
        $this->assertSame($bia->id, $parsed->filter->memberId);
        $this->assertSame([
            "devedor: Beatriz (#{$bia->id})",
            'data do recebimento de 01/03/2027 a 31/03/2027',
            'valor a partir de R$ 100,00',
        ], $parsed->applied);
    }
}
