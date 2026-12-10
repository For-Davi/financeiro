<?php

namespace Tests\Feature\Telegram;

use App\Domain\Enums\IssueCode;
use App\Domain\Enums\PendingStatus;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\InvalidProposalPayload;
use App\Domain\Services\ProposalIssue;
use App\Domain\Services\ValidationResult;
use App\Models\Member;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\TelegramUser;
use App\Telegram\Formatters\DecisionText;
use App\Telegram\Formatters\PreviewFormatter;
use App\Telegram\Formatters\PreviewText;
use App\Telegram\Handlers\PendingActionHandler;
use App\Telegram\Handlers\PreviewSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * Os cliques nos botões de uma proposta (F2-07), de ponta a ponta com o bot falso do Nutgram e o banco
 * `financeiro_test`: ✅ grava uma vez só, ❌ descarta, ✏️ e 🔎 só olham, e quem não é o autor não
 * descobre nem mexe em nada. Nada sai para o Telegram de verdade; só IDs e nomes fictícios.
 */
class PendingActionCallbacksTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    /** O texto da mensagem do preview, como o Telegram o devolve no clique (sem formatação). */
    private const TEXTO = "🧾 Lançar compra\n\nDevedor: Beatriz\n\nParc.  Período  Valor\n1/1    01/2027  R\$ 100,00\nTotal: R\$ 100,00";

    private Member $devedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();
        $this->devedor = Member::factory()->create();

        config(['financeiro.telegram.allowed_ids' => [self::VIEWER]]);
    }

    // ---------------------------------------------------------------------
    // apoio
    // ---------------------------------------------------------------------

    private function bot(): FakeNutgram
    {
        return app(Nutgram::class);
    }

    /** Clica num botão da mensagem do preview, como `$usuario` (padrão: o autor da proposta). */
    private function clicar(string $acao, PendingAction|string $pendencia, ?int $usuario = null, array $mensagem = [], ?FakeNutgram $bot = null): FakeNutgram
    {
        $id = $pendencia instanceof PendingAction ? $pendencia->id : $pendencia;

        return $this->clicarEm("a:{$id}:{$acao}", $usuario, $mensagem, $bot);
    }

    private function clicarEm(string $dados, ?int $usuario = null, array $mensagem = [], ?FakeNutgram $bot = null): FakeNutgram
    {
        $usuario ??= $this->autor->telegram_id;
        $bot ??= $this->bot();

        $user = new User;
        $user->id = $usuario;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $chat = new Chat;
        $chat->id = $usuario;
        $chat->type = ChatType::PRIVATE;

        return $bot->setCommonUser($user)->setCommonChat($chat)
            ->hearUpdateType(UpdateType::CALLBACK_QUERY, [
                'message' => [
                    'message_id' => 77,
                    'from' => [],
                    'date' => 1703892479,
                    'text' => self::TEXTO,
                    'entities' => [['type' => 'pre', 'offset' => 40, 'length' => 30]],
                    ...$mensagem,
                ],
                'data' => $dados,
            ])
            ->reply();
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> método e dados de cada chamada ao Telegram, na ordem */
    private function chamadas(FakeNutgram $bot): array
    {
        return array_values(array_map(function (array $item): array {
            $request = array_values($item)[0];

            return [$request->getUri()->getPath(), FakeNutgram::getActualData($request)];
        }, $bot->getRequestHistory()));
    }

    /** @return list<string> */
    private function metodos(FakeNutgram $bot): array
    {
        return array_map(fn (array $chamada): string => $chamada[0], $this->chamadas($bot));
    }

    /** Os dados da `$n`-ésima chamada (a partir de 0) ao método. */
    private function dadosDe(FakeNutgram $bot, string $metodo, int $n = 0): array
    {
        $achadas = array_values(array_filter($this->chamadas($bot), fn (array $chamada): bool => $chamada[0] === $metodo));

        $this->assertArrayHasKey($n, $achadas, "O método {$metodo} não foi chamado (chamados: ".implode(', ', $this->metodos($bot)).')');

        return $achadas[$n][1];
    }

    /** Um campo que o Telegram recebe como JSON, venha já decodificado (JSON) ou como texto (multipart). */
    private function decodificar(mixed $valor): mixed
    {
        return is_string($valor) ? json_decode($valor, true, flags: JSON_THROW_ON_ERROR) : $valor;
    }

    private function aviso(FakeNutgram $bot): ?string
    {
        return $this->dadosDe($bot, 'answerCallbackQuery')['text'] ?? null;
    }

    private function assertMensagemFechada(FakeNutgram $bot, string $rodape): void
    {
        $dados = $this->dadosDe($bot, 'editMessageText');

        $this->assertSame(self::TEXTO."\n\n".$rodape, $dados['text']);
        $this->assertSame([], $this->decodificar($dados['reply_markup'])['inline_keyboard'], 'os botões saem');
        $this->assertArrayNotHasKey('parse_mode', $dados, 'o texto reusa as entities, não HTML');
    }

    private function situacao(PendingAction $pendencia): PendingStatus
    {
        return $pendencia->fresh()->status;
    }

    private function propostaGrande(int $parcelas = 300): PendingAction
    {
        return $this->propor($this->propostaDeLancar($this->devedor, '10', $parcelas));
    }

    // ---------------------------------------------------------------------
    // ✅ confirmar
    // ---------------------------------------------------------------------

    public function test_confirmar_grava_audita_e_fecha_a_mensagem_mantendo_a_tabela(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('ok', $pendencia);

        $this->assertSame(1, Movement::query()->count());
        $this->assertSame(1, $this->totalDeAuditorias());
        $this->assertSame(PendingStatus::Confirmed, $this->situacao($pendencia));

        $this->assertSame(['answerCallbackQuery', 'editMessageText'], $this->metodos($bot));
        $this->assertSame('Confirmado ✅', $this->aviso($bot));
        $this->assertMensagemFechada($bot, '✅ Confirmado: 1 lançamento gravado.');
    }

    public function test_a_mensagem_mantem_as_entities_do_texto_original(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('ok', $pendencia);

        $entidades = $this->decodificar($this->dadosDe($bot, 'editMessageText')['entities']);

        $this->assertCount(1, $entidades);
        $this->assertSame('pre', $entidades[0]['type']);
        $this->assertSame(40, $entidades[0]['offset']);
        $this->assertSame(30, $entidades[0]['length']);
    }

    public function test_parcelas_viram_varios_lancamentos_e_o_rodape_conta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 3));

        $bot = $this->clicar('ok', $pendencia);

        $this->assertSame(3, Movement::query()->count());
        $this->assertMensagemFechada($bot, '✅ Confirmado: 3 lançamentos gravados.');
    }

    public function test_clique_duplo_grava_uma_vez_so_e_o_segundo_so_avisa(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();

        $this->clicar('ok', $pendencia, bot: $bot);
        $segundo = $this->clicar('ok', $pendencia, bot: $bot);

        $this->assertSame(1, Movement::query()->count(), 'gravou uma vez só');
        $this->assertSame(1, $this->totalDeAuditorias());
        $this->assertSame(['answerCallbackQuery', 'editMessageReplyMarkup'], $this->metodos($segundo), 'não reescreve o texto');
        $this->assertSame('Essa proposta já foi confirmada.', $this->aviso($segundo));
    }

    public function test_confirmar_uma_proposta_cancelada_nao_grava(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();

        $this->clicar('no', $pendencia, bot: $bot);
        $depois = $this->clicar('ok', $pendencia, bot: $bot);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame('Essa proposta já foi cancelada.', $this->aviso($depois));
        $this->assertSame(PendingStatus::Cancelled, $this->situacao($pendencia));
    }

    public function test_proposta_vencida_nao_grava_e_a_mensagem_diz_que_expirou(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->travelTo(now()->addMinutes(31));

        $bot = $this->clicar('ok', $pendencia);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Expired, $this->situacao($pendencia));
        $this->assertSame('Essa proposta expirou. Faça o pedido de novo.', $this->aviso($bot));
        $this->assertMensagemFechada($bot, '⌛ Esta proposta expirou sem confirmação. Faça o pedido de novo.');
    }

    public function test_regra_de_dominio_que_recusa_na_hora_de_gravar_vira_alerta_e_nada_e_gravado(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $this->arquivar($this->devedor); // o devedor foi arquivado depois do pedido

        $bot = $this->clicar('ok', $pendencia);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Failed, $this->situacao($pendencia));
        $this->assertSame(0, $this->totalDeAuditorias());

        $aviso = $this->dadosDe($bot, 'answerCallbackQuery');
        $this->assertStringStartsWith('Não gravei nada: ', $aviso['text']);
        $this->assertTrue((bool) $aviso['show_alert'], 'recusa na gravação aparece como alerta');

        $this->assertStringContainsString('⛔ Não gravei nada: ', $this->dadosDe($bot, 'editMessageText')['text']);
    }

    // ---------------------------------------------------------------------
    // ❌ cancelar
    // ---------------------------------------------------------------------

    public function test_cancelar_nao_grava_nada_e_fecha_a_mensagem(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('no', $pendencia);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, $this->totalDeAuditorias());
        $this->assertSame(PendingStatus::Cancelled, $this->situacao($pendencia));
        $this->assertSame('Cancelado.', $this->aviso($bot));
        $this->assertMensagemFechada($bot, '❌ Cancelado. Nada foi gravado.');
    }

    public function test_cancelar_duas_vezes_so_avisa_na_segunda(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();

        $this->clicar('no', $pendencia, bot: $bot);
        $segundo = $this->clicar('no', $pendencia, bot: $bot);

        $this->assertSame('Essa proposta já foi cancelada.', $this->aviso($segundo));
        $this->assertSame(['answerCallbackQuery', 'editMessageReplyMarkup'], $this->metodos($segundo));
    }

    // ---------------------------------------------------------------------
    // 🔒 quem pode clicar
    // ---------------------------------------------------------------------

    public function test_outro_administrador_nao_confirma_a_proposta_dos_outros(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $outro = TelegramUser::factory()->admin()->create();
        $this->tornarAdmin($outro);

        $bot = $this->clicar('ok', $pendencia, $outro->telegram_id);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia));
        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot), 'não mexe na mensagem');
        $this->assertSame('Não encontrei essa proposta.', $this->aviso($bot));
    }

    public function test_leitor_nao_confirma_nem_cancela(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        foreach (['ok', 'no'] as $acao) {
            $bot = $this->clicar($acao, $pendencia, self::VIEWER);

            $this->assertSame(['answerCallbackQuery'], $this->metodos($bot), $acao);
            $this->assertSame('Não encontrei essa proposta.', $this->aviso($bot), $acao);
        }

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia));
    }

    public function test_proposta_que_nao_existe_tem_o_mesmo_aviso_de_quem_nao_pode(): void
    {
        $bot = $this->clicar('ok', '00000000-0000-4000-8000-000000000000');

        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        $this->assertSame('Não encontrei essa proposta.', $this->aviso($bot));
    }

    public function test_estranho_fora_da_lista_nao_recebe_nada_nem_mexe_na_proposta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();
        Log::spy();

        $this->clicar('ok', $pendencia, self::ESTRANHO, bot: $bot);

        $bot->assertNoReply();
        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia));
    }

    public function test_quem_perdeu_o_papel_de_administrador_nao_confirma(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        config(['financeiro.telegram.admin_ids' => [], 'financeiro.telegram.allowed_ids' => [$this->autor->telegram_id]]);

        $bot = $this->clicar('ok', $pendencia);

        $this->assertSame(0, Movement::query()->count());
        $this->assertSame('Não encontrei essa proposta.', $this->aviso($bot));
    }

    // ---------------------------------------------------------------------
    // ✏️ corrigir
    // ---------------------------------------------------------------------

    public function test_corrigir_so_orienta_e_nao_mexe_na_proposta_nem_na_mensagem(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('ed', $pendencia);

        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        $this->assertSame(DecisionText::EDIT_HINT, $this->aviso($bot));
        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia));
        $this->assertSame(0, Movement::query()->count());
    }

    public function test_corrigir_proposta_ja_confirmada_avisa_e_tira_os_botoes(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();
        $this->clicar('ok', $pendencia, bot: $bot);

        $depois = $this->clicar('ed', $pendencia, bot: $bot);

        $this->assertSame('Essa proposta já foi confirmada.', $this->aviso($depois));
        $this->assertSame(['answerCallbackQuery', 'editMessageReplyMarkup'], $this->metodos($depois));
    }

    public function test_corrigir_de_outro_usuario_nao_revela_a_proposta(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('ed', $pendencia, self::VIEWER);

        $this->assertSame('Não encontrei essa proposta.', $this->aviso($bot));
        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
    }

    // ---------------------------------------------------------------------
    // 🔎 ver todas
    // ---------------------------------------------------------------------

    public function test_ver_todas_manda_o_preview_inteiro_em_mensagens_dentro_do_limite(): void
    {
        $pendencia = $this->propostaGrande(300);
        $esperado = (new PreviewFormatter)->format($pendencia->proposal(), $this->servico->revalidate($pendencia));
        $this->assertTrue($esperado->truncated, 'a proposta de 300 parcelas passa do limite');

        $bot = $this->clicar('all', $pendencia);

        $metodos = $this->metodos($bot);
        $this->assertSame('answerCallbackQuery', $metodos[0]);
        $this->assertCount(count($esperado->pages), array_filter($metodos, fn (string $m): bool => $m === 'sendMessage'));
        $this->assertNotContains('editMessageText', $metodos, 'a mensagem com os botões continua como está');

        $enviadas = [];

        foreach (array_keys($esperado->pages) as $i) {
            $dados = $this->dadosDe($bot, 'sendMessage', $i);
            $enviadas[] = $dados['text'];

            $this->assertSame($esperado->pages[$i], $dados['text']);
            $this->assertSame('HTML', $dados['parse_mode']);
            $this->assertLessThanOrEqual(4096, PreviewText::length($dados['text']));
        }

        $todas = implode("\n", $enviadas);
        $this->assertStringContainsString('1/300', $todas);
        $this->assertStringContainsString('150/300', $todas, 'as linhas do meio, que a mensagem cortou');
        $this->assertStringContainsString('300/300', $todas);

        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia), 'só olhar não decide');
    }

    public function test_ver_todas_numa_proposta_curta_diz_que_ja_esta_tudo_na_mensagem(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('all', $pendencia);

        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        $this->assertSame('A mensagem acima já mostra tudo.', $this->aviso($bot));
    }

    public function test_ver_todas_limita_o_numero_de_mensagens_e_avisa_do_resto(): void
    {
        $compras = [];

        foreach (['Ana', 'Bruno', 'Carla'] as $nome) {
            $compras[] = $this->compra(Member::factory()->create(['name' => $nome]), '10', 1000);
        }

        $pendencia = $this->propor(new CreateMovementsProposal(...$compras));
        $paginas = (new PreviewFormatter)->format($pendencia->proposal(), $this->servico->revalidate($pendencia))->pages;
        $faltam = count($paginas) - PendingActionHandler::MAX_PAGES;
        $this->assertGreaterThan(0, $faltam, 'a proposta precisa gerar mais páginas que o limite');

        $bot = $this->clicar('all', $pendencia);

        $envios = array_filter($this->metodos($bot), fn (string $m): bool => $m === 'sendMessage');
        $this->assertCount(PendingActionHandler::MAX_PAGES + 1, $envios, 'as páginas do limite mais o aviso do resto');

        $aviso = $this->dadosDe($bot, 'sendMessage', PendingActionHandler::MAX_PAGES)['text'];
        $this->assertStringStartsWith("… e mais {$faltam} mensagens", $aviso);
    }

    public function test_ver_todas_de_proposta_vencida_nao_envia_nada(): void
    {
        $pendencia = $this->propostaGrande(300);
        $this->travelTo(now()->addMinutes(31));

        $bot = $this->clicar('all', $pendencia);

        $this->assertNotContains('sendMessage', $this->metodos($bot));
        $this->assertSame('Essa proposta expirou. Faça o pedido de novo.', $this->aviso($bot));
    }

    public function test_ver_todas_com_payload_ilegivel_reporta_e_avisa(): void
    {
        Exceptions::fake();
        $pendencia = $this->propostaGrande(300);
        $pendencia->forceFill(['payload' => ['lixo' => true]])->save();

        $bot = $this->clicar('all', $pendencia);

        $this->assertSame(DecisionText::UNREADABLE, $this->aviso($bot));
        $this->assertNotContains('sendMessage', $this->metodos($bot));
        Exceptions::assertReported(InvalidProposalPayload::class);
    }

    // ---------------------------------------------------------------------
    // robustez
    // ---------------------------------------------------------------------

    public function test_erro_inesperado_e_reportado_o_usuario_e_avisado_e_a_proposta_segue_aberta(): void
    {
        Exceptions::fake();
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'audit_logs')) {
                throw new RuntimeException('falha simulada do banco');
            }
        });

        $bot = $this->clicar('ok', $pendencia);

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'falha simulada do banco');
        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        $this->assertSame(DecisionText::TRY_AGAIN, $this->aviso($bot));
        $this->assertTrue((bool) $this->dadosDe($bot, 'answerCallbackQuery')['show_alert']);
        $this->assertSame(PendingStatus::Pending, $this->situacao($pendencia), 'dá para clicar de novo');
        $this->assertSame(0, Movement::query()->count());
    }

    public function test_falha_do_telegram_ao_editar_a_mensagem_nao_desfaz_nem_derruba(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $bot = $this->bot();
        Log::spy();

        // 1ª chamada (answerCallbackQuery) funciona; a 2ª (editMessageText) é recusada pelo Telegram.
        $bot->willReceive(true)->willReceive(['error_code' => 400, 'description' => 'Bad Request: message is not modified'], ok: false);

        $this->clicar('ok', $pendencia, bot: $bot);

        $this->assertSame(1, Movement::query()->count(), 'a gravação já tinha acontecido');
        $this->assertSame(PendingStatus::Confirmed, $this->situacao($pendencia));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'telegram.chamada_falhou'
                && $contexto['metodo'] === 'editMessageText'
                && array_keys($contexto) === ['metodo', 'erro']);
    }

    public function test_mensagem_sem_o_texto_original_vira_so_o_rodape(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        // Mensagem velha demais: o Telegram não devolve o texto dela.
        $bot = $this->clicar('ok', $pendencia, mensagem: ['text' => '', 'entities' => []]);

        $dados = $this->dadosDe($bot, 'editMessageText');
        $this->assertSame('✅ Confirmado: 1 lançamento gravado.', $dados['text']);
    }

    public function test_texto_que_estouraria_o_limite_com_o_rodape_vira_so_o_rodape(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->clicar('ok', $pendencia, mensagem: ['text' => str_repeat('a', 4090), 'entities' => []]);

        $this->assertSame('✅ Confirmado: 1 lançamento gravado.', $this->dadosDe($bot, 'editMessageText')['text']);
    }

    public function test_dados_que_nao_sao_de_proposta_nao_chegam_ao_handler(): void
    {
        $this->propor($this->propostaDeLancar($this->devedor));

        foreach (['a:nao-e-uuid:ok', 'outro:'.'00000000-0000-4000-8000-000000000000'.':ok', 'a:00000000-0000-4000-8000-000000000000:xx'] as $dados) {
            $bot = $this->clicarEm($dados);

            // Só responde ao callback (o botão para de girar): nada de "não entendo mensagens livres".
            $this->assertSame(['answerCallbackQuery'], $this->metodos($bot), $dados);
            $this->assertNull($this->aviso($bot), $dados);
        }

        $this->assertSame(0, Movement::query()->count());
    }

    public function test_acao_quase_valida_so_para_o_botao_de_girar(): void
    {
        // `al` casa com a rota (o padrão de `all` tem um `?` no fim), mas não é ação: só responde.
        $bot = $this->clicarEm('a:00000000-0000-4000-8000-000000000000:al');

        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        $this->assertNull($this->aviso($bot));
    }

    // ---------------------------------------------------------------------
    // o envio do preview (PreviewSender)
    // ---------------------------------------------------------------------

    /** Envia o preview da pendência como o `PreviewSender` faz; o Telegram "responde" com a mensagem 4242. */
    private function enviar(PendingAction $pendencia, ?ValidationResult $validacao = null, bool $comCorrigir = false): FakeNutgram
    {
        $bot = $this->bot();
        $bot->willReceivePartial(['message_id' => 4242]);

        app(PreviewSender::class)->send($bot, $pendencia, $validacao ?? ValidationResult::of([]), $comCorrigir);

        return $bot;
    }

    /** @return list<string> o `callback_data` dos botões da mensagem enviada, na ordem */
    private function botoes(FakeNutgram $bot): array
    {
        $teclado = $this->decodificar($this->dadosDe($bot, 'sendMessage')['reply_markup']);

        return array_merge(...array_map(
            fn (array $linha): array => array_map(fn (array $botao): string => $botao['callback_data'], $linha),
            $teclado['inline_keyboard'],
        ));
    }

    public function test_enviar_manda_o_preview_em_html_com_os_botoes_e_guarda_o_message_id(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->enviar($pendencia);

        $esperado = (new PreviewFormatter)->format($pendencia->proposal(), ValidationResult::of([]));
        $dados = $this->dadosDe($bot, 'sendMessage');

        $this->assertSame($esperado->text, $dados['text'], 'o texto vem do PHP, a partir da proposta');
        $this->assertSame('HTML', $dados['parse_mode']);
        $this->assertEquals($pendencia->chat_id, $dados['chat_id']);
        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no"], $this->botoes($bot));
        $this->assertSame(4242, $pendencia->fresh()->message_id, 'guardou para poder editar a mesma mensagem');
    }

    public function test_enviar_com_corrigir_acrescenta_o_botao(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));

        $bot = $this->enviar($pendencia, comCorrigir: true);

        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:ed", "a:{$pendencia->id}:no"], $this->botoes($bot));
    }

    public function test_proposta_com_erro_vai_sem_o_botao_de_confirmar(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $erro = ValidationResult::of([new ProposalIssue(IssueCode::ValueTooSmall, 'Valor pequeno demais.')]);

        $bot = $this->enviar($pendencia, $erro);

        $this->assertSame(["a:{$pendencia->id}:no"], $this->botoes($bot));
        $this->assertStringContainsString('Valor pequeno demais.', $this->dadosDe($bot, 'sendMessage')['text']);
    }

    public function test_alerta_aparece_na_mensagem_e_nao_tira_o_botao_de_confirmar(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor));
        $alerta = ValidationResult::of([new ProposalIssue(IssueCode::HighValue, 'Valor acima do habitual.')]);

        $bot = $this->enviar($pendencia, $alerta);

        $this->assertContains("a:{$pendencia->id}:ok", $this->botoes($bot));
        $this->assertStringContainsString('Valor acima do habitual.', $this->dadosDe($bot, 'sendMessage')['text']);
    }

    public function test_tabela_cortada_ganha_o_botao_ver_todas(): void
    {
        $pendencia = $this->propostaGrande(300);

        $bot = $this->enviar($pendencia);

        $this->assertSame(["a:{$pendencia->id}:ok", "a:{$pendencia->id}:no", "a:{$pendencia->id}:all"], $this->botoes($bot));
        $this->assertLessThanOrEqual(4096, PreviewText::length($this->dadosDe($bot, 'sendMessage')['text']));
    }

    public function test_ponta_a_ponta_enviar_o_preview_e_clicar_no_botao_que_foi_enviado(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->devedor, '100', 2));
        $bot = $this->enviar($pendencia);
        $confirmar = $this->botoes($bot)[0];

        $this->assertStringEndsWith(':ok', $confirmar);
        $depois = $this->clicarEm($confirmar, bot: $bot);

        $this->assertSame(2, Movement::query()->count());
        $this->assertSame(PendingStatus::Confirmed, $this->situacao($pendencia));
        $this->assertSame('Confirmado ✅', $this->aviso($depois));
    }
}
