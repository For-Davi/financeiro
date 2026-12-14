<?php

namespace Tests\Feature\Telegram;

use App\Domain\Enums\PendingStatus;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Handlers\ExpiredPreviewCloser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;

/**
 * Fechar no Telegram a mensagem das propostas que venceram sem clique (F2-07, rodada 2): o comando
 * `pending:expire` marca como expiradas e troca o preview por "⌛ Esta proposta expirou…", sem botões.
 * Bot falso do Nutgram e banco `financeiro_test`; só nomes e IDs fictícios.
 */
class ExpiredPreviewCloserTest extends TestCase
{
    use InspectsTelegramCalls;
    use MakesPendingActions;
    use RefreshDatabase;

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create();
    }

    /** Uma proposta aberta cujo preview já foi enviado (a mensagem `$idDaMensagem` do chat). */
    private function enviada(int $idDaMensagem, string $valor = '1'): PendingAction
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, $valor));
        $this->servico->bindMessage($pendencia, $idDaMensagem);

        return $pendencia->fresh();
    }

    private function passarOPrazo(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:00:00'));
    }

    private function situacao(PendingAction $pendencia): PendingStatus
    {
        return $pendencia->fresh()->status;
    }

    public function test_a_mensagem_da_proposta_vencida_vira_aviso_de_expirada_sem_botoes(): void
    {
        $pendencia = $this->enviada(5001);
        $bot = $this->bot();
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->expectsOutputToContain('1 proposta(s) marcada(s) como expirada(s).')
            ->expectsOutputToContain('1 mensagem(ns) atualizada(s) no Telegram.')
            ->assertSuccessful();

        $this->assertSame(['editMessageText'], $this->metodos($bot));

        $dados = $this->dadosDe($bot, 'editMessageText');
        $this->assertEquals($pendencia->chat_id, $dados['chat_id']);
        $this->assertEquals(5001, $dados['message_id']);
        $this->assertSame(DecisionText::EXPIRED, $dados['text']);
        $this->assertSame([], $this->decodificar($dados['reply_markup'])['inline_keyboard'], 'os botões saem');
        $this->assertArrayNotHasKey('parse_mode', $dados);

        $this->assertSame(PendingStatus::Expired, $this->situacao($pendencia));
        $this->assertSame(0, Movement::query()->count(), 'expirar nunca grava');
    }

    public function test_so_mexe_nas_mensagens_das_vencidas(): void
    {
        $velha = $this->enviada(5001);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:20:00'));
        $nova = $this->enviada(5002, '2');   // vence 12:50
        $bot = $this->bot();

        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:35:00'));
        $this->artisan('pending:expire')->assertSuccessful();

        $this->assertSame(['editMessageText'], $this->metodos($bot));
        $this->assertEquals(5001, $this->dadosDe($bot, 'editMessageText')['message_id']);
        $this->assertSame(PendingStatus::Expired, $this->situacao($velha));
        $this->assertSame(PendingStatus::Pending, $this->situacao($nova), 'a mensagem da aberta fica com os botões');
    }

    public function test_proposta_cujo_preview_nunca_foi_enviado_so_e_marcada(): void
    {
        $semMensagem = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->expectsOutputToContain('1 proposta(s) marcada(s) como expirada(s).')
            ->doesntExpectOutputToContain('atualizada(s) no Telegram')
            ->assertSuccessful();

        $bot->assertNoReply();
        $this->assertSame(PendingStatus::Expired, $this->situacao($semMensagem));
    }

    public function test_so_as_que_tem_mensagem_sao_editadas(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor, '1'));      // sem mensagem
        $this->enviada(5002, '2');
        $bot = $this->bot();
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->expectsOutputToContain('2 proposta(s) marcada(s) como expirada(s).')
            ->expectsOutputToContain('1 mensagem(ns) atualizada(s) no Telegram.')
            ->assertSuccessful();

        $this->assertSame(['editMessageText'], $this->metodos($bot));
        $this->assertEquals(5002, $this->dadosDe($bot, 'editMessageText')['message_id']);
    }

    public function test_proposta_ja_resolvida_nao_tem_a_mensagem_reescrita(): void
    {
        $confirmada = $this->enviada(5001);
        $this->servico->confirm($confirmada->id, $this->autor->telegram_id);
        $bot = $this->bot();
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->expectsOutputToContain('Nenhuma proposta vencida.')
            ->assertSuccessful();

        $bot->assertNoReply();
        $this->assertSame(PendingStatus::Confirmed, $this->situacao($confirmada));
    }

    public function test_rodar_de_novo_nao_edita_a_mesma_mensagem_duas_vezes(): void
    {
        $this->enviada(5001);
        $bot = $this->bot();
        $this->passarOPrazo();

        $this->artisan('pending:expire')->assertSuccessful();
        $this->artisan('pending:expire')->expectsOutputToContain('Nenhuma proposta vencida.')->assertSuccessful();

        $bot->assertCalled('editMessageText', 1);
    }

    public function test_sem_nada_vencido_o_bot_nem_e_criado(): void
    {
        $this->enviada(5001);

        // Se o comando tentasse criar o bot sem precisar, estouraria aqui.
        $this->app->bind(Nutgram::class, fn () => throw new RuntimeException('o bot não devia ser criado'));

        $this->artisan('pending:expire')
            ->expectsOutputToContain('Nenhuma proposta vencida.')
            ->assertSuccessful();
    }

    public function test_falha_do_telegram_em_uma_mensagem_nao_impede_as_outras_nem_o_comando(): void
    {
        $primeira = $this->enviada(5001, '1');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:05:00'));
        $segunda = $this->enviada(5002, '2');

        $bot = $this->bot();
        Log::spy();
        // A 1ª edição (a proposta mais antiga) é recusada pelo Telegram; a 2ª funciona.
        $bot->willReceive(['error_code' => 400, 'description' => 'Bad Request: message to edit not found'], ok: false)->willReceive(true);

        $this->travelTo(CarbonImmutable::parse('2026-12-11 08:00:00'));
        $this->artisan('pending:expire')
            ->expectsOutputToContain('2 proposta(s) marcada(s) como expirada(s).')
            ->expectsOutputToContain('1 mensagem(ns) atualizada(s) no Telegram.')
            ->expectsOutputToContain('1 mensagem(ns) não puderam ser atualizadas')
            ->assertSuccessful();

        $bot->assertCalled('editMessageText', 2);
        $this->assertEquals(5002, $this->dadosDe($bot, 'editMessageText', 1)['message_id']);
        $this->assertSame(PendingStatus::Expired, $this->situacao($primeira), 'marcar é o trabalho principal');
        $this->assertSame(PendingStatus::Expired, $this->situacao($segunda));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
                && $contexto['metodo'] === 'editMessageText'
                && array_keys($contexto) === ['metodo', 'excecao', 'erro']);
    }

    public function test_se_o_bot_nao_puder_ser_criado_o_comando_avisa_e_termina_bem(): void
    {
        Exceptions::fake();
        $pendencia = $this->enviada(5001);
        $this->app->bind(Nutgram::class, fn () => throw new RuntimeException('token ausente'));
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->expectsOutputToContain('1 proposta(s) marcada(s) como expirada(s).')
            ->expectsOutputToContain('Não consegui atualizar as mensagens no Telegram')
            ->assertSuccessful();

        $this->assertSame(PendingStatus::Expired, $this->situacao($pendencia));
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'token ausente');
    }

    public function test_a_saida_do_comando_so_leva_contagens(): void
    {
        $this->enviada(5001, '987654.32');
        $this->passarOPrazo();

        $this->artisan('pending:expire')
            ->doesntExpectOutputToContain('987654')
            ->doesntExpectOutputToContain($this->devedor->name)
            ->assertSuccessful();
    }

    public function test_o_closer_ignora_pendencia_sem_mensagem_e_conta_o_que_fez(): void
    {
        $semMensagem = $this->propor($this->propostaDeLancar($this->devedor, '1'));
        $comMensagem = $this->enviada(5002, '2');

        $resultado = app(ExpiredPreviewCloser::class)->close($this->bot(), [$semMensagem, $comMensagem]);

        $this->assertSame(['edited' => 1, 'failed' => 0], $resultado);
    }
}
