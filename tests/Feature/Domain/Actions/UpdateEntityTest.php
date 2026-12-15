<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\UpdateEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/**
 * Editar o cadastro inteiro de um devedor, uma origem ou uma categoria (F6-06). Roda no banco financeiro_test.
 * Só nomes fictícios.
 */
class UpdateEntityTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private UpdateEntity $update;

    protected function setUp(): void
    {
        parent::setUp();

        $this->update = app(UpdateEntity::class);
    }

    private function assertRecusado(int $id, NewEntity $desejado, string $trecho): void
    {
        $antes = $this->estadoDasEntidades();

        try {
            $this->update->handle($id, $desejado);
            $this->fail('A edição deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDasEntidades(), 'nada pode ter mudado');
    }

    /** O pedido que repete o que está gravado: nenhuma mudança. */
    private function igualAoAtual(Model $entidade): NewEntity
    {
        return match (true) {
            $entidade instanceof Member => NewEntity::member($entidade->name, $entidade->aliases ?? []),
            $entidade instanceof Origin => NewEntity::origin($entidade->name, $entidade->kind, $entidade->payday, $entidade->member_id),
            default => NewEntity::category($entidade->name),
        };
    }

    private function nomeNoBanco(EntityKind $kind, int $id): string
    {
        return $kind->modelClass()::query()->findOrFail($id)->name;
    }

    // ── o que muda ─────────────────────────────────────────────────────────────

    public function test_edita_o_devedor_e_devolve_antes_e_depois(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $mudanca = $this->update->handle($devedor->id, NewEntity::member('  Beatriz   Souza ', ['Bibi', ' Bea  ']));

        $this->assertNotNull($mudanca);
        $this->assertSame(EntityKind::Member, $mudanca->kind);
        $this->assertSame($devedor->id, $mudanca->id);
        $this->assertSame(['Bia'], $mudanca->before['aliases']);
        $this->assertSame(['Bibi', 'Bea'], $mudanca->after['aliases']);
        $this->assertSame(['aliases', 'name'], $this->camposAlterados($mudanca));

        $gravado = Member::query()->findOrFail($devedor->id);
        $this->assertSame('Beatriz Souza', $gravado->name);
        $this->assertSame(['Bibi', 'Bea'], $gravado->aliases);
    }

    public function test_devedor_sem_apelidos_fica_com_null_no_banco_e_nao_com_lista_vazia(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $mudanca = $this->update->handle($devedor->id, NewEntity::member('Beatriz'));

        $this->assertNotNull($mudanca);
        $this->assertSame(['aliases'], $this->camposAlterados($mudanca));
        $this->assertNull($mudanca->after['aliases']);
        $this->assertNull(DB::table('members')->where('id', $devedor->id)->value('aliases'));
    }

    public function test_trocar_a_ordem_dos_apelidos_e_uma_mudanca(): void
    {
        $devedor = Member::factory()->withAliases('Bia', 'Bibi')->create(['name' => 'Beatriz']);

        $mudanca = $this->update->handle($devedor->id, NewEntity::member('Beatriz', ['Bibi', 'Bia']));

        $this->assertNotNull($mudanca);
        $this->assertSame(['Bibi', 'Bia'], Member::query()->findOrFail($devedor->id)->aliases);
    }

    public function test_edita_a_origem_inteira(): void
    {
        $antigo = Member::factory()->create(['name' => 'Fulano']);
        $novo = Member::factory()->create(['name' => 'Beatriz']);
        $origem = Origin::factory()->for($antigo)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $mudanca = $this->update->handle($origem->id, NewEntity::origin('Nu Pagamentos', OriginKind::Bank, 25, $novo->id));

        $this->assertNotNull($mudanca);
        $this->assertSame(EntityKind::Origin, $mudanca->kind);
        $this->assertSame($origem->id, $mudanca->id);
        $this->assertSame(['kind', 'member_id', 'name', 'payday'], $this->camposAlterados($mudanca));
        $this->assertSame(['Nubank', 'card', 10, $antigo->id], [$mudanca->before['name'], $mudanca->before['kind'], $mudanca->before['payday'], $mudanca->before['member_id']]);
        $this->assertSame(['Nu Pagamentos', 'bank', 25, $novo->id], [$mudanca->after['name'], $mudanca->after['kind'], $mudanca->after['payday'], $mudanca->after['member_id']]);

        $gravada = Origin::query()->findOrFail($origem->id);
        $this->assertSame('Nu Pagamentos', $gravada->name);
        $this->assertSame(OriginKind::Bank, $gravada->kind);
        $this->assertSame(25, $gravada->payday);
        $this->assertSame($novo->id, $gravada->member_id);
    }

    public function test_limpa_o_vencimento_e_o_titular_da_origem(): void
    {
        $titular = Member::factory()->create();
        $origem = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);

        $mudanca = $this->update->handle($origem->id, NewEntity::origin('Nubank', OriginKind::Card, null, null));

        $this->assertNotNull($mudanca);
        $this->assertSame(['member_id', 'payday'], $this->camposAlterados($mudanca));

        $gravada = Origin::query()->findOrFail($origem->id);
        $this->assertNull($gravada->payday);
        $this->assertNull($gravada->member_id);
    }

    public function test_edita_a_categoria(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);

        $mudanca = $this->update->handle($categoria->id, NewEntity::category('Supermercado'));

        $this->assertNotNull($mudanca);
        $this->assertSame(['name'], $this->camposAlterados($mudanca));
        $this->assertSame('Supermercado', $this->nomeNoBanco(EntityKind::Category, $categoria->id));
    }

    #[DataProvider('tipos')]
    public function test_so_a_entidade_pedida_muda(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $outra = $this->criarEntidade($kind, ['name' => 'Itaú']);

        $this->update->handle($alvo->id, $this->novaEntidade($kind, 'Inter'));

        $this->assertSame('Inter', $this->nomeNoBanco($kind, $alvo->id));
        $this->assertSame('Itaú', $this->nomeNoBanco($kind, $outra->id));
    }

    #[DataProvider('tipos')]
    public function test_trocar_so_a_caixa_ou_o_acento_e_uma_mudanca_valida(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'nubank']);

        $this->update->handle($entidade->id, $this->novaEntidade($kind, 'Nubank'));
        $this->assertSame('Nubank', $this->nomeNoBanco($kind, $entidade->id));

        $this->update->handle($entidade->id, $this->novaEntidade($kind, 'Núbank'));
        $this->assertSame('Núbank', $this->nomeNoBanco($kind, $entidade->id));
    }

    public function test_o_historico_acompanha_a_origem_editada(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank']);
        $lancamento = Movement::factory()->for($origem)->create();

        $this->update->handle($origem->id, NewEntity::origin('Nu Pagamentos', OriginKind::Bank, 5));

        $this->assertSame($origem->id, Movement::query()->findOrFail($lancamento->id)->origin_id);
        $this->assertSame('Nu Pagamentos', Movement::query()->findOrFail($lancamento->id)->origin->name);
    }

    public function test_devedor_pode_passar_a_se_chamar_pelo_proprio_apelido(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);

        $mudanca = $this->update->handle($devedor->id, NewEntity::member('Bia'));

        $this->assertNotNull($mudanca);
        $this->assertSame('Bia', $mudanca->after['name']);
        $this->assertNull($mudanca->after['aliases']);
    }

    // ── sem mudança ────────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_repetir_o_que_esta_gravado_nao_muda_nada(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $atualizadoEm = $entidade->fresh()->updated_at;

        $this->travel(5)->minutes();

        $this->assertNull($this->update->handle($entidade->id, $this->igualAoAtual($entidade->fresh())));
        $this->assertEquals($atualizadoEm, $entidade->fresh()->updated_at, 'nem a data de alteração se mexe');
    }

    public function test_repetir_a_origem_com_titular_e_o_devedor_com_apelidos_tambem_nao_muda_nada(): void
    {
        $origem = Origin::factory()->for(Member::factory())->create(['name' => 'Nubank', 'kind' => OriginKind::Bank, 'payday' => 12]);
        $devedor = Member::factory()->withAliases('Bia', 'Bibi')->create(['name' => 'Beatriz']);

        $this->assertNull($this->update->handle($origem->id, $this->igualAoAtual($origem->fresh())));
        $this->assertNull($this->update->handle($devedor->id, $this->igualAoAtual($devedor->fresh())));
    }

    // ── nomes em uso ───────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_nome_de_outra_entidade_ativa_do_mesmo_tipo_e_recusado(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, 'ITAU'), "já existe {$kind->label()} «Itaú» com esse nome.");
    }

    #[DataProvider('tipos')]
    public function test_nome_de_entidade_arquivada_nao_bloqueia(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->update->handle($alvo->id, $this->novaEntidade($kind, 'Itaú'));

        $this->assertSame('Itaú', $this->nomeNoBanco($kind, $alvo->id));
    }

    public function test_o_mesmo_nome_em_outro_tipo_nao_bloqueia(): void
    {
        $this->criarEntidade(EntityKind::Category, ['name' => 'Nubank']);
        $origem = $this->criarEntidade(EntityKind::Origin, ['name' => 'Inter']);

        $this->update->handle($origem->id, NewEntity::origin('Nubank'));

        $this->assertSame('Nubank', $this->nomeNoBanco(EntityKind::Origin, $origem->id));
    }

    public function test_apelido_novo_que_e_de_outro_devedor_e_recusado(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);
        $alvo = Member::factory()->create(['name' => 'Fulano']);

        $this->assertRecusado($alvo->id, NewEntity::member('Fulano', ['bia']), 'já existe devedor «Beatriz Souza» com esse apelido.');
    }

    public function test_apelido_novo_igual_ao_nome_de_outro_devedor_e_recusado(): void
    {
        Member::factory()->create(['name' => 'Beatriz']);
        $alvo = Member::factory()->create(['name' => 'Fulano']);

        $this->assertRecusado($alvo->id, NewEntity::member('Fulano', ['beatriz']), 'já existe devedor «Beatriz» com esse nome.');
    }

    public function test_apelido_de_devedor_arquivado_nao_bloqueia(): void
    {
        Member::factory()->withAliases('Bia')->archived()->create(['name' => 'Beatriz Souza']);
        $alvo = Member::factory()->create(['name' => 'Fulano']);

        $this->update->handle($alvo->id, NewEntity::member('Fulano', ['Bia']));

        $this->assertSame(['Bia'], Member::query()->findOrFail($alvo->id)->aliases);
    }

    public function test_apelido_invalido_e_recusado(): void
    {
        $alvo = Member::factory()->create(['name' => 'Fulano']);

        $this->assertRecusado($alvo->id, NewEntity::member('Fulano', ['!!']), 'O apelido «!!» precisa ter letras ou números.');
        $this->assertRecusado($alvo->id, NewEntity::member('Fulano', [str_repeat('a', 121)]), 'O apelido pode ter no máximo 120 caracteres.');
    }

    /**
     * O legado repete nomes (e um apelido pode ter ficado repetido): o que já estava gravado não é conferido de novo,
     * senão não haveria como corrigir outro campo do mesmo cadastro.
     */
    public function test_nome_repetido_que_ja_estava_gravado_nao_impede_de_editar_outro_campo(): void
    {
        $primeira = Origin::factory()->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        Origin::factory()->create(['name' => 'Nubank']);

        $mudanca = $this->update->handle($primeira->id, NewEntity::origin('Nubank', OriginKind::Card, 20));

        $this->assertNotNull($mudanca);
        $this->assertSame(['payday'], $this->camposAlterados($mudanca));
    }

    public function test_apelido_repetido_que_ja_estava_gravado_nao_impede_de_editar_outro_campo(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);
        $alvo = Member::factory()->withAliases('Bia')->create(['name' => 'Fulano']);

        $mudanca = $this->update->handle($alvo->id, NewEntity::member('Fulano', ['Bia', 'Fu']));

        $this->assertNotNull($mudanca);
        $this->assertSame(['Bia', 'Fu'], Member::query()->findOrFail($alvo->id)->aliases);
    }

    /**
     * O legado tem nomes que a regra de hoje recusaria (sem letras nem números, por exemplo): o que já estava gravado
     * fica como está, e só o que é novo passa pela regra.
     */
    public function test_nome_e_apelido_fora_do_formato_que_ja_estavam_gravados_nao_impedem_de_editar_outro_campo(): void
    {
        $origem = Origin::factory()->create(['name' => '###', 'kind' => OriginKind::Card, 'payday' => 10]);
        $devedor = Member::factory()->withAliases('!!', 'Fu')->create(['name' => '---']);

        $mudancaOrigem = $this->update->handle($origem->id, NewEntity::origin('###', OriginKind::Card, 20));
        $mudancaDevedor = $this->update->handle($devedor->id, NewEntity::member('---', ['!!', 'Fu', 'Fulano']));

        $this->assertNotNull($mudancaOrigem);
        $this->assertSame(['payday'], $this->camposAlterados($mudancaOrigem));
        $this->assertNotNull($mudancaDevedor);
        $this->assertSame(['!!', 'Fu', 'Fulano'], Member::query()->findOrFail($devedor->id)->aliases);

        // O que é novo continua sendo conferido.
        $this->assertRecusado($devedor->id, NewEntity::member('---', ['!!', 'Fu', 'Fulano', '??']), 'O apelido «??» precisa ter letras ou números.');
    }

    // ── titular e vencimento ───────────────────────────────────────────────────

    public function test_titular_novo_arquivado_e_recusado(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Fulano']);
        $origem = Origin::factory()->create(['name' => 'Nubank']);

        $this->assertRecusado($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 10, $arquivado->id), 'Devedor «Fulano» está arquivado.');
    }

    public function test_titular_novo_inexistente_e_recusado(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank']);

        $this->assertRecusado($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 10, 999_999), 'Devedor #999999 não existe.');
    }

    /** O titular que foi arquivado depois não pode travar a correção do vencimento. */
    public function test_titular_atual_arquivado_nao_impede_de_editar_outro_campo(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);
        $origem = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        $titular->forceFill(['archived_at' => now()])->save();

        $mudanca = $this->update->handle($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 20, $titular->id));

        $this->assertNotNull($mudanca);
        $this->assertSame(['payday'], $this->camposAlterados($mudanca));
        $this->assertSame($titular->id, Origin::query()->findOrFail($origem->id)->member_id);
    }

    public function test_da_para_tirar_o_titular_arquivado(): void
    {
        $titular = Member::factory()->create(['name' => 'Fulano']);
        $origem = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 10]);
        $titular->forceFill(['archived_at' => now()])->save();

        $this->update->handle($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 10, null));

        $this->assertNull(Origin::query()->findOrFail($origem->id)->member_id);
    }

    public function test_vencimento_fora_de_1_a_31_e_recusado(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank', 'payday' => 10]);

        foreach ([0, 32, -1] as $dia) {
            $this->assertRecusado($origem->id, NewEntity::origin('Nubank', OriginKind::Card, $dia), 'O dia de vencimento deve ficar entre 1 e 31.');
        }
    }

    public function test_os_dias_1_e_31_valem(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank', 'payday' => 10]);

        $this->update->handle($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 1));
        $this->assertSame(1, Origin::query()->findOrFail($origem->id)->payday);

        $this->update->handle($origem->id, NewEntity::origin('Nubank', OriginKind::Card, 31));
        $this->assertSame(31, Origin::query()->findOrFail($origem->id)->payday);
    }

    // ── o que é recusado (e nada muda) ─────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_entidade_arquivada_nao_pode_ser_editada(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, 'Inter'), ucfirst($kind->label())." «Nubank» está {$final}: desarquive antes de editar.");
    }

    #[DataProvider('tipos')]
    public function test_entidade_inexistente_e_recusada(EntityKind $kind): void
    {
        $this->assertRecusado(999_999, $this->novaEntidade($kind, 'Inter'), ucfirst($kind->label()).' #999999 não existe.');
    }

    #[DataProvider('tipos')]
    public function test_nome_invalido_e_recusado(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, ''), 'Informe o nome.');
        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, '   '), 'Informe o nome.');
        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, '!!!'), 'precisa ter letras ou números');
        $this->assertRecusado($alvo->id, $this->novaEntidade($kind, str_repeat('a', 121)), 'no máximo 120 caracteres');
    }

    #[DataProvider('tipos')]
    public function test_so_o_tipo_pedido_e_procurado(EntityKind $kind): void
    {
        // O ID de uma entidade de outro tipo não pode ser confundido com o de uma do tipo pedido.
        foreach (EntityKind::cases() as $outro) {
            if ($outro !== $kind) {
                $id = $this->criarEntidade($outro, ['name' => 'Do outro tipo'])->getKey();

                $this->assertRecusado($id, $this->novaEntidade($kind, 'Inter'), ucfirst($kind->label())." #{$id} não existe.");
            }
        }
    }

    // ── gravação ───────────────────────────────────────────────────────────────

    public function test_a_linha_e_travada_dentro_de_uma_transacao(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercadinho']);

        $travas = [];
        DB::listen(function ($consulta) use (&$travas): void {
            if (str_contains(strtolower($consulta->sql), 'for update')) {
                $travas[] = DB::transactionLevel();
            }
        });
        $base = DB::transactionLevel();

        $this->update->handle($categoria->id, NewEntity::category('Supermercado'));

        $this->assertSame([$base + 1], $travas);
    }
}
