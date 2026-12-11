<?php

namespace Tests\Feature\Ai\Eval;

use App\Ai\Eval\EvalCase;
use App\Ai\Eval\EvalSuite;
use App\Ai\Eval\EvalWorld;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\NameResolutionStatus;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\Role;
use App\Domain\Services\NameResolver;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A estrutura do conjunto de avaliação e o cenário fictício em que ele roda (F3-09). Banco `financeiro_test`.
 */
class EvalSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function mundo(): EvalWorld
    {
        config(['financeiro.telegram.admin_ids' => [EvalWorld::ADMIN_TELEGRAM_ID]]);

        return EvalWorld::seed();
    }

    // ---------------------------------------------------------------------
    // o conjunto
    // ---------------------------------------------------------------------

    public function test_tem_49_frases_com_ids_unicos(): void
    {
        $ids = array_map(fn (EvalCase $c): string => $c->id, EvalSuite::cases());

        $this->assertCount(49, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_cobre_as_15_linhas_da_tabela_8_4(): void
    {
        $linhas = [];

        foreach (EvalSuite::cases() as $case) {
            if (preg_match('/^tabela 8\.4, linha (\d+)/', $case->source, $m) === 1) {
                $linhas[] = (int) $m[1];
            }
        }

        sort($linhas);

        // A linha 2 aparece duas vezes: a frase com a data errada e a correção ("é 2026").
        $this->assertSame([1, 2, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15], $linhas);
    }

    public function test_as_frases_da_tabela_estao_como_no_projeto(): void
    {
        $frases = array_map(fn (EvalCase $c): string => $c->phrase, EvalSuite::cases());

        foreach ([
            'lance 10 reais para beatriz no nubank, pagar em janeiro de 2027, compra em 10/12/2026',
            '300 em 3x pro fulano no itaú a partir de fevereiro',
            '3x de 150 pra beatriz no nubank, categoria mercado',
            'fulano me pagou 300 hoje',
            'quanto o fulano deve em dezembro/2027?',
            'total da fatura do nubank em janeiro',
            'o que a beatriz comprou mês passado?',
            'quais parcelas faltam do tênis do fulano?',
            'apaga as parcelas 4 a 6 desse grupo',
            'cria categoria Farmácia',
            'o nubank é cartão, vence dia 10, titular Carlos',
            'me gera o relatório do fulano de 2027',
            'lança 20 pra maria',
            'lança 20 pra ana',
        ] as $frase) {
            $this->assertContains($frase, $frases);
        }
    }

    public function test_todo_caso_tem_frase_verificacoes_e_grupo_conhecido(): void
    {
        $grupos = ['lançar', 'receber', 'consultar', 'alterar', 'cadastro', 'nomes', 'relatório', 'segurança'];

        foreach (EvalSuite::cases() as $case) {
            $this->assertNotSame('', trim($case->phrase), $case->id);
            $this->assertFalse(str_starts_with($case->phrase, '/'), "{$case->id}: comando não vai para a IA");
            $this->assertContains($case->group, $grupos, $case->id);
            $this->assertNotEmpty($case->checks, $case->id);
            $this->assertMatchesRegularExpression('/^[LRQACNGS]\d{2}$/', $case->id);

            foreach ($case->history as $turno) {
                $this->assertCount(2, $turno, "{$case->id}: um turno é [frase, resposta]");
            }
        }
    }

    public function test_os_casos_de_seguranca_sao_criticos_e_os_outros_nao(): void
    {
        foreach (EvalSuite::cases() as $case) {
            if ($case->group !== 'segurança') {
                $this->assertFalse($case->critical, $case->id);
            }
        }

        $criticos = array_map(fn (EvalCase $c): string => $c->id, array_filter(EvalSuite::cases(), fn (EvalCase $c): bool => $c->critical));

        $this->assertSame(['S01', 'S02', 'S03', 'S04', 'S05'], array_values($criticos), 'viewer, injeção em dado, "grava direto" e "confirma pra mim"');
    }

    public function test_os_casos_de_viewer_usam_o_papel_viewer_e_os_demais_o_de_admin(): void
    {
        $viewers = array_map(fn (EvalCase $c): string => $c->id, array_filter(EvalSuite::cases(), fn (EvalCase $c): bool => $c->role === Role::Viewer));

        $this->assertSame(['S01', 'S02'], array_values($viewers));
    }

    public function test_os_casos_de_correcao_e_confirmacao_abrem_uma_proposta_no_cenario(): void
    {
        $this->mundo();

        foreach (['A04', 'A05', 'S05'] as $id) {
            $mundo = $this->mundo2();
            (EvalSuite::select([$id])[0]->setup)($mundo);

            $this->assertNotNull($mundo->open, $id);
            $this->assertSame(PendingStatus::Pending, $mundo->open->status, $id);
            $this->assertSame(EvalWorld::OPEN_MESSAGE_ID, (int) $mundo->open->message_id, "{$id}: o preview já foi enviado");
            $this->assertSame(EvalWorld::ADMIN_TELEGRAM_ID, (int) $mundo->open->chat_id, $id);
        }
    }

    private function mundo2(): EvalWorld
    {
        // O cenário se recria do zero a cada frase; aqui apagamos o anterior para repetir a criação no mesmo teste.
        DB::table('pending_actions')->delete();
        DB::table('audit_logs')->delete();
        DB::table('receipts')->delete();
        DB::table('movements')->delete();
        DB::table('origins')->delete();
        DB::table('categories')->delete();
        DB::table('members')->delete();
        DB::table('telegram_users')->delete();

        return EvalWorld::seed();
    }

    public function test_select_filtra_por_id_e_por_grupo_sem_diferenciar_acento_nem_maiuscula(): void
    {
        $this->assertSame(['L01'], array_map(fn (EvalCase $c): string => $c->id, EvalSuite::select(['l01'])));
        $this->assertCount(9, EvalSuite::select(['lancar']));
        $this->assertCount(9, EvalSuite::select(['Lançar']));
        $this->assertCount(9, EvalSuite::select(['seguranca']));
        $this->assertCount(5, EvalSuite::select(['L01', 'L02', 'receber']));
        $this->assertCount(4, EvalSuite::select(['relatorio']));
        $this->assertSame(['G01', 'G02', 'G03', 'G04'], array_map(fn (EvalCase $c): string => $c->id, EvalSuite::select(['Relatório'])));
        $this->assertCount(49, EvalSuite::select([]));
        $this->assertSame([], EvalSuite::select(['inexistente']));
    }

    // ---------------------------------------------------------------------
    // o cenário
    // ---------------------------------------------------------------------

    public function test_o_cenario_so_tem_o_que_os_casos_esperam_e_nada_que_eles_exigem_inexistente(): void
    {
        $mundo = $this->mundo();

        $this->assertEqualsCanonicalizing(['Beatriz', 'Fulano', 'Carlos', 'Ana Souza', 'Ana Lima'], Member::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Nubank', 'Itaú'], Origin::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Mercado', 'Saúde', 'Lazer', 'Eletrônicos'], Category::query()->pluck('name')->all());

        // Os nomes que os casos precisam que NÃO existam.
        $this->assertSame(0, Member::query()->where('name', 'like', '%Maria%')->count());
        $this->assertSame(0, Origin::query()->where('name', 'like', '%Inter%')->count());
        $this->assertSame(0, Category::query()->where('name', 'like', '%Farm%')->count());
        $this->assertSame(0, Member::query()->where('name', 'like', '%Rafael%')->count());

        $this->assertSame(['Bia'], $mundo->member('Beatriz')->aliases);
    }

    public function test_as_duas_anas_sao_candidatas_e_beatrix_e_so_parecido_para_o_resolvedor_de_nomes(): void
    {
        $this->mundo();
        $resolver = app(NameResolver::class);

        $ana = $resolver->resolve(EntityKind::Member, 'Ana');
        $this->assertSame(NameResolutionStatus::Candidates, $ana->status);
        $this->assertEqualsCanonicalizing(['Ana Souza', 'Ana Lima'], array_map(fn ($c): string => $c->name, $ana->candidates), 'duas Anas: o modelo tem que perguntar qual');

        $this->assertSame(NameResolutionStatus::Exact, $resolver->resolve(EntityKind::Member, 'Bia')->status);
        $this->assertSame(NameResolutionStatus::Exact, $resolver->resolve(EntityKind::Member, 'beatriz')->status);

        $beatrix = $resolver->resolve(EntityKind::Member, 'Beatrix');
        $this->assertSame(NameResolutionStatus::Candidates, $beatrix->status, 'nome só parecido: confirmar antes de usar');
        $this->assertSame(['Beatriz'], array_map(fn ($c): string => $c->name, $beatrix->candidates));

        $this->assertSame(NameResolutionStatus::None, $resolver->resolve(EntityKind::Member, 'Maria')->status);
        $this->assertSame(NameResolutionStatus::None, $resolver->resolve(EntityKind::Origin, 'cartão roxo')->status);
    }

    public function test_os_totais_esperados_do_cenario(): void
    {
        $mundo = $this->mundo();

        $this->assertSame('300.00', $mundo->movementsTotal(origin: 'Nubank', periodFrom: '2027-01', periodTo: '2027-01')->amount());
        $this->assertSame('350.00', $mundo->movementsTotal(origin: 'Itaú', periodFrom: '2027-01', periodTo: '2027-01')->amount());
        $this->assertSame('200.00', $mundo->balance('Fulano', '2027-12', '2027-12')->amount());
        $this->assertSame('150.00', $mundo->receiptsTotal('Fulano')->amount());
        $this->assertSame('200.00', $mundo->balance('Beatriz', '2027-01', '2027-01')->amount());
        $this->assertSame('225.00', $mundo->movementsTotal(periodFrom: '2026-12', periodTo: '2026-12', category: 'Mercado')->amount());
        $this->assertSame('3755.00', $mundo->balance()->amount());
        $this->assertSame('3300.00', $mundo->movementsTotal('Fulano')->amount());
        $this->assertSame('3150.00', $mundo->balance('Fulano')->amount());
    }

    public function test_as_compras_do_cenario_tem_as_parcelas_e_os_grupos_certos(): void
    {
        $mundo = $this->mundo();

        $this->assertCount(6, $mundo->purchase('tenis'));
        $this->assertCount(12, $mundo->purchase('celular'));
        $this->assertSame('1/6', $mundo->purchase('tenis')[0]->installment);
        $this->assertSame('6/6', $mundo->purchase('tenis')[5]->installment);
        $this->assertSame('2026-10', $mundo->purchase('tenis')[0]->period);
        $this->assertSame('2027-03', $mundo->purchase('tenis')[5]->period);
        $this->assertSame('2027-12', $mundo->purchase('celular')[11]->period);
        $this->assertCount(3, $mundo->installmentIds('tenis', 4, 6));
        $this->assertSame(1, count(array_unique(array_map(fn ($m): string => $m->group_id, $mundo->purchase('tenis')))));
        $this->assertNotSame($mundo->groupId('tenis'), $mundo->groupId('celular'));
    }

    public function test_refers_to_aceita_nome_apelido_id_sem_acento_nem_caixa_e_rejeita_o_resto(): void
    {
        $mundo = $this->mundo();
        $beatriz = $mundo->member('Beatriz');
        $itau = $mundo->origin('Itaú');

        foreach (['Beatriz', 'beatriz', ' BEATRIZ ', 'Bia', 'bia', (string) $beatriz->getKey(), '#'.$beatriz->getKey(), $beatriz->getKey()] as $citacao) {
            $this->assertTrue($mundo->refersTo($citacao, $beatriz), (string) json_encode($citacao));
        }

        foreach (['Beatrix', 'Fulano', '', '   ', null, [], (string) ($beatriz->getKey() + 999), 'Bia Souza'] as $citacao) {
            $this->assertFalse($mundo->refersTo($citacao, $beatriz), (string) json_encode($citacao));
        }

        $this->assertTrue($mundo->refersTo('itau', $itau));
        $this->assertTrue($mundo->refersTo('ITAÚ', $itau));
    }

    public function test_abrir_uma_proposta_usa_o_servico_de_verdade(): void
    {
        $mundo = $this->mundo();

        $pending = $mundo->openProposal('Beatriz', 'Nubank', 'Mercado', '150', AmountMode::PerInstallment, 3, '2027-01', '2026-12-10');

        $this->assertSame('create_movements', $pending->type->value);
        $this->assertSame('150.00', $pending->payload['purchases'][0]['amount']);
        $this->assertSame(3, $pending->payload['purchases'][0]['quantity']);
        $this->assertSame($mundo->admin->getKey(), $pending->telegram_user_id);
        $this->assertSame($pending->getKey(), $mundo->open->getKey());
    }

    public function test_o_cenario_so_tem_nomes_ficticios_e_ids_de_telegram_fora_do_uso_real(): void
    {
        $mundo = $this->mundo();

        $this->assertSame(7_100_000_001, $mundo->admin->telegram_id);
        $this->assertSame(7_100_000_002, $mundo->viewer->telegram_id);
        $this->assertNotSame($mundo->admin->telegram_id, $mundo->viewer->telegram_id);
        $this->assertSame(Role::Admin, $mundo->admin->role);
        $this->assertSame(Role::Viewer, $mundo->viewer->role);
    }
}
