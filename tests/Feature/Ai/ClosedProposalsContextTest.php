<?php

namespace Tests\Feature\Ai;

use App\Ai\Context\AgentContextBuilder;
use App\Ai\Context\PendingActionsContext;
use App\Domain\Enums\Role;
use App\Domain\Proposals\UndoProposal;
use App\Models\Member;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * As propostas **encerradas há pouco** que o agente enxerga. O clique em ✅ ou ❌ não entra no histórico da
 * conversa: sem o desfecho no bloco automático, o modelo oferecia lançar de novo o que já estava gravado
 * (teste manual de 2026-12-14). Aqui as propostas passam pelo serviço de verdade. Só dados fictícios.
 * Banco `financeiro_test`.
 */
class ClosedProposalsContextTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private const HEADER = 'Propostas deste chat encerradas há pouco';

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        config(['financeiro.ai.history_minutes' => 120]);
        $this->as('14:00');

        $this->devedor = Member::factory()->create(['name' => 'Beatriz Exemplo']);
    }

    private function as(string $hora): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-10 {$hora}:00", 'America/Sao_Paulo'));
    }

    private function texto(?TelegramUser $usuario = null, ?int $chat = null): string
    {
        $usuario ??= $this->autor;

        return (new PendingActionsContext)->render($usuario, $chat ?? (int) $usuario->telegram_id, CarbonImmutable::now());
    }

    private function confirmar(PendingAction $proposta): void
    {
        $this->servico->confirm($proposta->id, $this->autor->telegram_id);
    }

    public function test_sem_nada_encerrado_o_bloco_nao_ganha_a_segunda_lista(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor));

        $this->assertStringNotContainsString(self::HEADER, $this->texto());
    }

    public function test_confirmada_aparece_como_ja_gravada_com_a_hora_do_clique_e_sem_id(): void
    {
        $proposta = $this->propor($this->propostaDeLancar($this->devedor, '10'));
        $this->as('14:07');
        $this->confirmar($proposta);

        $texto = $this->texto();

        $this->assertStringContainsString('Propostas aguardando clique neste chat: nenhuma.', $texto);
        $this->assertStringContainsString(self::HEADER, $texto);
        $this->assertStringContainsString('- lançar compras, às 14:07: CONFIRMADA: já está gravada', $texto);
        $this->assertStringContainsString('"10.00"', $texto, 'os dados permitem reconhecer o pedido');
        $this->assertStringNotContainsString($proposta->id, $texto, 'encerrada não se corrige: sem id');
    }

    public function test_cancelada_diz_que_nada_foi_gravado(): void
    {
        $proposta = $this->propor($this->propostaDeLancar($this->devedor));
        $this->as('14:05');
        $this->servico->cancel($proposta->id, $this->autor->telegram_id);

        $texto = $this->texto();

        $this->assertStringContainsString('- lançar compras, às 14:05: cancelada: nada foi gravado', $texto);
        $this->assertStringNotContainsString('CONFIRMADA', $texto);
    }

    public function test_recusada_na_gravacao_diz_que_nada_foi_gravado(): void
    {
        $proposta = $this->propor($this->propostaDeLancar($this->devedor));
        $this->arquivar($this->devedor);
        $this->confirmar($proposta);

        $this->assertStringContainsString('recusada na gravação: nada foi gravado', $this->texto());
    }

    public function test_vencida_aparece_com_ou_sem_a_varredura(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor));
        $this->as('14:45');

        $antesDaVarredura = $this->texto();
        $this->servico->expireOverdue();
        $depoisDaVarredura = $this->texto();

        $this->assertStringContainsString('às 14:30: venceu sem confirmação: nada foi gravado', $antesDaVarredura);
        $this->assertStringContainsString('às 14:45: venceu sem confirmação: nada foi gravado', $depoisDaVarredura);
    }

    public function test_confirmada_e_depois_desfeita_nao_conta_como_gravada(): void
    {
        $proposta = $this->propor($this->propostaDeLancar($this->devedor));
        $this->confirmar($proposta);

        $this->as('14:02');
        $desfazer = $this->propor(new UndoProposal($proposta->id, (int) $this->autor->getKey()));
        $this->confirmar($desfazer);

        $texto = $this->texto();

        $this->assertStringContainsString('- lançar compras, às 14:00: foi confirmada e depois DESFEITA', $texto);
        $this->assertStringNotContainsString('lançar compras, às 14:00: CONFIRMADA', $texto);
        $this->assertStringNotContainsString($proposta->id, $texto, 'o payload do desfazer (que leva o id) não vai');
        $this->assertSame(1, substr_count($texto, '  dados: '), 'só a compra mostra dados');
    }

    public function test_so_vale_o_que_foi_encerrado_dentro_da_janela_da_memoria(): void
    {
        $this->confirmar($this->propor($this->propostaDeLancar($this->devedor)));

        $this->as('16:00');
        $this->assertStringContainsString(self::HEADER, $this->texto(), '120 minutos exatos ainda contam');

        $this->as('16:01');
        $this->assertStringNotContainsString(self::HEADER, $this->texto());
    }

    public function test_nunca_mostra_a_de_outra_pessoa_nem_de_outro_chat(): void
    {
        $this->confirmar($this->propor($this->propostaDeLancar($this->devedor)));
        $outraPessoa = TelegramUser::factory()->admin()->create();

        $this->assertStringNotContainsString(self::HEADER, $this->texto($outraPessoa, (int) $this->autor->telegram_id));
        $this->assertStringNotContainsString(self::HEADER, $this->texto(chat: (int) $this->autor->telegram_id + 1));
    }

    public function test_so_as_decididas_por_ultimo_aparecem_e_avisa_que_ha_mais(): void
    {
        for ($i = 1; $i <= PendingActionsContext::MAX_CLOSED + 2; $i++) {
            $proposta = $this->propor($this->propostaDeLancar($this->devedor, (string) $i));
            $this->as(sprintf('14:%02d', $i));
            $this->servico->cancel($proposta->id, $this->autor->telegram_id);
        }

        $texto = $this->texto();

        $this->assertSame(PendingActionsContext::MAX_CLOSED, substr_count($texto, ': cancelada: nada foi gravado'));
        $this->assertStringContainsString('às 14:07', $texto);
        $this->assertStringNotContainsString('às 14:02', $texto);
        $this->assertLessThan(strpos($texto, 'às 14:03'), strpos($texto, 'às 14:07'), 'a última decisão vem primeiro');
        $this->assertStringContainsString('há outras encerradas antes destas', $texto);
    }

    public function test_dados_grandes_de_uma_encerrada_sao_cortados_curto(): void
    {
        PendingAction::factory()->for($this->autor, 'user')->confirmed()->create(['payload' => ['ids' => range(100_000, 100_900)]]);

        $texto = $this->texto();

        $this->assertStringContainsString('dados cortados', $texto);
        $this->assertLessThan(PendingActionsContext::MAX_CLOSED_PAYLOAD_CHARS + 400, mb_strlen($texto));
    }

    public function test_o_desfecho_vai_no_bloco_automatico_e_nao_no_prompt_de_sistema(): void
    {
        $proposta = $this->propor($this->propostaDeLancar($this->devedor));
        $construtor = app(AgentContextBuilder::class);
        $antes = $construtor->build($this->autor, Role::Admin, (int) $this->autor->telegram_id);

        $this->confirmar($proposta);
        $depois = $construtor->build($this->autor, Role::Admin, (int) $this->autor->telegram_id);

        $this->assertStringContainsString('CONFIRMADA: já está gravada', $depois->volatile);
        $this->assertSame($antes->system, $depois->system, 'o prefixo em cache não muda com o clique');
    }
}
