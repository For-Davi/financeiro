<?php

namespace Tests\Feature\Ai\Tools;

use App\Ai\Tools\ProposeEntityChangeTool;
use App\Domain\Enums\OriginKind;
use App\Domain\Enums\PendingType;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\Tools\Concerns\CallsWriteTools;
use Tests\TestCase;

/**
 * `propose_entity_change` (F3-04): criar, renomear, arquivar e desarquivar devedor, origem e categoria. A tool só
 * propõe (nada entra em `members`, `origins` nem `categories` antes do clique) e confere o que as Actions só
 * conferiam na gravação: nome válido e livre, cadastro arquivado com o mesmo nome, estado do alvo. Só nomes fictícios.
 */
class ProposeEntityChangeToolTest extends TestCase
{
    use CallsWriteTools;
    use RefreshDatabase;

    private Member $fulano;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEscrita();

        $this->fulano = Member::factory()->create(['name' => 'Fulano']);
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private function mudar(array $argumentos): array
    {
        return $this->chamarEscrita(ProposeEntityChangeTool::class, $argumentos);
    }

    private function totalDeCadastros(): int
    {
        return Member::query()->count() + Origin::query()->count() + Category::query()->count();
    }

    // ── criar ──────────────────────────────────────────────────────────────────

    public function test_cria_categoria_farmacia(): void
    {
        // "cria categoria Farmácia"
        $antes = $this->totalDeCadastros();

        $r = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'Farmácia']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('criar cadastro', $r['tipo']);
        $this->assertSame(['acao' => 'criar categoria', 'nome' => 'Farmácia'], $r['resumo']);
        $this->assertSame(PendingType::CreateEntity, $pendencia->type);
        $this->assertSame(['kind' => 'category', 'name' => 'Farmácia'], $pendencia->payload);
        $this->assertSame($antes, $this->totalDeCadastros(), 'propor não cria o cadastro');
        $this->assertSame(0, $this->totalDeAuditorias());
    }

    public function test_cria_devedor_com_apelidos(): void
    {
        $r = $this->mudar(['kind' => 'member', 'operation' => 'create', 'name' => '  Maria   Silva ', 'aliases' => ['Mari', ' Mia ']]);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame(['acao' => 'criar devedor', 'nome' => 'Maria Silva', 'apelidos' => ['Mari', 'Mia']], $r['resumo']);
        $this->assertSame(['kind' => 'member', 'name' => 'Maria Silva', 'aliases' => ['Mari', 'Mia']], $pendencia->payload);
        $this->assertNull(Member::query()->where('name', 'Maria Silva')->first());
    }

    public function test_cria_origem_com_tipo_vencimento_e_titular(): void
    {
        // "cria o cartão Nubank, vence dia 10, titular Fulano"
        $r = $this->mudar(['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'origin_kind' => 'card', 'payday' => 10, 'holder' => 'fulano']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame([
            'acao' => 'criar origem', 'nome' => 'Nubank', 'tipo_da_origem' => OriginKind::Card->label(), 'vencimento_dia' => 10, 'titular' => 'Fulano',
        ], $r['resumo']);
        $this->assertEquals([
            'kind' => 'origin', 'name' => 'Nubank', 'origin_kind' => 'card', 'payday' => 10, 'member_id' => $this->fulano->id,
        ], $pendencia->payload);
    }

    public function test_origem_sem_tipo_nem_vencimento_vira_outra(): void
    {
        $r = $this->mudar(['kind' => 'origin', 'operation' => 'create', 'name' => 'Lote de março']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertEquals(['kind' => 'origin', 'name' => 'Lote de março', 'origin_kind' => 'other', 'payday' => null, 'member_id' => null], $pendencia->payload);
        $this->assertArrayNotHasKey('vencimento_dia', $r['resumo']);
        $this->assertArrayNotHasKey('titular', $r['resumo']);
    }

    public function test_o_titular_pode_vir_pelo_id(): void
    {
        $r = $this->mudar(['kind' => 'origin', 'operation' => 'create', 'name' => 'Itaú', 'origin_kind' => 'bank', 'holder' => (string) $this->fulano->id]);

        $this->assertSame($this->fulano->id, $this->pendenciaDe($r)->payload['member_id']);
    }

    public function test_nome_que_ja_existe_nao_vira_proposta(): void
    {
        Category::factory()->create(['name' => 'Mercado']);

        $mesmoNome = $this->mudar(['kind' => 'member', 'operation' => 'create', 'name' => 'fulano']);
        $outraCaixa = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'MERCADO']);

        $this->assertStringContainsString('já existe devedor «Fulano» com esse nome', $mesmoNome['erro']);
        $this->assertStringContainsString('já existe categoria «Mercado» com esse nome', $outraCaixa['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_o_mesmo_nome_em_outro_tipo_de_cadastro_pode(): void
    {
        $r = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'Fulano']);

        $this->pendenciaDe($r);
    }

    public function test_apelido_que_ja_e_de_outro_devedor_nao_vira_proposta(): void
    {
        $r = $this->mudar(['kind' => 'member', 'operation' => 'create', 'name' => 'Maria', 'aliases' => ['fulano']]);

        $this->assertStringContainsString('já existe devedor «Fulano»', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_nome_de_cadastro_arquivado_manda_desarquivar_em_vez_de_criar_outro(): void
    {
        Category::factory()->archived()->create(['name' => 'Mercado']);

        $r = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'mercado']);

        $this->assertStringContainsString('Já existe categoria arquivada «Mercado»', $r['erro']);
        $this->assertStringContainsString('unarchive', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function criacoesInvalidas(): array
    {
        return [
            'sem nome' => [['kind' => 'category', 'operation' => 'create'], 'name é obrigatório'],
            'só espaços' => [['kind' => 'category', 'operation' => 'create', 'name' => '   '], 'name é obrigatório'],
            'só pontuação' => [['kind' => 'category', 'operation' => 'create', 'name' => '???'], 'precisa ter letras ou números'],
            'nome de 121 caracteres' => [['kind' => 'category', 'operation' => 'create', 'name' => str_repeat('a', 121)], 'no máximo 120 caracteres'],
            'vencimento 0' => [['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'payday' => 0], 'payday'],
            'vencimento 32' => [['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'payday' => 32], 'payday'],
            'vencimento em texto' => [['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'payday' => 'dia dez'], 'payday'],
            'tipo de origem em categoria' => [['kind' => 'category', 'operation' => 'create', 'name' => 'Farmácia', 'origin_kind' => 'card'], 'só valem para origem'],
            'vencimento em devedor' => [['kind' => 'member', 'operation' => 'create', 'name' => 'Maria', 'payday' => 10], 'só valem para origem'],
            'titular em categoria' => [['kind' => 'category', 'operation' => 'create', 'name' => 'Farmácia', 'holder' => 'Fulano'], 'só valem para origem'],
            'apelido em origem' => [['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'aliases' => ['Nu']], 'aliases só vale para devedor'],
            'apelido que não é texto' => [['kind' => 'member', 'operation' => 'create', 'name' => 'Maria', 'aliases' => [10]], 'lista de apelidos'],
            'apelido só com pontuação' => [['kind' => 'member', 'operation' => 'create', 'name' => 'Maria', 'aliases' => ['!!']], 'apelido'],
        ];
    }

    /** @param  array<string, mixed>  $argumentos */
    #[DataProvider('criacoesInvalidas')]
    public function test_criacao_invalida_volta_como_erro_e_nao_cria_proposta(array $argumentos, string $trecho): void
    {
        $r = $this->mudar($argumentos);

        $this->assertSame(['erro'], array_keys($r));
        $this->assertStringContainsString($trecho, $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
        $this->assertSame([], $this->sessao->proposed());
    }

    public function test_titular_arquivado_ou_que_nao_existe_e_recusado(): void
    {
        $arquivado = Member::factory()->archived()->create(['name' => 'Ciclano']);

        $inexistente = $this->mudar(['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'holder' => 'Beltrano']);
        $arquivada = $this->mudar(['kind' => 'origin', 'operation' => 'create', 'name' => 'Nubank', 'holder' => (string) $arquivado->id]);

        $this->assertArrayHasKey('erro', $inexistente);
        $this->assertArrayHasKey('erro', $arquivada);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_kind_e_operation_sao_obrigatorios_e_so_aceitam_os_valores_da_lista(): void
    {
        $semKind = $this->mudar(['operation' => 'create', 'name' => 'Farmácia']);
        $semOperacao = $this->mudar(['kind' => 'category', 'name' => 'Farmácia']);
        $kindInvalido = $this->mudar(['kind' => 'conta', 'operation' => 'create', 'name' => 'Farmácia']);
        $operacaoInvalida = $this->mudar(['kind' => 'category', 'operation' => 'excluir', 'name' => 'Farmácia']);

        $this->assertStringContainsString('kind é obrigatório', $semKind['erro']);
        $this->assertStringContainsString('operation é obrigatório', $semOperacao['erro']);
        $this->assertArrayHasKey('erro', $kindInvalido);
        $this->assertArrayHasKey('erro', $operacaoInvalida);
        $this->assertSame(0, $this->totalDePendencias());
    }

    // ── renomear ───────────────────────────────────────────────────────────────

    public function test_renomeia_devedor_pelo_nome_atual(): void
    {
        $r = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'fulano', 'name' => 'Fulano de Tal']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('renomear cadastro', $r['tipo']);
        $this->assertSame(['acao' => 'renomear devedor', 'de' => 'Fulano', 'para' => 'Fulano de Tal'], $r['resumo']);
        $this->assertSame(PendingType::RenameEntity, $pendencia->type);
        $this->assertEquals(['kind' => 'member', 'id' => $this->fulano->id, 'name' => 'Fulano de Tal'], $pendencia->payload);
        $this->assertSame('Fulano', $this->fulano->fresh()->name, 'propor não renomeia');
    }

    public function test_renomeia_pelo_id(): void
    {
        $categoria = Category::factory()->create(['name' => 'Mercdo']);

        $r = $this->mudar(['kind' => 'category', 'operation' => 'rename', 'target' => (string) $categoria->id, 'name' => 'Mercado']);

        $this->assertSame($categoria->id, $this->pendenciaDe($r)->payload['id']);
    }

    public function test_renomear_para_o_mesmo_nome_para_um_nome_em_uso_ou_um_arquivado_e_recusado(): void
    {
        Member::factory()->create(['name' => 'Beatriz']);
        $arquivado = Category::factory()->archived()->create(['name' => 'Antiga']);

        $igual = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'Fulano', 'name' => 'Fulano']);
        $emUso = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'Fulano', 'name' => 'beatriz']);
        $alvoArquivado = $this->mudar(['kind' => 'category', 'operation' => 'rename', 'target' => (string) $arquivado->id, 'name' => 'Nova']);

        $this->assertStringContainsString('já se chama «Fulano»', $igual['erro']);
        $this->assertStringContainsString('já existe devedor «Beatriz»', $emUso['erro']);
        $this->assertStringContainsString('desarquive antes de renomear', $alvoArquivado['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_renomear_so_com_a_caixa_diferente_do_proprio_nome_e_permitido(): void
    {
        $r = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'Fulano', 'name' => 'FULANO']);

        $this->assertSame('FULANO', $this->pendenciaDe($r)->payload['name']);
    }

    public function test_renomear_exige_alvo_e_novo_nome_e_o_alvo_tem_que_existir(): void
    {
        $semAlvo = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'name' => 'Novo']);
        $semNome = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'Fulano']);
        $inexistente = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => 'Ciclano', 'name' => 'Novo']);
        $idInexistente = $this->mudar(['kind' => 'member', 'operation' => 'rename', 'target' => '999999', 'name' => 'Novo']);

        $this->assertStringContainsString('target é obrigatório', $semAlvo['erro']);
        $this->assertStringContainsString('name é obrigatório', $semNome['erro']);
        $this->assertArrayHasKey('erro', $inexistente);
        $this->assertArrayHasKey('erro', $idInexistente);
        $this->assertSame(0, $this->totalDePendencias());
    }

    // ── arquivar e desarquivar ─────────────────────────────────────────────────

    public function test_arquiva_categoria_em_uso_sem_apagar_nada(): void
    {
        $mercado = Category::factory()->create(['name' => 'Mercado']);

        $r = $this->mudar(['kind' => 'category', 'operation' => 'archive', 'target' => 'Mercado']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('arquivar cadastro', $r['tipo']);
        $this->assertSame(['acao' => 'arquivar categoria', 'cadastro' => 'Mercado'], $r['resumo']);
        $this->assertSame(PendingType::ArchiveEntity, $pendencia->type);
        $this->assertEquals(['kind' => 'category', 'id' => $mercado->id], $pendencia->payload);
        $this->assertNull($mercado->fresh()->archived_at, 'propor não arquiva');
    }

    public function test_desarquiva_origem(): void
    {
        $origem = Origin::factory()->archived()->create(['name' => 'Itaú']);

        $r = $this->mudar(['kind' => 'origin', 'operation' => 'unarchive', 'target' => 'Itaú']);

        $pendencia = $this->pendenciaDe($r);

        $this->assertSame('desarquivar cadastro', $r['tipo']);
        $this->assertSame(['acao' => 'desarquivar origem', 'cadastro' => 'Itaú'], $r['resumo']);
        $this->assertSame(PendingType::UnarchiveEntity, $pendencia->type);
        $this->assertEquals(['kind' => 'origin', 'id' => $origem->id], $pendencia->payload);
        $this->assertNotNull($origem->fresh()->archived_at);
    }

    public function test_arquivar_o_que_ja_esta_arquivado_e_desarquivar_o_que_esta_ativo_sao_recusados(): void
    {
        $arquivada = Category::factory()->archived()->create(['name' => 'Antiga']);
        Category::factory()->create(['name' => 'Mercado']);

        $jaArquivada = $this->mudar(['kind' => 'category', 'operation' => 'archive', 'target' => (string) $arquivada->id]);
        $ativa = $this->mudar(['kind' => 'category', 'operation' => 'unarchive', 'target' => 'Mercado']);
        $devedor = $this->mudar(['kind' => 'member', 'operation' => 'unarchive', 'target' => 'Fulano']);

        $this->assertStringContainsString('«Antiga» já está arquivada', $jaArquivada['erro']);
        $this->assertStringContainsString('«Mercado» não está arquivada', $ativa['erro']);
        $this->assertStringContainsString('«Fulano» não está arquivado', $devedor['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_desarquivar_com_o_nome_ja_usado_por_um_cadastro_ativo_e_recusado(): void
    {
        $arquivada = Category::factory()->archived()->create(['name' => 'Mercado']);
        Category::factory()->create(['name' => 'Mercado']);

        $r = $this->mudar(['kind' => 'category', 'operation' => 'unarchive', 'target' => (string) $arquivada->id]);

        $this->assertStringContainsString('não pode ser usado', $r['erro']);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_arquivar_exige_o_alvo(): void
    {
        $r = $this->mudar(['kind' => 'category', 'operation' => 'archive']);

        $this->assertStringContainsString('target é obrigatório', $r['erro']);
    }

    // ── permissão ──────────────────────────────────────────────────────────────

    public function test_quem_nao_e_admin_nao_propoe_cadastro(): void
    {
        $this->removerAdmins();

        $r = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'Farmácia']);

        $this->assertSame(['erro' => 'Só quem administra o bot pode pedir alterações.'], $r);
        $this->assertSame(0, $this->totalDePendencias());
    }

    public function test_a_sessao_guarda_a_proposta_de_cadastro(): void
    {
        $r = $this->mudar(['kind' => 'category', 'operation' => 'create', 'name' => 'Farmácia']);

        $propostas = $this->sessao->proposed();

        $this->assertCount(1, $propostas);
        $this->assertSame($r['id'], (string) $propostas[0]->pending->getKey());
        $this->assertNull($propostas[0]->pending->message_id);
    }
}
