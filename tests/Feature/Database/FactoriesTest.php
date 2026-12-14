<?php

namespace Tests\Feature\Database;

use App\Domain\Enums\OriginKind;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\Role;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\LlmUsage;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Factories de desenvolvimento (F1-03). Roda no banco financeiro_test (ver a trava em
 * Tests\TestCase). Servem de rede de segurança: se uma migration futura exigir uma coluna nova,
 * a factory que não a preencher quebra aqui e não só nos testes das fases seguintes.
 */
class FactoriesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string<Model>}> */
    public static function modelos(): array
    {
        return [
            'membro' => [Member::class],
            'categoria' => [Category::class],
            'origem' => [Origin::class],
            'lançamento' => [Movement::class],
            'recebimento' => [Receipt::class],
            'usuário do Telegram' => [TelegramUser::class],
            'pendência' => [PendingAction::class],
            'auditoria' => [AuditLog::class],
            'uso da IA' => [LlmUsage::class],
        ];
    }

    #[DataProvider('modelos')]
    public function test_toda_factory_cria_um_registro_valido(string $modelo): void
    {
        $criado = $modelo::factory()->create();

        $this->assertModelExists($criado);
        $this->assertNotNull($modelo::query()->find($criado->getKey()));
    }

    // ---------------------------------------------------------------------
    // Lançamentos
    // ---------------------------------------------------------------------

    public function test_lancamento_padrao_e_compra_a_vista_paga_no_mes_seguinte(): void
    {
        $lancamento = Movement::factory()->create()->fresh();

        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $lancamento->value);
        $this->assertSame('1/1', $lancamento->installment);
        $this->assertTrue(Str::isUuid($lancamento->group_id));
        $this->assertSame($lancamento->date_buy->copy()->addMonthNoOverflow()->format('Y-m'), $lancamento->period);
        $this->assertNotNull($lancamento->member);
        $this->assertNotNull($lancamento->origin);
        $this->assertNotNull($lancamento->category);
    }

    public function test_periodo_acompanha_a_data_da_compra_quando_ela_e_sobrescrita(): void
    {
        $this->assertSame('2027-01', Movement::factory()->create(['date_buy' => '2026-12-10'])->period);
        // 31/01 + 1 mês não pode "estourar" para março.
        $this->assertSame('2027-02', Movement::factory()->create(['date_buy' => '2027-01-31'])->period);
        // Período informado vence a regra.
        $this->assertSame('2030-05', Movement::factory()->create(['date_buy' => '2026-12-10', 'period' => '2030-05'])->period);
    }

    public function test_sem_for_cria_um_de_cada_e_com_for_nao_cria_relacoes_extras(): void
    {
        Movement::factory()->create();

        $this->assertSame(1, Member::count());
        $this->assertSame(1, Origin::count());
        $this->assertSame(1, Category::count());

        $membro = Member::factory()->create();
        $origem = Origin::factory()->create();
        $categoria = Category::factory()->create();
        Movement::factory()->for($membro)->for($origem)->for($categoria)->create();

        // Cada contagem subiu só 1 (o que criei à mão): o `for()` não gerou relações extras.
        $this->assertSame(2, Member::count());
        $this->assertSame(2, Origin::count());
        $this->assertSame(2, Category::count());
    }

    public function test_parcelas_iguais_atravessam_a_virada_do_ano_no_mesmo_grupo(): void
    {
        $membro = Member::factory()->create();

        Movement::factory()->installments(3, '2026-11')->for($membro)->create();

        $parcelas = Movement::query()->orderBy('id')->get();
        $this->assertSame(['2026-11', '2026-12', '2027-01'], $parcelas->pluck('period')->all());
        $this->assertSame(['1/3', '2/3', '3/3'], $parcelas->pluck('installment')->all());
        $this->assertCount(1, $parcelas->pluck('group_id')->unique());
        $this->assertCount(1, $parcelas->pluck('value')->unique());
        $this->assertCount(1, $parcelas->map(fn (Movement $m): string => $m->date_buy->toDateString())->unique());
        $this->assertSame([$membro->id], $parcelas->pluck('member_id')->unique()->all());
    }

    public function test_parcela_avulsa_recebe_periodo_e_grupo_informados(): void
    {
        $grupo = (string) Str::uuid();

        $parcela = Movement::factory()->installment(2, 12, '2026-12', $grupo)->create();

        $this->assertSame('2/12', $parcela->installment);
        $this->assertSame('2027-01', $parcela->period);
        $this->assertSame($grupo, $parcela->group_id);

        // Sem grupo informado, mantém o uuid sorteado pela definição.
        $this->assertTrue(Str::isUuid(Movement::factory()->installment(1, 2, '2026-12')->create()->group_id));
    }

    public function test_estados_de_lancamento(): void
    {
        $semOrigem = Movement::factory()->withoutOrigin()->withoutCategory()->create();
        $apagado = Movement::factory()->deleted()->create();

        $this->assertNull($semOrigem->origin_id);
        $this->assertNull($semOrigem->category_id);
        $this->assertTrue(Movement::withTrashed()->findOrFail($apagado->id)->trashed());
        // Só o lançamento sem origem aparece nas consultas normais.
        $this->assertSame(1, Movement::count());
    }

    // ---------------------------------------------------------------------
    // Entidades e recebimentos
    // ---------------------------------------------------------------------

    public function test_membro_com_apelidos_e_arquivado(): void
    {
        $membro = Member::factory()->withAliases('Bia', 'Be')->archived()->create()->fresh();

        $this->assertSame(['Bia', 'Be'], $membro->aliases);
        $this->assertTrue($membro->isArchived());
        $this->assertNull(Member::factory()->create()->fresh()->aliases);
        $this->assertTrue(Category::factory()->archived()->create()->isArchived());
        $this->assertTrue(Origin::factory()->archived()->create()->isArchived());
    }

    public function test_origem_padrao_e_cartao_com_vencimento_valido_e_os_estados_trocam_o_tipo(): void
    {
        foreach (Origin::factory()->count(20)->create() as $origem) {
            $this->assertSame(OriginKind::Card, $origem->fresh()->kind);
            $this->assertGreaterThanOrEqual(1, $origem->payday);
            $this->assertLessThanOrEqual(31, $origem->payday);
            $this->assertNull($origem->member_id);
        }

        $this->assertSame(OriginKind::Bank, Origin::factory()->bank()->create()->kind);

        $lote = Origin::factory()->batch()->create()->fresh();
        $this->assertSame(OriginKind::Batch, $lote->kind);
        $this->assertNull($lote->payday);

        $titular = Member::factory()->create();
        $this->assertSame($titular->id, Origin::factory()->for($titular)->create()->member_id);
    }

    public function test_recebimento_padrao_e_apagado(): void
    {
        $recebimento = Receipt::factory()->create()->fresh();

        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $recebimento->value);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}$/', $recebimento->period);
        $this->assertNotNull($recebimento->member);

        $apagado = Receipt::factory()->deleted()->create();
        $this->assertTrue(Receipt::withTrashed()->findOrFail($apagado->id)->trashed());
        $this->assertSame(1, Receipt::count());
    }

    // ---------------------------------------------------------------------
    // Tabelas de controle
    // ---------------------------------------------------------------------

    public function test_usuarios_do_telegram_tem_ids_unicos_acima_de_um_bilhao(): void
    {
        $usuarios = TelegramUser::factory()->count(20)->create();

        $this->assertCount(20, $usuarios->pluck('telegram_id')->unique());
        $this->assertGreaterThanOrEqual(1_000_000_000, $usuarios->min('telegram_id'));
        $this->assertSame(Role::Viewer, $usuarios->first()->role);
        $this->assertSame(Role::Admin, TelegramUser::factory()->admin()->create()->role);
        $this->assertSame(Role::Viewer, TelegramUser::factory()->admin()->viewer()->create()->role);
    }

    public function test_pendencia_padrao_vale_por_30_minutos_e_usa_o_id_do_usuario_como_chat(): void
    {
        $this->travelTo('2026-12-10 10:00:00');

        $pendencia = PendingAction::factory()->create()->fresh();

        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame($pendencia->user->telegram_id, $pendencia->chat_id);
        $this->assertSame('2026-12-10 10:30:00', $pendencia->expires_at->toDateTimeString());
        $this->assertNull($pendencia->executed_at);
    }

    public function test_estados_da_pendencia(): void
    {
        $confirmada = PendingAction::factory()->confirmed()->create()->fresh();
        $this->assertSame(PendingStatus::Confirmed, $confirmada->status);
        $this->assertNotNull($confirmada->executed_at);

        $this->assertSame(PendingStatus::Cancelled, PendingAction::factory()->cancelled()->create()->status);

        $expirada = PendingAction::factory()->expired()->create()->fresh();
        $this->assertSame(PendingStatus::Expired, $expirada->status);
        $this->assertTrue($expirada->expires_at->isPast());

        $falhou = PendingAction::factory()->failed()->create()->fresh();
        $this->assertSame(PendingStatus::Failed, $falhou->status);
        $this->assertNotNull($falhou->result);
    }

    public function test_auditoria_padrao_e_uma_criacao(): void
    {
        $log = AuditLog::factory()->create()->fresh();

        $this->assertSame('create', $log->action);
        $this->assertNull($log->before);
        $this->assertNotNull($log->after);
        $this->assertNotNull($log->telegramUser);
    }

    public function test_custo_da_ia_segue_a_tabela_de_precos_do_haiku_sem_float(): void
    {
        // 3000 × US$ 0,10/Mtok + 300 × US$ 0,50/Mtok = US$ 0,00045.
        $uso = LlmUsage::factory()->create(['input_tokens' => 3000, 'output_tokens' => 300])->fresh();

        $this->assertSame('0.000450', $uso->cost_usd);
        $this->assertSame('claude-haiku-5-5', $uso->model);
        $this->assertMatchesRegularExpression('/^\d+\.\d{6}$/', LlmUsage::factory()->create()->fresh()->cost_usd);
    }

    public function test_custo_da_ia_com_cache_usa_a_tarifa_de_cada_faixa(): void
    {
        // 740 × 0,10 + 15.000 × 0,01 + 150 × 0,50 = 299 milionésimos de dólar.
        $uso = LlmUsage::factory()->withCache(15_000)->create(['input_tokens' => 740, 'output_tokens' => 150])->fresh();

        $this->assertSame(15_000, $uso->cache_read_tokens);
        $this->assertSame('0.000299', $uso->cost_usd);
    }
}
