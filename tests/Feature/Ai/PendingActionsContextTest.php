<?php

namespace Tests\Feature\Ai;

use App\Ai\Context\PendingActionsContext;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\PendingType;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F3-02: as propostas abertas que o agente enxerga (para "é 2026" virar `revise_proposal`). Cada um vê
 * só as suas, neste chat, ainda no prazo. Só dados fictícios. Banco `financeiro_test`.
 */
class PendingActionsContextTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $agora;

    private TelegramUser $usuario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agora = CarbonImmutable::parse('2026-12-10 14:32:00', 'America/Sao_Paulo');
        $this->travelTo($this->agora);

        $this->usuario = TelegramUser::factory()->admin()->create();
    }

    private function texto(?int $respondeuA = null, ?TelegramUser $usuario = null, ?int $chat = null): string
    {
        $usuario ??= $this->usuario;

        return (new PendingActionsContext)->render($usuario, $chat ?? (int) $usuario->telegram_id, $this->agora, $respondeuA);
    }

    /** @param  array<string, mixed>  $atributos */
    private function proposta(array $atributos = [], ?TelegramUser $dono = null): PendingAction
    {
        return PendingAction::factory()->for($dono ?? $this->usuario, 'user')->create($atributos + [
            'type' => PendingType::CreateMovements,
            'payload' => ['purchases' => [['amount' => '100.00', 'member_id' => 7]]],
        ]);
    }

    public function test_sem_propostas_abertas_diz_que_nao_ha(): void
    {
        $this->assertSame('Propostas aguardando clique neste chat: nenhuma.', $this->texto());
    }

    public function test_lista_a_proposta_aberta_com_id_tipo_prazo_e_os_dados(): void
    {
        $proposta = $this->proposta(['message_id' => 4321]);

        $texto = $this->texto();

        $this->assertStringContainsString('Propostas aguardando clique neste chat (a mais recente primeiro):', $texto);
        $this->assertStringContainsString(
            "- id {$proposta->id}: lançar compras (create_movements); expira às 15:02; mensagem do bot nº 4321",
            $texto,
        );
        $this->assertStringContainsString('  dados: {"purchases":[{"amount":"100.00","member_id":7}]}', $texto);
    }

    public function test_proposta_sem_mensagem_enviada_ainda_nao_mostra_numero_de_mensagem(): void
    {
        $this->proposta(['message_id' => null]);

        $this->assertStringNotContainsString('mensagem do bot', $this->texto());
    }

    public function test_so_aparecem_as_propostas_que_ainda_esperam_clique_neste_prazo(): void
    {
        $aberta = $this->proposta();
        $confirmada = $this->proposta(['status' => PendingStatus::Confirmed]);
        $cancelada = $this->proposta(['status' => PendingStatus::Cancelled]);
        $expirada = $this->proposta(['status' => PendingStatus::Expired]);
        $falhou = $this->proposta(['status' => PendingStatus::Failed]);
        // Ainda "pending" no banco, mas o prazo já passou (o `pending:expire` ainda não rodou).
        $vencida = $this->proposta(['expires_at' => $this->agora->subMinute()]);

        $texto = $this->texto();

        $this->assertStringContainsString($aberta->id, $texto);

        foreach ([$confirmada, $cancelada, $expirada, $falhou, $vencida] as $fora) {
            $this->assertStringNotContainsString($fora->id, $texto);
        }
    }

    public function test_nunca_mostra_proposta_de_outro_usuario_nem_de_outro_chat(): void
    {
        $outraPessoa = TelegramUser::factory()->admin()->create();
        $dela = $this->proposta([], $outraPessoa);
        $deOutroChat = $this->proposta(['chat_id' => (int) $this->usuario->telegram_id + 1]);
        $minha = $this->proposta();

        $texto = $this->texto();

        $this->assertStringContainsString($minha->id, $texto);
        $this->assertStringNotContainsString($dela->id, $texto);
        $this->assertStringNotContainsString($deOutroChat->id, $texto);
    }

    public function test_a_mais_recente_vem_primeiro(): void
    {
        $velha = $this->proposta(['created_at' => $this->agora->subMinutes(10)]);
        $nova = $this->proposta(['created_at' => $this->agora->subMinutes(1)]);

        $texto = $this->texto();

        $this->assertLessThan(strpos($texto, $velha->id), strpos($texto, $nova->id));
    }

    public function test_o_reply_marca_a_proposta_daquela_mensagem(): void
    {
        $alvo = $this->proposta(['message_id' => 111]);
        $outra = $this->proposta(['message_id' => 222]);

        $texto = $this->texto(respondeuA: 111);

        $this->assertStringContainsString("- id {$alvo->id}", $texto);
        $this->assertSame(1, substr_count($texto, 'o usuário respondeu a esta mensagem'));
        $this->assertMatchesRegularExpression('/'.preg_quote($alvo->id, '/').'[^\n]*respondeu a esta mensagem/', $texto);
        $this->assertDoesNotMatchRegularExpression('/'.preg_quote($outra->id, '/').'[^\n]*respondeu a esta mensagem/', $texto);
    }

    public function test_reply_a_uma_mensagem_que_nao_e_de_proposta_aberta_nao_marca_nada(): void
    {
        $this->proposta(['message_id' => 111]);

        $this->assertStringNotContainsString('respondeu a esta mensagem', $this->texto(respondeuA: 999));
    }

    public function test_so_as_cinco_mais_recentes_aparecem_e_avisa_que_ha_mais(): void
    {
        $propostas = [];

        for ($i = 0; $i < PendingActionsContext::MAX_SHOWN + 2; $i++) {
            $propostas[] = $this->proposta(['created_at' => $this->agora->subMinutes(10 - $i)]);
        }

        $texto = $this->texto();

        $this->assertSame(PendingActionsContext::MAX_SHOWN, substr_count($texto, '- id '));
        $this->assertStringContainsString($propostas[array_key_last($propostas)]->id, $texto, 'a mais nova está lá');
        $this->assertStringNotContainsString($propostas[0]->id, $texto, 'a mais antiga ficou de fora');
        $this->assertStringContainsString('há outras propostas mais antigas', $texto);
    }

    public function test_dados_grandes_demais_sao_cortados_e_avisam(): void
    {
        $this->proposta(['payload' => ['ids' => range(100_000, 100_900)]]);

        $texto = $this->texto();

        $this->assertStringContainsString('dados cortados', $texto);
        $this->assertLessThan(PendingActionsContext::MAX_PAYLOAD_CHARS + 400, mb_strlen($texto));
    }

    public function test_os_dados_mantem_acentos_sem_escapar_para_unicode(): void
    {
        $this->proposta(['payload' => ['description' => 'Pão e açúcar — 50% off/promo']]);

        $this->assertStringContainsString('"description":"Pão e açúcar — 50% off/promo"', $this->texto());
    }
}
