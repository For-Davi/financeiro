<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\EntityChange;
use App\Domain\Actions\NewEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Criação de devedor, origem e categoria (F2-03; PROJETO.md, 7, regra 5). Roda no banco financeiro_test. Só nomes fictícios. */
class CreateEntityTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private CreateEntity $create;

    protected function setUp(): void
    {
        parent::setUp();

        $this->create = app(CreateEntity::class);
    }

    private function assertRecusada(NewEntity $nova, string $trecho): void
    {
        $antes = $this->estadoDasEntidades();

        try {
            $this->create->handle($nova);
            $this->fail('A criação deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDasEntidades(), 'nada pode ter sido gravado');
    }

    // ── devedor ────────────────────────────────────────────────────────────────

    public function test_cria_devedor_sem_apelidos(): void
    {
        $mudanca = $this->create->handle(NewEntity::member('Beatriz'));
        $membro = Member::query()->findOrFail($mudanca->id);

        $this->assertSame('Beatriz', $membro->name);
        $this->assertNull($membro->aliases);
        $this->assertNull($membro->archived_at);
        $this->assertSame(EntityKind::Member, $mudanca->kind);
        $this->assertNull($mudanca->before);
        $this->assertSame(['name' => 'Beatriz', 'aliases' => null, 'archived_at' => null], $mudanca->after);
    }

    public function test_cria_devedor_com_apelidos(): void
    {
        $mudanca = $this->create->handle(NewEntity::member('Beatriz Souza', ['Bia', 'Bea']));

        $this->assertSame(['Bia', 'Bea'], Member::query()->findOrFail($mudanca->id)->aliases);
        $this->assertSame(['Bia', 'Bea'], $mudanca->after['aliases']);
    }

    public function test_o_nome_e_gravado_limpo_e_com_o_acento_de_quem_digitou(): void
    {
        $mudanca = $this->create->handle(NewEntity::member("  José \u{00A0} d'Ávila  "));

        $this->assertSame("José d'Ávila", Member::query()->findOrFail($mudanca->id)->name);
    }

    public function test_apelido_igual_ao_nome_e_descartado_e_o_resto_fica(): void
    {
        $mudanca = $this->create->handle(NewEntity::member('José', ['jose', 'Zé']));

        $this->assertSame(['Zé'], Member::query()->findOrFail($mudanca->id)->aliases);
    }

    public function test_so_apelidos_repetidos_ou_vazios_nao_deixam_lista_vazia_no_banco(): void
    {
        $mudanca = $this->create->handle(NewEntity::member('José', ['jose', '  ']));

        $this->assertNull(Member::query()->findOrFail($mudanca->id)->aliases);
    }

    // ── origem ─────────────────────────────────────────────────────────────────

    public function test_cria_origem_completa(): void
    {
        $titular = Member::factory()->create();

        $mudanca = $this->create->handle(NewEntity::origin('Nubank', OriginKind::Card, payday: 10, memberId: $titular->id));
        $origem = Origin::query()->findOrFail($mudanca->id);

        $this->assertSame('Nubank', $origem->name);
        $this->assertSame(OriginKind::Card, $origem->kind);
        $this->assertSame(10, $origem->payday);
        $this->assertSame($titular->id, $origem->member_id);
        $this->assertSame(EntityKind::Origin, $mudanca->kind);
        $this->assertNull($mudanca->before);
        $this->assertSame([
            'name' => 'Nubank',
            'kind' => 'card',
            'payday' => 10,
            'member_id' => $titular->id,
            'archived_at' => null,
        ], $mudanca->after);
    }

    public function test_origem_so_com_o_nome_fica_como_outro_sem_vencimento_nem_titular(): void
    {
        $mudanca = $this->create->handle(NewEntity::origin('Caixa'));
        $origem = Origin::query()->findOrFail($mudanca->id);

        $this->assertSame(OriginKind::Other, $origem->kind);
        $this->assertNull($origem->payday);
        $this->assertNull($origem->member_id);
    }

    public function test_lote_nao_precisa_de_vencimento(): void
    {
        $mudanca = $this->create->handle(NewEntity::origin('Lote 7', OriginKind::Batch));

        $this->assertSame(OriginKind::Batch, Origin::query()->findOrFail($mudanca->id)->kind);
    }

    public function test_vencimento_vai_de_1_a_31(): void
    {
        $primeiro = $this->create->handle(NewEntity::origin('Cartão A', OriginKind::Card, payday: 1));
        $ultimo = $this->create->handle(NewEntity::origin('Cartão B', OriginKind::Card, payday: 31));

        $this->assertSame(1, Origin::query()->findOrFail($primeiro->id)->payday);
        $this->assertSame(31, Origin::query()->findOrFail($ultimo->id)->payday);
    }

    public function test_vencimento_fora_de_1_a_31_e_recusado(): void
    {
        $this->assertRecusada(NewEntity::origin('Cartão A', OriginKind::Card, payday: 0), 'O dia de vencimento deve ficar entre 1 e 31.');
        $this->assertRecusada(NewEntity::origin('Cartão A', OriginKind::Card, payday: 32), 'O dia de vencimento deve ficar entre 1 e 31.');
        $this->assertRecusada(NewEntity::origin('Cartão A', OriginKind::Card, payday: -5), 'entre 1 e 31');
    }

    public function test_titular_inexistente_ou_arquivado_e_recusado(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ana']);

        $this->assertRecusada(NewEntity::origin('Nubank', memberId: 999_999), 'Devedor #999999 não existe.');
        $this->assertRecusada(NewEntity::origin('Nubank', memberId: $arquivado->id), 'Devedor «Ana» está arquivado.');
    }

    // ── categoria ──────────────────────────────────────────────────────────────

    public function test_cria_categoria(): void
    {
        $mudanca = $this->create->handle(NewEntity::category('Mercado'));

        $this->assertSame('Mercado', Category::query()->findOrFail($mudanca->id)->name);
        $this->assertSame(EntityKind::Category, $mudanca->kind);
        $this->assertSame(['name' => 'Mercado', 'archived_at' => null], $mudanca->after);
    }

    // ── nome ───────────────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_cria_uma_so_linha_do_tipo_pedido(EntityKind $kind): void
    {
        $mudanca = $this->create->handle($this->novaEntidade($kind, 'Algum nome'));
        $estado = $this->estadoDasEntidades();

        $this->assertSame($kind, $mudanca->kind);
        $this->assertCount(1, $estado[$kind->value]);

        foreach (EntityKind::cases() as $outro) {
            if ($outro !== $kind) {
                $this->assertSame([], $estado[$outro->value], "não pode criar {$outro->value}");
            }
        }
    }

    #[DataProvider('tipos')]
    public function test_devolve_o_depois_igual_ao_banco(EntityKind $kind): void
    {
        $mudanca = $this->create->handle($this->novaEntidade($kind, 'Algum nome'));

        $this->assertSame(EntityChange::snapshot($kind->modelClass()::query()->findOrFail($mudanca->id)), $mudanca->after);
    }

    #[DataProvider('tipos')]
    public function test_nome_vazio_ou_so_pontuacao_e_recusado(EntityKind $kind): void
    {
        $this->assertRecusada($this->novaEntidade($kind, ''), 'Informe o nome.');
        $this->assertRecusada($this->novaEntidade($kind, '   '), 'Informe o nome.');
        $this->assertRecusada($this->novaEntidade($kind, '!!!'), 'precisa ter letras ou números');
    }

    #[DataProvider('tipos')]
    public function test_nome_de_120_caracteres_cabe_e_de_121_nao(EntityKind $kind): void
    {
        $this->assertRecusada($this->novaEntidade($kind, str_repeat('a', 121)), 'no máximo 120 caracteres');

        $mudanca = $this->create->handle($this->novaEntidade($kind, str_repeat('a', 120)));

        $this->assertSame(str_repeat('a', 120), $mudanca->after['name']);
    }

    // ── nome já em uso ─────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_nome_de_outra_entidade_ativa_do_mesmo_tipo_e_recusado_ignorando_caixa_acento_e_pontuacao(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú-PJ']);
        $label = $kind->label();

        $this->assertRecusada($this->novaEntidade($kind, 'Itaú-PJ'), "já existe {$label} «Itaú-PJ» com esse nome.");
        $this->assertRecusada($this->novaEntidade($kind, 'ITAU pj'), "já existe {$label} «Itaú-PJ» com esse nome.");
        $this->assertRecusada($this->novaEntidade($kind, '  itaú   PJ  '), 'com esse nome');
    }

    #[DataProvider('tipos')]
    public function test_a_mensagem_diz_qual_e_o_nome_recusado(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);

        $this->assertRecusada($this->novaEntidade($kind, 'ITAU'), '«ITAU» não pode ser usado');
    }

    #[DataProvider('tipos')]
    public function test_nome_de_entidade_arquivada_nao_bloqueia(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);

        $mudanca = $this->create->handle($this->novaEntidade($kind, 'Itaú'));

        $this->assertSame('Itaú', $mudanca->after['name']);
    }

    #[DataProvider('tipos')]
    public function test_nome_so_parecido_nao_bloqueia(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->assertSame('Nu Bank', $this->create->handle($this->novaEntidade($kind, 'Nu Bank'))->after['name']);
    }

    #[DataProvider('tipos')]
    public function test_quando_ja_ha_dois_iguais_no_banco_continua_recusando(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Repetido']);
        $this->criarEntidade($kind, ['name' => 'repetido']);

        $this->assertRecusada($this->novaEntidade($kind, 'REPETIDO'), 'já existe');
    }

    public function test_o_mesmo_nome_em_tipos_diferentes_e_permitido(): void
    {
        $this->create->handle(NewEntity::category('Nubank'));
        $this->create->handle(NewEntity::origin('Nubank'));
        $this->create->handle(NewEntity::member('Nubank'));

        $estado = $this->estadoDasEntidades();

        $this->assertCount(1, $estado['category']);
        $this->assertCount(1, $estado['origin']);
        $this->assertCount(1, $estado['member']);
    }

    public function test_primeiro_nome_de_alguem_com_sobrenome_e_permitido_nos_dois_sentidos(): void
    {
        $this->create->handle(NewEntity::member('Ana Paula'));
        $this->create->handle(NewEntity::member('Ana'));
        $this->create->handle(NewEntity::member('Maria'));
        $this->create->handle(NewEntity::member('Maria Clara'));

        $this->assertCount(4, Member::query()->get());
    }

    // ── apelidos ───────────────────────────────────────────────────────────────

    public function test_nome_igual_ao_apelido_de_outro_devedor_e_recusado(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);

        $this->assertRecusada(NewEntity::member('bia'), 'já existe devedor «Beatriz Souza» com esse apelido.');
    }

    public function test_apelido_igual_ao_nome_de_outro_devedor_e_recusado(): void
    {
        Member::factory()->create(['name' => 'Bea']);

        $this->assertRecusada(NewEntity::member('Beatriz', ['BEA']), '«BEA» não pode ser usado: já existe devedor «Bea» com esse nome.');
    }

    public function test_apelido_igual_ao_apelido_de_outro_devedor_e_recusado_e_o_devedor_nao_e_criado(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);

        $this->assertRecusada(NewEntity::member('Biatriz', ['Bi', 'Bia']), 'já existe devedor «Beatriz Souza» com esse apelido.');
    }

    public function test_apelido_de_devedor_arquivado_nao_bloqueia(): void
    {
        Member::factory()->archived()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);

        $mudanca = $this->create->handle(NewEntity::member('Beatriz Lima', ['Bia']));

        $this->assertSame(['Bia'], $mudanca->after['aliases']);
    }

    public function test_apelido_invalido_e_recusado(): void
    {
        $this->assertRecusada(NewEntity::member('Beatriz', ['!!']), 'O apelido «!!» precisa ter letras ou números.');
        $this->assertRecusada(NewEntity::member('Beatriz', [str_repeat('a', 121)]), 'O apelido pode ter no máximo 120 caracteres.');
    }

    public function test_os_apelidos_nao_conflitam_com_origens_nem_categorias(): void
    {
        $this->criarEntidade(EntityKind::Origin, ['name' => 'Bia']);
        $this->criarEntidade(EntityKind::Category, ['name' => 'Bia']);

        $mudanca = $this->create->handle(NewEntity::member('Beatriz', ['Bia']));

        $this->assertSame(['Bia'], $mudanca->after['aliases']);
    }
}
