<?php

namespace Tests\Feature\Domain;

use App\Domain\Enums\EntityKind;
use App\Domain\Enums\NameResolutionStatus;
use App\Domain\Services\NameResolution;
use App\Domain\Services\NameResolver;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Nome digitado → entidade (F2-02). Roda no banco financeiro_test (ver a trava em Tests\TestCase).
 * Só nomes fictícios.
 */
class NameResolverTest extends TestCase
{
    use RefreshDatabase;

    private NameResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new NameResolver;
    }

    private function membro(string $nome, string ...$apelidos): Member
    {
        return Member::factory()->create(['name' => $nome, 'aliases' => $apelidos === [] ? null : $apelidos]);
    }

    private function resolverMembro(string $texto, bool $arquivados = false, int $limite = 5): NameResolution
    {
        return $this->resolver->resolve(EntityKind::Member, $texto, $arquivados, $limite);
    }

    /** @return list<int> ids dos candidatos, na ordem */
    private function ids(NameResolution $resolucao): array
    {
        return array_map(fn ($c) => $c->id, $resolucao->candidates);
    }

    // ── exato ──────────────────────────────────────────────────────────────────

    public function test_exato_ignora_acento_e_caixa(): void
    {
        $jose = $this->membro('José');

        foreach (['José', 'jose', 'JOSÉ', '  josé  '] as $texto) {
            $resolucao = $this->resolverMembro($texto);

            $this->assertSame(NameResolutionStatus::Exact, $resolucao->status, $texto);
            $this->assertSame($jose->id, $resolucao->entity()?->id, $texto);
            $this->assertSame(100, $resolucao->entity()->score);
            $this->assertNull($resolucao->entity()->alias);
        }
    }

    public function test_exato_pelo_apelido_informa_qual_apelido_casou(): void
    {
        $beatriz = $this->membro('Beatriz', 'Bia', 'Bea');

        $resolucao = $this->resolverMembro('BIA');

        $this->assertTrue($resolucao->isExact());
        $this->assertSame($beatriz->id, $resolucao->entity()->id);
        $this->assertSame('Beatriz', $resolucao->entity()->name);
        $this->assertSame('Bia', $resolucao->entity()->alias);
    }

    public function test_nome_e_apelido_iguais_na_mesma_entidade_nao_duplicam(): void
    {
        $bia = $this->membro('Bia', 'Bia');

        $resolucao = $this->resolverMembro('bia');

        $this->assertTrue($resolucao->isExact());
        $this->assertSame($bia->id, $resolucao->entity()->id);
        $this->assertNull($resolucao->entity()->alias, 'empate fica com o nome');
    }

    public function test_exato_vence_parecidos_e_so_ele_e_devolvido(): void
    {
        $ana = $this->membro('Ana');
        $this->membro('Ana Paula');
        $this->membro('Anabela');

        $resolucao = $this->resolverMembro('ana');

        $this->assertTrue($resolucao->isExact());
        $this->assertSame([$ana->id], $this->ids($resolucao));
    }

    public function test_entity_e_nulo_quando_nao_e_exato(): void
    {
        $this->membro('Ana Paula');

        $this->assertNull($this->resolverMembro('ana')->entity());
        $this->assertNull($this->resolverMembro('zzzzz')->entity());
    }

    // ── ambíguo ────────────────────────────────────────────────────────────────

    public function test_dois_com_o_mesmo_nome_viram_candidatos_e_nao_exato(): void
    {
        $a = $this->membro('Ana');
        $b = $this->membro('Ana');

        $resolucao = $this->resolverMembro('ana');

        $this->assertSame(NameResolutionStatus::Candidates, $resolucao->status);
        $this->assertSame([$a->id, $b->id], $this->ids($resolucao), 'empate: pelo id');
        $this->assertSame([100, 100], array_map(fn ($c) => $c->score, $resolucao->candidates));
    }

    public function test_ambiguidade_exata_nao_mistura_aproximados(): void
    {
        $a = $this->membro('Ana');
        $b = $this->membro('Ana');
        $this->membro('Anabela');

        $this->assertSame([$a->id, $b->id], $this->ids($this->resolverMembro('ana')));
    }

    public function test_apelido_de_um_igual_ao_nome_de_outro_e_ambiguo(): void
    {
        $bia = $this->membro('Bia');
        $beatriz = $this->membro('Beatriz', 'Bia');

        $resolucao = $this->resolverMembro('bia');

        $this->assertSame(NameResolutionStatus::Candidates, $resolucao->status);
        $this->assertEqualsCanonicalizing([$bia->id, $beatriz->id], $this->ids($resolucao));
    }

    public function test_primeiro_nome_comum_a_varios_pede_escolha(): void
    {
        $paula = $this->membro('Ana Paula');
        $souza = $this->membro('Ana Souza');

        $resolucao = $this->resolverMembro('ana');

        $this->assertSame(NameResolutionStatus::Candidates, $resolucao->status);
        $this->assertSame([$paula->id, $souza->id], $this->ids($resolucao), 'mesmo score: ordem alfabética');
        $this->assertSame([90, 90], array_map(fn ($c) => $c->score, $resolucao->candidates));
    }

    // ── aproximado ─────────────────────────────────────────────────────────────

    public function test_primeiro_nome_de_um_unico_cadastro_e_candidato_nao_exato(): void
    {
        $beatriz = $this->membro('Beatriz Souza');

        $resolucao = $this->resolverMembro('beatriz');

        $this->assertSame(NameResolutionStatus::Candidates, $resolucao->status);
        $this->assertSame([$beatriz->id], $this->ids($resolucao));
        $this->assertSame(90, $resolucao->candidates[0]->score);
    }

    public function test_palavras_fora_de_ordem(): void
    {
        $maria = $this->membro('Maria Silva');

        $resolucao = $this->resolverMembro('silva maria');

        $this->assertSame([$maria->id], $this->ids($resolucao));
        $this->assertSame(90, $resolucao->candidates[0]->score);
    }

    public function test_particulas_de_da_do_sao_ignoradas(): void
    {
        $semParticula = $this->membro('Maria Silva');
        $comParticula = $this->membro('João da Silva');

        $this->assertSame([$semParticula->id], $this->ids($this->resolverMembro('maria da silva')));
        $this->assertSame([$comParticula->id], $this->ids($this->resolverMembro('joao silva')));
    }

    public function test_particula_sozinha_nao_casa_com_tudo_que_tem_particula(): void
    {
        $this->membro('Maria da Silva');
        $this->membro('João de Souza');

        $this->assertTrue($this->resolverMembro('da')->isNone());
    }

    public function test_nomes_iguais_sem_os_espacos(): void
    {
        $nubank = Origin::factory()->create(['name' => 'Nubank']);
        $mercado = Category::factory()->create(['name' => 'Mercado Livre']);

        $origem = $this->resolver->resolve(EntityKind::Origin, 'nu bank');
        $categoria = $this->resolver->resolve(EntityKind::Category, 'mercadolivre');

        $this->assertSame([$nubank->id], $this->ids($origem));
        $this->assertSame(90, $origem->candidates[0]->score);
        $this->assertSame([$mercado->id], $this->ids($categoria));
    }

    public function test_comeco_de_palavra_com_tres_letras_ou_mais(): void
    {
        $beatriz = $this->membro('Beatriz');

        $resolucao = $this->resolverMembro('bea');

        $this->assertSame([$beatriz->id], $this->ids($resolucao));
        $this->assertSame(70, $resolucao->candidates[0]->score);
        $this->assertTrue($this->resolverMembro('be')->isNone(), 'duas letras é pouco para chutar');
    }

    public function test_erro_de_digitacao(): void
    {
        $beatriz = $this->membro('Beatriz');

        $resolucao = $this->resolverMembro('beatris');

        $this->assertSame(NameResolutionStatus::Candidates, $resolucao->status);
        $this->assertSame([$beatriz->id], $this->ids($resolucao));
        $this->assertSame(60, $resolucao->candidates[0]->score);
    }

    public function test_erro_de_digitacao_em_uma_palavra_de_nome_composto(): void
    {
        $beatriz = $this->membro('Beatriz Souza');

        $this->assertSame([$beatriz->id], $this->ids($this->resolverMembro('beatris souza')));
    }

    public function test_tolerancia_de_digitacao_depende_do_tamanho_da_palavra(): void
    {
        $this->membro('Ana');
        $this->membro('Marcos');
        $this->membro('Beatriz');

        $this->assertTrue($this->resolverMembro('ani')->isNone(), '3 letras: nenhuma troca');
        $this->assertTrue($this->resolverMembro('marcio')->isNone(), '6 letras: no máximo 1 troca (aqui são 2)');
        $this->assertSame(NameResolutionStatus::Candidates, $this->resolverMembro('beatirz')->status, '7 letras: até 2');
    }

    public function test_mais_palavras_do_que_o_cadastro_nao_e_candidato(): void
    {
        $this->membro('Ana');

        $this->assertTrue($this->resolverMembro('ana paula')->isNone());
    }

    public function test_aproximacao_nunca_resolve_sozinha(): void
    {
        $this->membro('Beatriz');

        foreach (['beatris', 'bea', 'beatriz souza'] as $texto) {
            $this->assertFalse($this->resolverMembro($texto)->isExact(), $texto);
        }

        $this->assertTrue($this->resolverMembro('BEATRIZ!')->isExact(), 'pontuação não conta como diferença');
    }

    public function test_ordena_do_mais_ao_menos_parecido(): void
    {
        $digitacao = $this->membro('Carloz');
        $palavra = $this->membro('Carlos Alberto');
        $comeco = $this->membro('Carlosmagno');

        $resolucao = $this->resolverMembro('carlos');

        $this->assertSame([$palavra->id, $comeco->id, $digitacao->id], $this->ids($resolucao));
        $this->assertSame([90, 70, 60], array_map(fn ($c) => $c->score, $resolucao->candidates));
    }

    public function test_apelido_so_aparece_quando_foi_ele_que_casou_melhor(): void
    {
        $beatriz = $this->membro('Beatriz Souza', 'Bia');

        $pelaPalavraDoNome = $this->resolverMembro('souza');
        $peloApelido = $this->resolverMembro('bia');

        $this->assertSame([$beatriz->id], $this->ids($pelaPalavraDoNome));
        $this->assertNull($pelaPalavraDoNome->candidates[0]->alias);
        $this->assertSame('Bia', $peloApelido->entity()->alias);
    }

    // ── nenhum ─────────────────────────────────────────────────────────────────

    public function test_nada_parecido_e_none(): void
    {
        $this->membro('Beatriz');
        $this->membro('Fulano');

        $resolucao = $this->resolverMembro('zzzzzz');

        $this->assertSame(NameResolutionStatus::None, $resolucao->status);
        $this->assertSame([], $resolucao->candidates);
        $this->assertTrue($resolucao->isNone());
    }

    public function test_tabela_vazia_e_none(): void
    {
        $this->assertTrue($this->resolverMembro('beatriz')->isNone());
    }

    public function test_texto_vazio_ou_so_pontuacao_e_none_mesmo_com_dados(): void
    {
        $this->membro('Beatriz');

        foreach (['', '   ', '...', '-'] as $texto) {
            $this->assertTrue($this->resolverMembro($texto)->isNone(), "[$texto]");
        }
    }

    // ── arquivados ─────────────────────────────────────────────────────────────

    public function test_arquivado_fica_de_fora_por_padrao(): void
    {
        Member::factory()->archived()->create(['name' => 'Fulano']);

        $this->assertTrue($this->resolverMembro('fulano')->isNone());
    }

    public function test_arquivado_entra_quando_pedido_e_vem_marcado(): void
    {
        $fulano = Member::factory()->archived()->create(['name' => 'Fulano']);

        $resolucao = $this->resolverMembro('fulano', arquivados: true);

        $this->assertTrue($resolucao->isExact());
        $this->assertSame($fulano->id, $resolucao->entity()->id);
        $this->assertTrue($resolucao->entity()->archived);
    }

    public function test_ativo_vem_marcado_como_nao_arquivado(): void
    {
        $this->membro('Fulano');

        $this->assertFalse($this->resolverMembro('fulano')->entity()->archived);
    }

    public function test_homonimo_arquivado_nao_causa_ambiguidade_por_padrao(): void
    {
        $ativa = $this->membro('Ana');
        Member::factory()->archived()->create(['name' => 'Ana']);

        $this->assertSame($ativa->id, $this->resolverMembro('ana')->entity()?->id);
        $this->assertSame(NameResolutionStatus::Candidates, $this->resolverMembro('ana', arquivados: true)->status);
    }

    // ── tipos de entidade ──────────────────────────────────────────────────────

    public function test_cada_tipo_procura_so_na_sua_tabela(): void
    {
        $this->membro('Nubank');
        $origem = Origin::factory()->create(['name' => 'Nubank']);
        $categoria = Category::factory()->create(['name' => 'Nubank']);

        $this->assertSame($origem->id, $this->resolver->resolve(EntityKind::Origin, 'nubank')->entity()?->id);
        $this->assertSame($categoria->id, $this->resolver->resolve(EntityKind::Category, 'nubank')->entity()?->id);
        $this->assertTrue($this->resolver->resolve(EntityKind::Member, 'nubank')->isExact());
    }

    public function test_origem_e_categoria_arquivadas_tambem_ficam_de_fora(): void
    {
        Origin::factory()->archived()->create(['name' => 'Nubank']);
        Category::factory()->archived()->create(['name' => 'Mercado']);

        $this->assertTrue($this->resolver->resolve(EntityKind::Origin, 'nubank')->isNone());
        $this->assertTrue($this->resolver->resolve(EntityKind::Category, 'mercado')->isNone());
        $this->assertTrue($this->resolver->resolve(EntityKind::Origin, 'nubank', includeArchived: true)->isExact());
    }

    public function test_acento_e_caixa_em_origem_e_categoria(): void
    {
        $itau = Origin::factory()->create(['name' => 'Itaú']);
        $saude = Category::factory()->create(['name' => 'Saúde']);

        $this->assertSame($itau->id, $this->resolver->resolve(EntityKind::Origin, 'ITAU')->entity()?->id);
        $this->assertSame($saude->id, $this->resolver->resolve(EntityKind::Category, 'saude')->entity()?->id);
    }

    // ── apelidos malformados, limite ──────────────────────────────────────────

    public function test_apelidos_que_nao_sao_texto_sao_ignorados(): void
    {
        $bia = Member::factory()->create(['name' => 'Beatriz', 'aliases' => [123, null, ['x'], 'Bia']]);

        $this->assertSame($bia->id, $this->resolverMembro('bia')->entity()?->id);
    }

    public function test_limite_de_candidatos(): void
    {
        foreach (range(1, 7) as $n) {
            $this->membro("Ana $n");
        }

        $this->assertCount(5, $this->resolverMembro('ana')->candidates, 'padrão: 5');
        $this->assertCount(3, $this->resolverMembro('ana', limite: 3)->candidates);
        $this->assertCount(1, $this->resolverMembro('ana', limite: 0)->candidates, 'mínimo: 1');
    }

    public function test_limite_tambem_vale_para_ambiguidade_exata(): void
    {
        foreach (range(1, 4) as $_) {
            $this->membro('Ana');
        }

        $this->assertCount(2, $this->resolverMembro('ana', limite: 2)->candidates);
    }

    public function test_desempate_e_pelo_nome_sem_acento(): void
    {
        $zeca = $this->membro('Ana Zeca');
        $africa = $this->membro('Ana África');

        $this->assertSame([$africa->id, $zeca->id], $this->ids($this->resolverMembro('ana')));
    }
}
