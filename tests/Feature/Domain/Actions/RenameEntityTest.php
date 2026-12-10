<?php

namespace Tests\Feature\Domain\Actions;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\RenameEntity;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Domain\Actions\Concerns\SnapshotsDomainState;
use Tests\TestCase;

/** Renomear devedor, origem e categoria (F2-03). Roda no banco financeiro_test. Só nomes fictícios. */
class RenameEntityTest extends TestCase
{
    use RefreshDatabase;
    use SnapshotsDomainState;

    private RenameEntity $rename;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rename = app(RenameEntity::class);
    }

    private function assertRecusado(EntityKind $kind, int $id, string $nome, string $trecho): void
    {
        $antes = $this->estadoDasEntidades();

        try {
            $this->rename->handle($kind, $id, $nome);
            $this->fail('A mudança de nome deveria ter sido recusada.');
        } catch (ActionException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertSame($antes, $this->estadoDasEntidades(), 'nada pode ter mudado');
    }

    private function nomeNoBanco(EntityKind $kind, int $id): string
    {
        return $kind->modelClass()::query()->findOrFail($id)->name;
    }

    // ── o que muda ─────────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_renomeia_e_devolve_antes_e_depois(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $mudanca = $this->rename->handle($kind, $entidade->id, '  Nu   Pagamentos ');

        $this->assertSame($kind, $mudanca->kind);
        $this->assertSame($entidade->id, $mudanca->id);
        $this->assertSame('Nubank', $mudanca->before['name']);
        $this->assertSame('Nu Pagamentos', $mudanca->after['name']);
        $this->assertSame(['name'], $this->camposAlterados($mudanca));
        $this->assertSame('Nu Pagamentos', $this->nomeNoBanco($kind, $entidade->id));
    }

    #[DataProvider('tipos')]
    public function test_so_a_entidade_pedida_muda(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $outra = $this->criarEntidade($kind, ['name' => 'Itaú']);

        $this->rename->handle($kind, $alvo->id, 'Inter');

        $this->assertSame('Itaú', $this->nomeNoBanco($kind, $outra->id));
    }

    #[DataProvider('tipos')]
    public function test_trocar_so_a_caixa_ou_o_acento_e_uma_mudanca_valida(EntityKind $kind): void
    {
        $entidade = $this->criarEntidade($kind, ['name' => 'nubank']);

        $this->rename->handle($kind, $entidade->id, 'Nubank');
        $this->assertSame('Nubank', $this->nomeNoBanco($kind, $entidade->id));

        $this->rename->handle($kind, $entidade->id, 'Núbank');
        $this->assertSame('Núbank', $this->nomeNoBanco($kind, $entidade->id));
    }

    public function test_o_resto_da_origem_e_do_devedor_nao_muda(): void
    {
        $titular = Member::factory()->create();
        $origem = Origin::factory()->for($titular)->create(['name' => 'Nubank', 'kind' => OriginKind::Card, 'payday' => 17]);
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz']);

        $mudancaOrigem = $this->rename->handle(EntityKind::Origin, $origem->id, 'Nu');
        $mudancaDevedor = $this->rename->handle(EntityKind::Member, $devedor->id, 'Beatriz Souza');

        $this->assertSame(['name'], $this->camposAlterados($mudancaOrigem));
        $this->assertSame(['card', 17, $titular->id], [$mudancaOrigem->after['kind'], $mudancaOrigem->after['payday'], $mudancaOrigem->after['member_id']]);
        $this->assertSame(['name'], $this->camposAlterados($mudancaDevedor));
        $this->assertSame(['Bia'], Member::query()->findOrFail($devedor->id)->aliases);
    }

    public function test_o_historico_acompanha_o_novo_nome(): void
    {
        $origem = Origin::factory()->create(['name' => 'Nubank']);
        $lancamento = Movement::factory()->for($origem)->create();

        $this->rename->handle(EntityKind::Origin, $origem->id, 'Nu Pagamentos');

        $this->assertSame($origem->id, Movement::query()->findOrFail($lancamento->id)->origin_id);
        $this->assertSame('Nu Pagamentos', Movement::query()->findOrFail($lancamento->id)->origin->name);
    }

    // ── nomes em uso ───────────────────────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_nome_de_outra_entidade_ativa_do_mesmo_tipo_e_recusado(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú']);
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->assertRecusado($kind, $alvo->id, 'ITAU', "já existe {$kind->label()} «Itaú» com esse nome.");
    }

    #[DataProvider('tipos')]
    public function test_nome_de_entidade_arquivada_nao_bloqueia(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Itaú', 'archived_at' => now()]);
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->rename->handle($kind, $alvo->id, 'Itaú');

        $this->assertSame('Itaú', $this->nomeNoBanco($kind, $alvo->id));
    }

    #[DataProvider('tipos')]
    public function test_nome_so_parecido_nao_bloqueia(EntityKind $kind): void
    {
        $this->criarEntidade($kind, ['name' => 'Nubank']);
        $alvo = $this->criarEntidade($kind, ['name' => 'Inter']);

        $this->rename->handle($kind, $alvo->id, 'Nu Bank');

        $this->assertSame('Nu Bank', $this->nomeNoBanco($kind, $alvo->id));
    }

    public function test_o_mesmo_nome_em_outro_tipo_nao_bloqueia(): void
    {
        $this->criarEntidade(EntityKind::Category, ['name' => 'Nubank']);
        $origem = $this->criarEntidade(EntityKind::Origin, ['name' => 'Inter']);

        $this->rename->handle(EntityKind::Origin, $origem->id, 'Nubank');

        $this->assertSame('Nubank', $this->nomeNoBanco(EntityKind::Origin, $origem->id));
    }

    public function test_devedor_pode_passar_a_se_chamar_pelo_proprio_apelido(): void
    {
        $devedor = Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);

        $mudanca = $this->rename->handle(EntityKind::Member, $devedor->id, 'Bia');

        $this->assertSame('Bia', $mudanca->after['name']);
    }

    public function test_devedor_nao_pode_ficar_com_o_apelido_de_outro(): void
    {
        Member::factory()->withAliases('Bia')->create(['name' => 'Beatriz Souza']);
        $alvo = Member::factory()->create(['name' => 'Fulano']);

        $this->assertRecusado(EntityKind::Member, $alvo->id, 'bia', 'já existe devedor «Beatriz Souza» com esse apelido.');
    }

    // ── o que é recusado (e nada muda) ─────────────────────────────────────────

    #[DataProvider('tipos')]
    public function test_nome_igual_ao_atual_e_recusado(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);
        $label = ucfirst($kind->label());

        $this->assertRecusado($kind, $alvo->id, 'Nubank', "{$label} já se chama «Nubank».");
        $this->assertRecusado($kind, $alvo->id, '  Nubank  ', 'já se chama');
    }

    #[DataProvider('tipos')]
    public function test_entidade_arquivada_nao_pode_ser_renomeada(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank', 'archived_at' => now()]);
        $final = $kind->isFeminine() ? 'arquivada' : 'arquivado';

        $this->assertRecusado($kind, $alvo->id, 'Inter', ucfirst($kind->label())." «Nubank» está {$final}: desarquive antes de renomear.");
    }

    #[DataProvider('tipos')]
    public function test_entidade_inexistente_e_recusada(EntityKind $kind): void
    {
        $this->assertRecusado($kind, 999_999, 'Inter', ucfirst($kind->label()).' #999999 não existe.');
    }

    #[DataProvider('tipos')]
    public function test_nome_invalido_e_recusado(EntityKind $kind): void
    {
        $alvo = $this->criarEntidade($kind, ['name' => 'Nubank']);

        $this->assertRecusado($kind, $alvo->id, '', 'Informe o nome.');
        $this->assertRecusado($kind, $alvo->id, '   ', 'Informe o nome.');
        $this->assertRecusado($kind, $alvo->id, '!!!', 'precisa ter letras ou números');
        $this->assertRecusado($kind, $alvo->id, str_repeat('a', 121), 'no máximo 120 caracteres');
    }

    #[DataProvider('tipos')]
    public function test_so_o_tipo_pedido_e_procurado(EntityKind $kind): void
    {
        // O ID de uma entidade de outro tipo não pode ser confundido com o de uma do tipo pedido.
        foreach (EntityKind::cases() as $outro) {
            if ($outro !== $kind) {
                $id = $this->criarEntidade($outro, ['name' => 'Do outro tipo'])->getKey();

                $this->assertRecusado($kind, $id, 'Inter', ucfirst($kind->label())." #{$id} não existe.");
            }
        }
    }
}
