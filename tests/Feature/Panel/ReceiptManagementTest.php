<?php

namespace Tests\Feature\Panel;

use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Receipt;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Panel\Concerns\LeErrosDaSessao;
use Tests\TestCase;

/**
 * F6-07: o administrador registra, edita e apaga recebimentos pelo painel, com os mesmos erros e alertas da seção 7.1 do
 * bot. Recebimento não tem parcelas nem escopo: cada um é independente. (Lançamentos: `MovementManagementTest`; rotas e
 * 403: `LedgerScreensTest`.) Nomes e valores fictícios; "hoje" é congelado em 2026-12-15.
 */
class ReceiptManagementTest extends TestCase
{
    use LeErrosDaSessao;
    use RefreshDatabase;

    private User $admin;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00'));
        $this->withoutVite();

        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        $this->devedor = Member::factory()->create(['name' => 'Beatriz']);
    }

    // ------------------------------------------------------------------ montagem

    /** O corpo do formulário (o mesmo para registrar e para editar). */
    private function corpo(array $mudancas = []): array
    {
        return [
            'value' => '300,00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-14',
            'member_id' => $this->devedor->id,
            'description' => 'Pix',
            ...$mudancas,
        ];
    }

    private function recebimento(array $atributos = []): Receipt
    {
        return Receipt::factory()->for($this->devedor)->create([
            'value' => '300.00',
            'period' => '2026-12',
            'date_receipt' => '2026-12-14',
            'description' => 'Pix',
            ...$atributos,
        ]);
    }

    /** @return list<array<string, mixed>> todas as linhas (inclusive as apagadas), sem as datas de controle */
    private function estado(): array
    {
        return Receipt::withTrashed()->orderBy('id')->get()
            ->map(fn (Receipt $r): array => [
                ...$r->only(['id', 'value', 'period', 'member_id', 'description']),
                'date_receipt' => $r->date_receipt?->toDateString(),
                'deleted_at' => $r->deleted_at?->toDateTimeString(),
            ])
            ->all();
    }

    private function gravar(string $metodo, string $uri, array $corpo = []): TestResponse
    {
        return $this->actingAs($this->admin)->from('/recebimentos')->call($metodo, $uri, $corpo);
    }

    private function registrar(array $mudancas = []): TestResponse
    {
        return $this->gravar('post', '/recebimentos', $this->corpo($mudancas));
    }

    /** Edita mandando o recebimento aberto, igualzinho, mais o que muda. */
    private function editar(Receipt $recebimento, array $mudancas = []): TestResponse
    {
        return $this->gravar('put', "/recebimentos/{$recebimento->id}", [
            'value' => str_replace('.', ',', (string) $recebimento->value),
            'period' => $recebimento->period,
            'date_receipt' => $recebimento->date_receipt->toDateString(),
            'member_id' => $recebimento->member_id,
            'description' => $recebimento->description,
            ...$mudancas,
        ]);
    }

    private function assertNadaGravado(array $antes): void
    {
        $this->assertSame($antes, $this->estado());
        $this->assertSame(0, AuditLog::query()->count(), 'nada pode ter ido para o histórico');
    }

    private function assinatura(): string
    {
        return $this->errosDaSessao()['assinatura'][0];
    }

    // ------------------------------------------------------------------ registrar

    public function test_registra_um_recebimento_e_avisa_na_tela(): void
    {
        $this->registrar()
            ->assertRedirect('/recebimentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Recebimento registrado.');

        $linha = Receipt::query()->sole();

        $this->assertSame('300.00', (string) $linha->value);
        $this->assertSame('2026-12', $linha->period);
        $this->assertSame('2026-12-14', $linha->date_receipt->toDateString());
        $this->assertSame($this->devedor->id, $linha->member_id);
        $this->assertSame('Pix', $linha->description);
    }

    public function test_o_valor_aceita_o_jeito_de_escrever_do_bot_e_a_descricao_em_branco_vira_nula(): void
    {
        $this->registrar(['value' => 'R$ 1.250,50', 'description' => '  '])->assertSessionHasNoErrors();

        $linha = Receipt::query()->sole();

        $this->assertSame('1250.50', (string) $linha->value);
        $this->assertNull($linha->description);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> o que muda no corpo e o campo que reclama */
    public static function pedidosInvalidos(): array
    {
        return [
            'valor ilegível' => [['value' => 'abc'], 'value'],
            'valor negativo' => [['value' => '-5'], 'value'],
            'sem valor' => [['value' => ''], 'value'],
            'data inexistente' => [['date_receipt' => '2026-02-30'], 'date_receipt'],
            'data em outro formato' => [['date_receipt' => '14/12/2026'], 'date_receipt'],
            'sem data' => [['date_receipt' => ''], 'date_receipt'],
            'competência com mês 13' => [['period' => '2026-13'], 'period'],
            'competência sem hífen' => [['period' => '202612'], 'period'],
            'sem competência' => [['period' => ''], 'period'],
            'devedor que não existe' => [['member_id' => 99999], 'member_id'],
            'sem devedor' => [['member_id' => ''], 'member_id'],
            'descrição enorme' => [['description' => 'sera trocado'], 'description'],
        ];
    }

    #[DataProvider('pedidosInvalidos')]
    public function test_pedido_mal_formado_e_recusado_e_nada_e_gravado(array $mudancas, string $campo): void
    {
        if ($campo === 'description') {
            $mudancas['description'] = str_repeat('x', 256);
        }

        $this->registrar($mudancas)->assertSessionHasErrors($campo);

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_pedido_sem_a_descricao_e_recusado(): void
    {
        $corpo = $this->corpo();
        unset($corpo['description']);

        $this->gravar('post', '/recebimentos', $corpo)->assertSessionHasErrors('description');

        $this->assertSame(0, Receipt::query()->count());
    }

    public function test_valor_zero_e_um_erro_com_a_mensagem_do_bot(): void
    {
        $this->registrar(['value' => '0'])->assertSessionHasErrors(['form' => 'O valor precisa ser de pelo menos R$ 0,01.']);

        $this->assertSame(0, Receipt::query()->count());
    }

    public function test_devedor_arquivado_e_um_erro(): void
    {
        $this->devedor->forceFill(['archived_at' => now()])->save();

        $this->registrar()->assertSessionHasErrors(['form' => 'Devedor «Beatriz» está arquivado.']);

        $this->assertSame(0, Receipt::query()->count());
    }

    // ------------------------------------------------------------------ alertas

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function alertas(): array
    {
        return [
            'valor alto' => [['value' => '60.000,00'], 'O valor informado (R$ 60.000,00) passa de R$ 50.000,00.'],
            'data do recebimento muito à frente' => [['date_receipt' => '2026-12-30'], 'A data do recebimento (30/12/2026) está a mais de 7 dias à frente de hoje.'],
            'competência a mais de 60 meses' => [['period' => '2032-02'], 'O período (02/2032) está a mais de 60 meses à frente.'],
        ];
    }

    #[DataProvider('alertas')]
    public function test_cada_alerta_nao_grava_e_com_a_assinatura_grava(array $mudancas, string $aviso): void
    {
        $this->registrar($mudancas)
            ->assertRedirect('/recebimentos')
            ->assertSessionHasErrors(['alertas' => $aviso, 'assinatura']);

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(0, AuditLog::query()->count());

        $this->registrar([...$mudancas, 'confirm' => $this->assinatura()])->assertSessionHasNoErrors();

        $this->assertSame(1, Receipt::query()->count());
        $this->assertSame(1, AuditLog::query()->count());
    }

    public function test_alerta_novo_depois_da_confirmacao_pede_confirmacao_de_novo(): void
    {
        $this->registrar(['value' => '60.000,00']);
        $assinatura = $this->assinatura();

        $this->registrar(['value' => '60.000,00', 'period' => '2032-02', 'confirm' => $assinatura])->assertSessionHasErrors(['alertas', 'assinatura']);

        $this->assertNotSame($assinatura, $this->assinatura());
        $this->assertSame(0, Receipt::query()->count());
    }

    public function test_possivel_duplicata_pede_confirmacao(): void
    {
        $this->registrar()->assertSessionHasNoErrors();

        $this->registrar()->assertSessionHasErrors(['alertas' => 'Parece repetido: já existe um recebimento com o mesmo devedor, valor, competência e data criado há menos de 10 minutos.']);

        $this->assertSame(1, Receipt::query()->count());
    }

    public function test_erro_ganha_do_alerta(): void
    {
        $this->devedor->forceFill(['archived_at' => now()])->save();

        $this->registrar(['value' => '60.000,00'])->assertSessionHasErrors('form')->assertSessionDoesntHaveErrors('alertas');
    }

    // ------------------------------------------------------------------ editar

    public function test_edita_todos_os_campos(): void
    {
        $recebimento = $this->recebimento();
        $outro = Member::factory()->create(['name' => 'Carlos']);

        $this->editar($recebimento, [
            'value' => '450,25',
            'period' => '2027-01',
            'date_receipt' => '2026-12-13',
            'member_id' => $outro->id,
            'description' => 'Transferência',
        ])
            ->assertRedirect('/recebimentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Alterações salvas.');

        $linha = $recebimento->fresh();

        $this->assertSame(['450.25', '2027-01', '2026-12-13', $outro->id, 'Transferência'], [(string) $linha->value, $linha->period, $linha->date_receipt->toDateString(), $linha->member_id, $linha->description]);
    }

    public function test_so_o_campo_mudado_e_gravado_e_a_descricao_em_branco_limpa(): void
    {
        $recebimento = $this->recebimento();

        $this->editar($recebimento, ['description' => ''])->assertSessionHasNoErrors();

        $linha = $recebimento->fresh();

        $this->assertNull($linha->description);
        $this->assertSame(['300.00', '2026-12'], [(string) $linha->value, $linha->period]);

        $logs = AuditLog::query()->sole();

        $this->assertSame(['description' => 'Pix'], array_diff_assoc($logs->before, $logs->after));
    }

    public function test_salvar_sem_mudar_nada_avisa_e_nao_grava(): void
    {
        $recebimento = $this->recebimento();
        $antes = $this->estado();

        $this->editar($recebimento)
            ->assertRedirect('/recebimentos')
            ->assertInertiaFlash('toast.type', 'info')
            ->assertInertiaFlash('toast.message', 'Nada mudou.');

        $this->assertNadaGravado($antes);
    }

    public function test_recebimento_de_devedor_arquivado_continua_editavel_em_outro_campo(): void
    {
        $recebimento = $this->recebimento();
        $this->devedor->forceFill(['archived_at' => now()])->save();

        $this->editar($recebimento, ['description' => 'Corrigido'])->assertSessionHasNoErrors();

        $this->assertSame('Corrigido', $recebimento->fresh()->description);
        $this->assertSame($this->devedor->id, $recebimento->fresh()->member_id);
    }

    public function test_trocar_para_um_devedor_arquivado_e_um_erro(): void
    {
        $recebimento = $this->recebimento();
        $arquivado = Member::factory()->create(['name' => 'Antigo', 'archived_at' => now()]);
        $antes = $this->estado();

        $this->editar($recebimento, ['member_id' => $arquivado->id])->assertSessionHasErrors(['form' => 'Devedor «Antigo» está arquivado.']);

        $this->assertNadaGravado($antes);
    }

    public function test_valor_zero_na_edicao_e_um_erro(): void
    {
        $recebimento = $this->recebimento();
        $antes = $this->estado();

        $this->editar($recebimento, ['value' => '0'])->assertSessionHasErrors(['form' => 'O valor precisa ser de pelo menos R$ 0,01.']);

        $this->assertNadaGravado($antes);
    }

    public function test_alerta_na_edicao_pede_confirmacao_e_com_ela_grava(): void
    {
        $recebimento = $this->recebimento();
        $antes = $this->estado();

        $this->editar($recebimento, ['value' => '60.000,00'])->assertSessionHasErrors(['alertas' => 'O valor informado (R$ 60.000,00) passa de R$ 50.000,00.']);
        $this->assertNadaGravado($antes);

        $this->editar($recebimento, ['value' => '60.000,00', 'confirm' => $this->assinatura()])->assertSessionHasNoErrors();

        $this->assertSame('60000.00', (string) $recebimento->fresh()->value);
    }

    public function test_editar_a_descricao_nao_reacende_alertas_do_que_ja_estava_gravado(): void
    {
        $recebimento = $this->recebimento(['value' => '60000.00']);

        $this->editar($recebimento, ['description' => 'Só a descrição'])->assertSessionHasNoErrors();

        $this->assertSame('Só a descrição', $recebimento->fresh()->description);
    }

    public function test_recebimento_apagado_ou_inexistente_da_404(): void
    {
        $recebimento = $this->recebimento();
        $recebimento->delete();

        $this->editar($recebimento)->assertNotFound();
        $this->gravar('delete', "/recebimentos/{$recebimento->id}")->assertNotFound();
        $this->gravar('put', '/recebimentos/99999', $this->corpo())->assertNotFound();
    }

    // ------------------------------------------------------------------ apagar

    public function test_apaga_sem_remover_do_banco(): void
    {
        $recebimento = $this->recebimento();
        $outro = $this->recebimento(['description' => 'Outro']);

        $this->gravar('delete', "/recebimentos/{$recebimento->id}")
            ->assertRedirect('/recebimentos')
            ->assertInertiaFlash('toast.type', 'success')
            ->assertInertiaFlash('toast.message', 'Recebimento apagado.');

        $this->assertSoftDeleted($recebimento);
        $this->assertNotSoftDeleted($outro);
        $this->assertSame(2, Receipt::withTrashed()->count());
    }

    // ------------------------------------------------------------------ histórico (auditoria do painel)

    public function test_registrar_deixa_uma_linha_do_painel(): void
    {
        $this->registrar();

        $linha = AuditLog::query()->sole();

        $this->assertSame($this->admin->id, $linha->user_id);
        $this->assertNull($linha->telegram_user_id);
        $this->assertNull($linha->pending_action_id, 'sem pendência: o /desfazer do bot não alcança');
        $this->assertSame('create', $linha->action);
        $this->assertSame(Receipt::query()->sole()->id, $linha->subject_id);
        $this->assertNull($linha->before);
        $this->assertSame('300.00', $linha->after['value']);
    }

    public function test_editar_registra_o_antes_e_o_depois_e_apagar_registra_a_data(): void
    {
        $recebimento = $this->recebimento();

        $this->editar($recebimento, ['value' => '350,00']);
        $this->gravar('delete', "/recebimentos/{$recebimento->id}");

        [$edicao, $exclusao] = AuditLog::query()->orderBy('id')->get()->all();

        $this->assertSame('update', $edicao->action);
        $this->assertSame(['300.00', '350.00'], [$edicao->before['value'], $edicao->after['value']]);
        $this->assertSame('delete', $exclusao->action);
        $this->assertNull($exclusao->before['deleted_at']);
        $this->assertNotNull($exclusao->after['deleted_at']);
        $this->assertSame([$this->admin->id], [$edicao->user_id]);
    }

    /** @return array<string, array{0: string}> */
    public static function gravacoes(): array
    {
        return ['registrar' => ['registrar'], 'editar' => ['editar'], 'apagar' => ['apagar']];
    }

    /** Ou a mudança e o registro ficam os dois, ou nenhum: nada muda sem deixar rastro. */
    #[DataProvider('gravacoes')]
    public function test_se_o_registro_falhar_a_mudanca_nao_fica(string $acao): void
    {
        $recebimento = $this->recebimento();
        $antes = $this->estado();

        DB::listen(function ($consulta): void {
            if (str_starts_with($consulta->sql, 'insert into `audit_logs`')) {
                throw new RuntimeException('o histórico falhou');
            }
        });

        $this->withoutExceptionHandling();

        try {
            match ($acao) {
                'registrar' => $this->registrar(['value' => '75,00']),
                'editar' => $this->editar($recebimento, ['value' => '350,00']),
                'apagar' => $this->gravar('delete', "/recebimentos/{$recebimento->id}"),
            };
            $this->fail('o erro do histórico devia subir');
        } catch (RuntimeException $e) {
            $this->assertSame('o histórico falhou', $e->getMessage());
        }

        $this->assertNadaGravado($antes);
    }

    // ------------------------------------------------------------------ log

    /** 🔒 O log registra só a ação e quantas linhas: nunca valor, devedor nem descrição. */
    public function test_o_log_traz_so_acao_linhas_e_autor(): void
    {
        Log::spy();

        $this->registrar(['value' => '987,65', 'description' => 'Segredo do Beltrano']);

        Log::shouldHaveReceived('info')
            ->withArgs(fn (string $mensagem, array $contexto = []): bool => $mensagem === 'painel.recebimento_gravado'
                && $contexto === ['acao' => 'create', 'linhas' => 1, 'por' => $this->admin->id]
                && ! str_contains((string) json_encode($contexto), 'Segredo'))
            ->once();
    }

    public function test_recusa_alerta_e_nada_mudou_nao_deixam_log_de_gravacao(): void
    {
        $recebimento = $this->recebimento();

        Log::spy();

        $this->registrar(['value' => '0'])->assertSessionHasErrors('form');
        $this->registrar(['value' => '60.000,00'])->assertSessionHasErrors('alertas');
        $this->editar($recebimento)->assertSessionHasNoErrors();

        Log::shouldNotHaveReceived('info');
    }
}
