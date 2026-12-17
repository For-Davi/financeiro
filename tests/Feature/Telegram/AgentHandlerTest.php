<?php

namespace Tests\Feature\Telegram;

use App\Ai\FinanceAgent;
use App\Ai\Memory\ConversationMemory;
use App\Domain\Enums\PendingStatus;
use App\Domain\Enums\Role;
use App\Models\AuditLog;
use App\Models\ConversationTurn;
use App\Models\LlmUsage;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Telegram\Handlers\AgentHandler;
use App\Telegram\Handlers\ReportSender;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\Feature\Telegram\Concerns\InspectsTelegramCalls;
use Tests\TestCase;
use ZipArchive;

/**
 * O `AgentHandler` (F3-06) de ponta a ponta: o texto livre de quem passou pelo porteiro chega ao agente, a resposta
 * volta limpa e o preview das propostas sai do PHP, com o bot falso do Nutgram e a **API da Anthropic falsa**
 * (`Http::fake`): nada sai para o Telegram nem para a internet. O banco é o `financeiro_test`. Só nomes e IDs fictícios.
 *
 * Quando o modelo "pede uma tool", a tool de verdade roda (e cria a pendência de verdade); só o modelo é de mentira.
 * Hoje = 10/12/2026.
 */
class AgentHandlerTest extends TestCase
{
    use InspectsTelegramCalls;
    use MakesPendingActions;
    use RefreshDatabase;

    private const VIEWER = 222;

    private const ESTRANHO = 333;

    /** O `message_id` que o Telegram (falso) devolve ao preview enviado. */
    private const MENSAGEM_DO_PREVIEW = 4242;

    private const USO = ['input_tokens' => 50, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'output_tokens' => 10];

    private Member $beatriz;

    private Origin $nubank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();

        // Depois do prepararServico(): ele zera a lista de leitores.
        config([
            'financeiro.telegram.allowed_ids' => [self::VIEWER],
            'financeiro.telegram.enable_dev_commands' => false,
            'ai.providers.anthropic.key' => 'chave-de-teste',
        ]);

        // Nenhuma chamada à API sem resposta combinada: nada vai para a internet.
        Http::preventStrayRequests();

        $this->beatriz = Member::factory()->create(['name' => 'Beatriz']);
        $this->nubank = Origin::factory()->create(['name' => 'Nubank']);
    }

    // ---------------------------------------------------------------------
    // apoio: Telegram
    // ---------------------------------------------------------------------

    private function conversar(FakeNutgram $bot, int $usuario): FakeNutgram
    {
        $user = new User;
        $user->id = $usuario;
        $user->is_bot = false;
        $user->first_name = 'Teste';

        $chat = new Chat;
        $chat->id = $usuario;
        $chat->type = ChatType::PRIVATE;

        return $bot->setCommonUser($user)->setCommonChat($chat);
    }

    /**
     * Manda o texto ao bot como `$usuario` (padrão: o admin) e devolve o bot, com o histórico das chamadas.
     *
     * @param  list<int>  $ids  o `message_id` que o Telegram devolve a cada mensagem **enviada** (na ordem em que o handler as
     *                          envia: primeiro o texto da resposta, depois cada preview); sem ele, vem um número qualquer
     * @param  bool  $digitando  se o handler vai mandar o "digitando…" (a 1ª chamada ao Telegram, que não devolve mensagem)
     * @param  int|null  $respondendoA  `message_id` da mensagem do bot a que o texto responde (*reply*)
     */
    private function digitar(string $texto, array $ids = [], ?int $usuario = null, bool $digitando = true, ?int $respondendoA = null): FakeNutgram
    {
        $bot = $this->bot();

        if ($digitando) {
            $bot->willReceive(true);
        }

        foreach ($ids as $id) {
            $bot->willReceivePartial(['message_id' => $id]);
        }

        $mensagem = ['text' => $texto];

        if ($respondendoA !== null) {
            $mensagem['reply_to_message'] = ['message_id' => $respondendoA, 'date' => 1703892479];
        }

        return $this->conversar($bot, $usuario ?? $this->autor->telegram_id)->hearMessage($mensagem)->reply();
    }

    /** @return list<string> o texto de cada `sendMessage`, na ordem */
    private function textosEnviados(FakeNutgram $bot): array
    {
        return array_values(array_map(
            fn (array $chamada): string => (string) $chamada[1]['text'],
            array_filter($this->chamadas($bot), fn (array $chamada): bool => $chamada[0] === 'sendMessage'),
        ));
    }

    /** @return list<string> o `callback_data` dos botões do `$n`-ésimo `sendMessage` que tem teclado */
    private function botoesDoPreview(FakeNutgram $bot): array
    {
        $comTeclado = array_values(array_filter(
            $this->chamadas($bot),
            fn (array $chamada): bool => $chamada[0] === 'sendMessage' && isset($chamada[1]['reply_markup']),
        ));

        $this->assertNotEmpty($comTeclado, 'nenhum preview com botões foi enviado (chamadas: '.implode(', ', $this->metodos($bot)).')');

        $teclado = $this->decodificar($comTeclado[0][1]['reply_markup']);

        return array_merge(...array_map(
            fn (array $linha): array => array_map(fn (array $botao): string => $botao['text'], $linha),
            $teclado['inline_keyboard'],
        ));
    }

    // ---------------------------------------------------------------------
    // apoio: API da Anthropic (falsa)
    // ---------------------------------------------------------------------

    /** @param  list<array<string, mixed>>  $conteudo */
    private function mensagemDaApi(array $conteudo, string $parada = 'end_turn'): array
    {
        return [
            'id' => 'msg_teste', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => $conteudo, 'stop_reason' => $parada, 'stop_sequence' => null, 'usage' => self::USO,
        ];
    }

    private function texto(string $texto): array
    {
        return $this->mensagemDaApi([['type' => 'text', 'text' => $texto]]);
    }

    /** @param  array<string, mixed>  $entrada */
    private function pedidoDeTool(string $nome, array $entrada, string $id = 'toolu_01'): array
    {
        return $this->mensagemDaApi([['type' => 'tool_use', 'id' => $id, 'name' => $nome, 'input' => $entrada]], 'tool_use');
    }

    /** O modelo responde estas mensagens, uma por chamada à API, na ordem. */
    private function modelo(array ...$respostas): void
    {
        $sequencia = Http::sequence();

        foreach ($respostas as $resposta) {
            $sequencia->push($resposta);
        }

        Http::fake(['api.anthropic.com/*' => $sequencia]);
    }

    /** @return array<string, mixed> o corpo da n-ésima requisição que o SDK mandou à API (0 = primeira) */
    private function corpo(int $indice): array
    {
        /** @var HttpRequest $requisicao */
        $requisicao = Http::recorded()->values()[$indice][0];

        return json_decode($requisicao->body(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Cada mensagem da n-ésima requisição, com o papel e o texto (só os blocos de texto).
     *
     * @return list<array{role: string, texto: string}>
     */
    private function mensagensDaApi(int $indice): array
    {
        return array_map(fn (array $mensagem): array => [
            'role' => $mensagem['role'],
            'texto' => is_string($mensagem['content']) ? $mensagem['content'] : implode("\n", array_column($mensagem['content'], 'text')),
        ], $this->corpo($indice)['messages']);
    }

    /** O texto da mensagem do usuário na n-ésima requisição (o bloco automático + a frase). */
    private function mensagemDoUsuario(int $indice): string
    {
        $conteudo = $this->corpo($indice)['messages'][0]['content'];

        return is_string($conteudo) ? $conteudo : implode("\n", array_column($conteudo, 'text'));
    }

    /** @return array<string, mixed> */
    private function compraDoExemplo(): array
    {
        return ['value' => '10', 'first_period' => '2027-01', 'date_buy' => '10/12/2026', 'member' => 'Beatriz', 'origin' => 'Nubank'];
    }

    private function dominioIntacto(): void
    {
        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    // ---------------------------------------------------------------------
    // resposta em texto
    // ---------------------------------------------------------------------

    public function test_pergunta_vira_digitando_e_uma_resposta_em_texto(): void
    {
        $this->modelo($this->texto('A Beatriz não deve nada.'));

        $bot = $this->digitar('quanto a Beatriz deve?');

        $this->assertSame(['sendChatAction', 'sendMessage'], $this->metodos($bot));
        $this->assertSame('typing', $this->dadosDe($bot, 'sendChatAction')['action']);
        $this->assertSame(['A Beatriz não deve nada.'], $this->textosEnviados($bot));

        // Resposta em texto puro: sem `parse_mode` e sem botões.
        $envio = $this->dadosDe($bot, 'sendMessage');
        $this->assertArrayNotHasKey('parse_mode', $envio);
        $this->assertArrayNotHasKey('reply_markup', $envio);

        // O que o modelo recebeu: a frase da pessoa dentro do bloco automático, e as 15 tools do admin.
        Http::assertSentCount(1);
        $this->assertStringContainsString('quanto a Beatriz deve?', $this->mensagemDoUsuario(0));
        $this->assertStringContainsString('Papel do usuário: admin', $this->mensagemDoUsuario(0));
        $this->assertCount(15, $this->corpo(0)['tools']);
        $this->assertSame(60, (int) config('financeiro.ai.timeout'));
        $this->dominioIntacto();
    }

    public function test_o_markdown_do_modelo_e_limpo_antes_de_enviar(): void
    {
        $this->modelo($this->texto("## Saldo\nA Beatriz deve **R$ 100,00** em `janeiro`.\n* Nubank: R$ 100,00"));

        $bot = $this->digitar('saldo da Beatriz');

        $this->assertSame(["Saldo\nA Beatriz deve R$ 100,00 em janeiro.\n- Nubank: R$ 100,00"], $this->textosEnviados($bot));
    }

    // ---------------------------------------------------------------------
    // limite de tamanho da entrada (F4-06)
    // ---------------------------------------------------------------------

    public function test_mensagem_acima_do_limite_pede_para_dividir_sem_chamar_o_modelo_nem_lembrar(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);

        // O bot tem de existir antes do spy: o pacote do Nutgram pede o logger ao `Log` ao montar o bot.
        $bot = $this->bot();
        Log::spy();

        $bot = $this->conversar($bot, $this->autor->telegram_id)->hearMessage(['text' => str_repeat('a', 101)])->reply();

        $this->assertSame(
            ['Sua mensagem tem 101 caracteres e o limite é 100. Divida em partes menores e mande uma de cada vez.'],
            $this->textosEnviados($bot),
        );
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $mensagem, array $contexto): bool => $mensagem === 'agente.entrada_longa'
            && $contexto === ['caracteres' => 101, 'limite' => 100]);
        // Sem "digitando…": nem a trava, nem o contexto, nem a API foram tocados.
        $this->assertSame(['sendMessage'], $this->metodos($bot));
        Http::assertNothingSent();
        $this->assertSame(0, ConversationTurn::query()->count(), 'o que não foi atendido não vira memória');
        $this->assertSame(0, LlmUsage::query()->count());
        $this->dominioIntacto();
    }

    public function test_mensagem_acima_do_limite_nao_consulta_o_banco_alem_do_que_o_porteiro_ja_consulta(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);

        $bot = $this->bot();
        Log::spy();

        // Aquecimento: a 1ª mensagem de quem escreve faz o porteiro atualizar o nome dele em `telegram_users` (um `update`
        // que a 2ª já não precisa). Medidas depois dela, as duas mensagens abaixo partem do mesmo ponto.
        $this->conversar($bot, $this->autor->telegram_id)->hearMessage(['text' => '/relatorio dezembro'])->reply();

        DB::enableQueryLog();

        // Referência: um comando desconhecido passa pelo porteiro e o handler o recusa antes de qualquer coisa; o que ele
        // consulta é só o que o porteiro consulta.
        DB::flushQueryLog();
        $this->conversar($bot, $this->autor->telegram_id)->hearMessage(['text' => '/relatorio dezembro'])->reply();
        $doPorteiro = array_column(DB::getQueryLog(), 'query');

        DB::flushQueryLog();
        $this->conversar($bot, $this->autor->telegram_id)->hearMessage(['text' => str_repeat('a', 101)])->reply();
        $comLimite = array_column(DB::getQueryLog(), 'query');

        // O limite é conferido antes do papel e do autor (consulta a `telegram_users`): nenhuma consulta a mais.
        $this->assertSame($doPorteiro, $comLimite);
    }

    public function test_mensagem_exatamente_no_limite_passa(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);
        $this->modelo($this->texto('Pronto.'));

        $bot = $this->digitar(str_repeat('a', 100));

        $this->assertSame(['Pronto.'], $this->textosEnviados($bot));
        Http::assertSentCount(1);
    }

    public function test_o_limite_conta_caracteres_e_nao_bytes(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);
        $this->modelo($this->texto('Pronto.'));

        // 100 "ç" ocupam 200 bytes: dentro do limite. Com 101 estoura.
        $this->assertSame(['Pronto.'], $this->textosEnviados($this->digitar(str_repeat('ç', 100))));

        $bot = $this->digitar(str_repeat('ç', 101), digitando: false);

        $this->assertSame([AgentHandler::tooLongText(101, 100)], $this->textosEnviados($bot));
        Http::assertSentCount(1);
    }

    public function test_espacos_nas_pontas_nao_contam_para_o_limite(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);
        $this->modelo($this->texto('Pronto.'));

        $bot = $this->digitar('   '.str_repeat('a', 100)."   \n");

        $this->assertSame(['Pronto.'], $this->textosEnviados($bot));
    }

    public function test_limite_zero_desliga_a_verificacao(): void
    {
        config(['financeiro.ai.max_input_chars' => 0]);
        $this->modelo($this->texto('Pronto.'));

        $bot = $this->digitar(str_repeat('a', 4000));

        $this->assertSame(['Pronto.'], $this->textosEnviados($bot));
    }

    public function test_o_limite_vale_para_quem_so_le_tambem(): void
    {
        config(['financeiro.ai.max_input_chars' => 100]);

        $bot = $this->digitar(str_repeat('a', 101), usuario: self::VIEWER, digitando: false);

        $this->assertSame([AgentHandler::tooLongText(101, 100)], $this->textosEnviados($bot));
        Http::assertNothingSent();
    }

    public function test_resposta_maior_que_o_limite_vai_em_varias_mensagens(): void
    {
        $linhas = array_map(fn (int $i): string => sprintf('Linha %03d: lançamento de R$ %d,00 da Beatriz no Nubank.', $i, $i), range(1, 300));
        $this->modelo($this->texto(implode("\n", $linhas)));

        $bot = $this->digitar('lista tudo');

        $textos = $this->textosEnviados($bot);

        $this->assertGreaterThan(1, count($textos));

        foreach ($textos as $texto) {
            $this->assertLessThanOrEqual(4096, mb_strlen($texto));
        }

        $this->assertSame(implode("\n", $linhas), implode("\n", $textos));
    }

    public function test_modelo_sem_resposta_e_sem_proposta_recebe_a_frase_de_reserva(): void
    {
        FinanceAgent::fake(['']);

        $bot = $this->digitar('faz alguma coisa');

        $this->assertSame([AgentHandler::NO_ANSWER], $this->textosEnviados($bot));
    }

    public function test_o_viewer_tambem_consulta_mas_so_com_as_tools_de_leitura_e_o_relatorio(): void
    {
        $this->modelo($this->texto('A Beatriz deve R$ 0,00.'));

        $bot = $this->digitar('quanto a Beatriz deve?', usuario: self::VIEWER);

        $this->assertSame(['A Beatriz deve R$ 0,00.'], $this->textosEnviados($bot));
        $this->assertCount(7, $this->corpo(0)['tools'], 'as 6 de leitura e o generate_report');
        $this->assertStringContainsString('Papel do usuário: viewer', $this->mensagemDoUsuario(0));
        $this->assertStringNotContainsString('propose_', json_encode($this->corpo(0)['tools']));
    }

    // ---------------------------------------------------------------------
    // propostas: preview gerado pelo PHP
    // ---------------------------------------------------------------------

    public function test_proposta_do_modelo_vira_preview_do_php_com_botoes_e_nada_e_gravado(): void
    {
        $this->modelo(
            $this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]),
            $this->texto('Pronto: confira a tabela abaixo e confirme.'),
        );

        // 1º envio = a frase do modelo; 2º = o preview (ao qual o Telegram dá o número 4242).
        $bot = $this->digitar('lance 10 reais para a Beatriz no Nubank, janeiro de 2027', ids: [9001, self::MENSAGEM_DO_PREVIEW]);

        $this->assertSame(['sendChatAction', 'sendMessage', 'sendMessage'], $this->metodos($bot));

        $enviados = $this->textosEnviados($bot);
        $this->assertSame('Pronto: confira a tabela abaixo e confirme.', $enviados[0]);

        // O preview é do PHP: HTML com a tabela, vindo do payload, e não o texto do modelo.
        $preview = $this->dadosDe($bot, 'sendMessage', 1);
        $this->assertSame('HTML', $preview['parse_mode']);
        $this->assertStringContainsString('<pre>', $preview['text']);
        $this->assertStringContainsString('Beatriz', $preview['text']);
        $this->assertStringContainsString('10,00', $preview['text']);
        $this->assertSame(['✅ Confirmar', '✏️ Corrigir', '❌ Cancelar'], $this->botoesDoPreview($bot));

        // A pendência existe, é do autor, e guarda o `message_id` do preview para a correção editar depois.
        $pendencia = PendingAction::query()->sole();
        $this->assertSame(PendingStatus::Pending, $pendencia->status);
        $this->assertSame((int) $this->autor->getKey(), (int) $pendencia->telegram_user_id);
        $this->assertSame($this->autor->telegram_id, (int) $pendencia->chat_id);
        $this->assertSame(self::MENSAGEM_DO_PREVIEW, $pendencia->message_id);

        // Princípio central: só a pendência foi criada; nada do domínio.
        $this->dominioIntacto();
    }

    public function test_proposta_sem_frase_do_modelo_ainda_mostra_o_preview(): void
    {
        $this->modelo(
            $this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]),
            $this->mensagemDaApi([['type' => 'text', 'text' => '']]),
        );

        $bot = $this->digitar('lance 10 reais para a Beatriz no Nubank, janeiro de 2027');

        // Sem texto do modelo, não há mensagem de reserva: o preview já responde ao pedido.
        $this->assertSame(['sendChatAction', 'sendMessage'], $this->metodos($bot));
        $this->assertSame('HTML', $this->dadosDe($bot, 'sendMessage')['parse_mode']);
        $this->assertSame(1, PendingAction::query()->count());
    }

    public function test_correcao_em_reply_edita_a_mesma_mensagem_em_vez_de_mandar_outra(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->beatriz, '100', 3));
        $this->servicoVinculaMensagem($pendencia, self::MENSAGEM_DO_PREVIEW);

        $this->modelo(
            $this->pedidoDeTool('revise_proposal', ['id' => (string) $pendencia->getKey(), 'first_period' => '2027-03']),
            $this->texto('Corrigido: falta conferir e confirmar.'),
        );

        $bot = $this->digitar('é em março', ids: [9001], respondendoA: self::MENSAGEM_DO_PREVIEW);

        // O modelo soube qual proposta corrigir: o bloco automático marca a do reply.
        $this->assertStringContainsString((string) $pendencia->getKey(), $this->mensagemDoUsuario(0));
        $this->assertStringContainsString('o usuário respondeu a esta mensagem', $this->mensagemDoUsuario(0));

        // A frase do modelo é enviada e a tabela é EDITADA na mensagem que já existia, sem preview novo.
        $this->assertSame(['sendChatAction', 'sendMessage', 'editMessageText'], $this->metodos($bot));
        $this->assertSame(['Corrigido: falta conferir e confirmar.'], $this->textosEnviados($bot));

        $edicao = $this->dadosDe($bot, 'editMessageText');
        $this->assertSame(self::MENSAGEM_DO_PREVIEW, (int) $edicao['message_id']);
        $this->assertSame($this->autor->telegram_id, (int) $edicao['chat_id']);
        $this->assertSame('HTML', $edicao['parse_mode']);
        $this->assertStringContainsString('03/2027', $edicao['text']);
        $teclado = $this->decodificar($edicao['reply_markup']);
        $this->assertSame(
            ['✅ Confirmar', '✏️ Corrigir', '❌ Cancelar'],
            array_merge(...array_map(fn (array $linha): array => array_column($linha, 'text'), $teclado['inline_keyboard'])),
        );

        // A mesma proposta (não nasceu outra), com a correção, e continua esperando o clique.
        $this->assertSame(1, PendingAction::query()->count());
        $depois = $pendencia->fresh();
        $this->assertSame('2027-03', $depois->payload['purchases'][0]['first_period']);
        $this->assertSame(PendingStatus::Pending, $depois->status);
        $this->assertSame(self::MENSAGEM_DO_PREVIEW, $depois->message_id);
        $this->dominioIntacto();
    }

    public function test_se_a_edicao_falha_manda_mensagem_nova_e_tira_os_botoes_da_velha(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->beatriz, '100', 3));
        $this->servicoVinculaMensagem($pendencia, self::MENSAGEM_DO_PREVIEW);

        $this->modelo(
            $this->pedidoDeTool('revise_proposal', ['id' => (string) $pendencia->getKey(), 'first_period' => '2027-03']),
            $this->texto('Corrigido.'),
        );

        $bot = $this->bot();
        $bot->willReceive(true);                          // digitando
        $bot->willReceive(true);                          // a frase do modelo
        $bot->willReceive(true, ok: false);               // editMessageText: o Telegram recusa
        $bot->willReceive(true);                          // editMessageReplyMarkup (tira os botões da velha)
        $bot->willReceive(['message_id' => 7777, 'date' => 1703892479, 'chat' => ['id' => $this->autor->telegram_id, 'type' => 'private']]); // preview novo

        $this->conversar($bot, $this->autor->telegram_id)
            ->hearMessage(['text' => 'é em março', 'reply_to_message' => ['message_id' => self::MENSAGEM_DO_PREVIEW, 'date' => 1703892479]])
            ->reply();

        $this->assertSame(['sendChatAction', 'sendMessage', 'editMessageText', 'editMessageReplyMarkup', 'sendMessage'], $this->metodos($bot));

        // Os botões da mensagem velha saem (o ✅ antigo não pode valer sobre uma tabela que já não é a da proposta).
        $tirar = $this->dadosDe($bot, 'editMessageReplyMarkup');
        $this->assertSame(self::MENSAGEM_DO_PREVIEW, (int) $tirar['message_id']);

        // O preview novo vai por último e a pendência passa a apontar para ele.
        $this->assertSame('HTML', $this->dadosDe($bot, 'sendMessage', 1)['parse_mode']);
        $this->assertSame(7777, $pendencia->fresh()->message_id);
    }

    public function test_proposta_que_o_telegram_nao_deixa_mostrar_avisa_e_continua_valendo(): void
    {
        $this->modelo(
            $this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]),
            $this->texto('Pronto.'),
        );

        $bot = $this->bot();
        $bot->willReceive(true);              // digitando
        $bot->willReceive(true);              // a frase do modelo
        $bot->willReceive(true, ok: false);   // o preview: o Telegram recusa

        $this->conversar($bot, $this->autor->telegram_id)->hearText('lance 10 reais para a Beatriz')->reply();

        $enviados = $this->textosEnviados($bot);
        $this->assertCount(3, $enviados);
        $this->assertStringContainsString('Não consegui mostrar a proposta', $enviados[2]);
        $this->assertStringContainsString('vencem sozinhas em 30 minutos', $enviados[2]);

        // A proposta não é cancelada nem some: vence pelo prazo, como as outras.
        $this->assertSame(PendingStatus::Pending, PendingAction::query()->sole()->status);
    }

    // ---------------------------------------------------------------------
    // quem não pode, e o que dá errado
    // ---------------------------------------------------------------------

    public function test_viewer_que_o_modelo_manda_propor_recebe_a_recusa_e_nada_e_criado(): void
    {
        $this->modelo($this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]));

        $bot = $this->digitar('lance 10 reais para a Beatriz', usuario: self::VIEWER);

        $this->assertSame([AgentHandler::VIEWER_CANNOT_WRITE], $this->textosEnviados($bot));
        $this->assertSame(0, PendingAction::query()->count());
        $this->dominioIntacto();
    }

    public function test_admin_que_o_modelo_manda_chamar_tool_inexistente_pede_para_reformular(): void
    {
        // `generate_report` existe desde a F4-02: o nome inventado é outro.
        $this->modelo($this->pedidoDeTool('gerar_pdf_do_mes', ['month' => '2026-12']));

        $bot = $this->digitar('manda o relatório em pdf');

        $this->assertSame([AgentHandler::NO_TOOL], $this->textosEnviados($bot));
    }

    /** @return array<string, array{0: int}> */
    public static function falhasDaApi(): array
    {
        return [
            'sobrecarregada (529)' => [529],
            'limite de uso (429)' => [429],
        ];
    }

    #[DataProvider('falhasDaApi')]
    public function test_api_sobrecarregada_vira_frase_amigavel_sem_derrubar_o_bot(int $status): void
    {
        Exceptions::fake();
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], $status)]);

        $bot = $this->digitar('quanto a Beatriz deve?');

        $this->assertSame([AgentHandler::OVERLOADED], $this->textosEnviados($bot));
        Exceptions::assertNothingReported();
    }

    public function test_falha_de_conexao_com_a_api_vira_frase_amigavel(): void
    {
        Exceptions::fake();
        Http::fake(['api.anthropic.com/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

        $bot = $this->digitar('quanto a Beatriz deve?');

        $this->assertSame([AgentHandler::OVERLOADED], $this->textosEnviados($bot));
    }

    public function test_erro_inesperado_e_reportado_e_o_usuario_so_ve_a_frase_limpa(): void
    {
        Exceptions::fake();
        FinanceAgent::fake(fn () => throw new RuntimeException('SQLSTATE[HY000]: segredo interno do banco'));

        $bot = $this->digitar('quanto a Beatriz deve?');

        $textos = $this->textosEnviados($bot);
        $this->assertCount(1, $textos);
        $this->assertStringNotContainsString('segredo', $textos[0]);
        $this->assertStringNotContainsString('SQLSTATE', $textos[0]);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_se_o_modelo_falha_depois_de_propor_o_preview_sai_mesmo_assim(): void
    {
        Exceptions::fake();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        $bot = $this->digitar('lance 10 reais para a Beatriz no Nubank');

        // A proposta existe no banco: o usuário a vê, em vez de ela vencer sem ninguém saber.
        $this->assertSame([AgentHandler::AFTER_PARTIAL], array_slice($this->textosEnviados($bot), 0, 1));
        $this->assertSame('HTML', $this->dadosDe($bot, 'sendMessage', 1)['parse_mode']);
        $this->assertSame(1, PendingAction::query()->count());
        $this->dominioIntacto();
    }

    // ---------------------------------------------------------------------
    // memória da conversa (F3-07)
    // ---------------------------------------------------------------------

    public function test_a_segunda_mensagem_leva_a_primeira_como_historico(): void
    {
        $this->modelo($this->texto('A Beatriz deve R$ 100,00.'), $this->texto('A Maria não deve nada.'));

        $this->digitar('quanto a Beatriz deve?');
        $this->digitar('e a Maria?');

        // A 1ª conversa é nova: só o prompt.
        $this->assertCount(1, $this->mensagensDaApi(0));

        // A 2ª leva o turno anterior (frase crua e resposta) e, por último, a mensagem atual com o bloco automático.
        $mensagens = $this->mensagensDaApi(1);
        $this->assertSame(['user', 'assistant', 'user'], array_column($mensagens, 'role'));
        $this->assertSame('quanto a Beatriz deve?', $mensagens[0]['texto']);
        $this->assertSame('A Beatriz deve R$ 100,00.', $mensagens[1]['texto']);
        $this->assertStringContainsString('e a Maria?', $mensagens[2]['texto']);
        $this->assertStringContainsString('Papel do usuário: admin', $mensagens[2]['texto']);
    }

    public function test_o_historico_nao_repete_o_bloco_automatico_so_a_mensagem_atual_o_leva(): void
    {
        $this->modelo($this->texto('Um.'), $this->texto('Dois.'), $this->texto('Três.'));

        $this->digitar('primeira');
        $this->digitar('segunda');
        $this->digitar('terceira');

        $mensagens = $this->mensagensDaApi(2);

        $this->assertCount(5, $mensagens);

        $comBloco = array_keys(array_filter($mensagens, fn (array $m): bool => str_contains($m['texto'], 'CONTEXTO AUTOMÁTICO')));
        $this->assertSame([4], $comBloco, 'o bloco (data, papel, pendências) só vai na última mensagem');
        $this->assertSame(['primeira', 'Um.', 'segunda', 'Dois.'], array_column(array_slice($mensagens, 0, 4), 'texto'));
    }

    public function test_o_turno_guardado_e_a_frase_crua_e_a_resposta_que_a_pessoa_leu(): void
    {
        $this->modelo($this->texto('A Beatriz deve **R$ 100,00** em `janeiro`.'));

        $this->digitar('saldo da Beatriz');

        $turno = ConversationTurn::query()->sole();

        $this->assertSame('saldo da Beatriz', $turno->user_text, 'sem o bloco automático');
        $this->assertSame('A Beatriz deve R$ 100,00 em janeiro.', $turno->assistant_text, 'sem Markdown, como a pessoa leu');
        $this->assertSame((int) $this->autor->getKey(), (int) $turno->telegram_user_id);
        $this->assertSame($this->autor->telegram_id, $turno->chat_id);
    }

    public function test_lancar_e_depois_corrigir_com_uma_frase_solta_o_fluxo_da_conversa(): void
    {
        // O modelo (de mentira) cita o id da proposta na correção, como faria lendo o bloco automático; o id só existe
        // depois da 1ª mensagem, por isso a resposta é calculada na hora (4 chamadas à API: 2 por mensagem).
        $chamadas = 0;
        Http::fake(['api.anthropic.com/*' => function () use (&$chamadas) {
            $chamadas++;

            return Http::response(match ($chamadas) {
                1 => $this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]),
                2 => $this->texto('Pronto: confira a tabela abaixo.'),
                3 => $this->pedidoDeTool('revise_proposal', ['id' => (string) PendingAction::query()->sole()->getKey(), 'first_period' => '2027-03']),
                default => $this->texto('Corrigido.'),
            });
        }]);

        $this->digitar('lance 10 reais para a Beatriz no Nubank, janeiro de 2027', ids: [9001, self::MENSAGEM_DO_PREVIEW]);

        $pendencia = PendingAction::query()->sole();

        $bot = $this->digitar('muda para março', ids: [9002]);

        // A requisição da correção: o turno do "lance…" como histórico e, na mensagem atual, a proposta aberta no bloco.
        $mensagens = $this->mensagensDaApi(2);
        $this->assertSame(['user', 'assistant', 'user'], array_column($mensagens, 'role'));
        $this->assertSame('lance 10 reais para a Beatriz no Nubank, janeiro de 2027', $mensagens[0]['texto']);
        $this->assertSame('Pronto: confira a tabela abaixo.', $mensagens[1]['texto']);
        $this->assertStringContainsString((string) $pendencia->getKey(), $mensagens[2]['texto']);
        $this->assertStringContainsString('muda para março', $mensagens[2]['texto']);

        // A correção edita a mesma proposta (não nasceu outra) e os dois turnos ficam guardados.
        $this->assertSame(1, PendingAction::query()->count());
        $this->assertSame('2027-03', $pendencia->fresh()->payload['purchases'][0]['first_period']);
        $this->assertSame(['lance 10 reais para a Beatriz no Nubank, janeiro de 2027', 'muda para março'], ConversationTurn::query()->orderBy('id')->pluck('user_text')->all());
        $this->assertContains('editMessageText', $this->metodos($bot));
        $this->dominioIntacto();
    }

    public function test_quando_so_a_tabela_respondeu_fica_a_nota_no_historico(): void
    {
        $this->modelo(
            $this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]),
            $this->mensagemDaApi([['type' => 'text', 'text' => '']]),
        );

        $this->digitar('lance 10 reais para a Beatriz no Nubank, janeiro de 2027');

        $turno = ConversationTurn::query()->sole();
        $this->assertSame('lance 10 reais para a Beatriz no Nubank, janeiro de 2027', $turno->user_text);
        $this->assertSame(ConversationMemory::PROPOSAL_NOTE, $turno->assistant_text);
    }

    public function test_falha_depois_de_propor_guarda_o_aviso_que_a_pessoa_leu(): void
    {
        Exceptions::fake();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        $this->digitar('lance 10 reais para a Beatriz no Nubank');

        $this->assertSame(AgentHandler::AFTER_PARTIAL, ConversationTurn::query()->sole()->assistant_text);
    }

    public function test_erro_sem_proposta_nao_vira_memoria(): void
    {
        Exceptions::fake();
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $this->digitar('quanto a Beatriz deve?');

        $this->assertSame(0, ConversationTurn::query()->count(), 'a pessoa vai repetir o pedido; a frase de erro não ajuda o modelo');
    }

    public function test_viewer_recusado_e_resposta_vazia_sem_proposta_tambem_nao_viram_memoria(): void
    {
        $this->modelo($this->pedidoDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]));
        $this->digitar('lance 10 reais para a Beatriz', usuario: self::VIEWER);

        FinanceAgent::fake(['']);
        $this->digitar('faz alguma coisa');

        $this->assertSame(0, ConversationTurn::query()->count());
    }

    public function test_comando_desconhecido_nao_vira_memoria(): void
    {
        FinanceAgent::fake()->preventStrayPrompts();

        $this->digitar('/coisa', digitando: false);

        $this->assertSame(0, ConversationTurn::query()->count());
    }

    public function test_a_conversa_de_uma_pessoa_nao_aparece_para_a_outra(): void
    {
        $this->modelo($this->texto('Segredo do admin: a Beatriz deve R$ 100,00.'), $this->texto('A Maria não deve nada.'));

        $this->digitar('quanto a Beatriz deve?');
        $this->digitar('e a Maria?', usuario: self::VIEWER);

        $mensagens = $this->mensagensDaApi(1);

        $this->assertCount(1, $mensagens, 'o viewer começa sem histórico');
        $this->assertStringNotContainsString('Segredo do admin', $mensagens[0]['texto']);
    }

    public function test_so_os_ultimos_turnos_da_janela_voltam_ao_modelo(): void
    {
        config(['financeiro.ai.history_turns' => 2]);
        $this->modelo($this->texto('r1'), $this->texto('r2'), $this->texto('r3'), $this->texto('r4'));

        foreach (['p1', 'p2', 'p3', 'p4'] as $frase) {
            $this->digitar($frase);
        }

        $mensagens = $this->mensagensDaApi(3);

        $this->assertCount(5, $mensagens);
        $this->assertSame(['p2', 'r2', 'p3', 'r3'], array_column(array_slice($mensagens, 0, 4), 'texto'));
    }

    public function test_conversa_antiga_demais_comeca_do_zero(): void
    {
        $this->modelo($this->texto('Um.'), $this->texto('Dois.'));

        $this->digitar('primeira');
        $this->travel(3)->hours();
        $this->digitar('segunda');

        $this->assertCount(1, $this->mensagensDaApi(1), 'três horas depois, "hoje" e "essa" já não apontam para o que foi dito');
    }

    public function test_com_a_memoria_desligada_nada_volta_nem_e_guardado(): void
    {
        config(['financeiro.ai.history_turns' => 0]);
        $this->modelo($this->texto('Um.'), $this->texto('Dois.'));

        $this->digitar('primeira');
        $this->digitar('segunda');

        $this->assertCount(1, $this->mensagensDaApi(1));
        $this->assertSame(0, ConversationTurn::query()->count());
    }

    public function test_falha_na_memoria_nao_impede_a_resposta_e_e_reportada(): void
    {
        Exceptions::fake();
        $this->modelo($this->texto('A Beatriz não deve nada.'));

        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'conversation_turns')) {
                throw new RuntimeException('a tabela da memória quebrou');
            }
        });

        $bot = $this->digitar('quanto a Beatriz deve?');

        // Sem memória a conversa segue: a pessoa recebe a resposta do modelo, sem frase de erro.
        $this->assertSame(['A Beatriz não deve nada.'], $this->textosEnviados($bot));
        Http::assertSentCount(1);
        Exceptions::assertReported(RuntimeException::class);
    }

    // ---------------------------------------------------------------------
    // trava por chat
    // ---------------------------------------------------------------------

    private function chaveDaTrava(): string
    {
        return 'agente:chat:'.$this->autor->telegram_id;
    }

    public function test_chat_ocupado_recebe_aviso_sem_chamar_a_ia(): void
    {
        config(['financeiro.ai.lock_wait_seconds' => 0]);
        FinanceAgent::fake()->preventStrayPrompts();

        $trava = Cache::lock($this->chaveDaTrava(), 30);
        $this->assertTrue($trava->get(), 'a trava devia estar livre');

        $bot = $this->digitar('e agora?', digitando: false);

        $this->assertSame([AgentHandler::BUSY], $this->textosEnviados($bot));
        $this->assertNotContains('sendChatAction', $this->metodos($bot));
        FinanceAgent::assertNeverPrompted();

        // Quando a conversa libera, a mensagem seguinte passa.
        $trava->release();
        FinanceAgent::fake(['Agora sim.']);

        $this->assertSame(['Agora sim.'], $this->textosEnviados($this->digitar('e agora?')));
    }

    public function test_a_trava_de_um_chat_nao_segura_o_outro(): void
    {
        config(['financeiro.ai.lock_wait_seconds' => 0]);
        FinanceAgent::fake(['Oi.']);

        $outroChat = Cache::lock('agente:chat:999999', 30);
        $this->assertTrue($outroChat->get());

        $this->assertSame(['Oi.'], $this->textosEnviados($this->digitar('oi')));
    }

    public function test_a_trava_e_solta_depois_de_uma_resposta_e_depois_de_uma_falha(): void
    {
        Exceptions::fake();
        FinanceAgent::fake(['Ok.']);
        $this->digitar('oi');
        $this->assertTrue(Cache::lock($this->chaveDaTrava(), 5)->get(), 'a trava ficou presa depois de uma resposta');
        Cache::lock($this->chaveDaTrava())->forceRelease();

        FinanceAgent::fake(fn () => throw new RuntimeException('falha'));
        $this->digitar('oi');
        $this->assertTrue(Cache::lock($this->chaveDaTrava(), 5)->get(), 'a trava ficou presa depois de uma falha');
    }

    // ---------------------------------------------------------------------
    // o que não vai para a IA
    // ---------------------------------------------------------------------

    public function test_comando_desconhecido_nao_gasta_chamada_a_ia(): void
    {
        $bot = $this->digitar('/relatorio dezembro', digitando: false);

        $this->assertSame([AgentHandler::UNKNOWN_COMMAND], $this->textosEnviados($bot));
        Http::assertNothingSent();
    }

    public function test_mensagem_que_nao_e_texto_recebe_o_aviso_e_nao_chama_a_ia(): void
    {
        $bot = $this->bot();

        $this->conversar($bot, $this->autor->telegram_id)
            ->hearMessage(['photo' => [['file_id' => 'abc', 'file_unique_id' => 'def', 'width' => 10, 'height' => 10]]])
            ->reply();

        $this->assertSame([AgentHandler::ONLY_TEXT], $this->textosEnviados($bot));
        Http::assertNothingSent();
    }

    public function test_estranho_continua_em_silencio_e_a_ia_nao_e_chamada(): void
    {
        $bot = $this->digitar('lance 10 reais para a Beatriz', usuario: self::ESTRANHO, digitando: false);

        $this->assertSame([], $this->metodos($bot));
        Http::assertNothingSent();
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_clique_de_botao_sem_rota_continua_so_respondendo_ao_callback(): void
    {
        $bot = $this->conversar($this->bot(), $this->autor->telegram_id)
            ->hearUpdateType(UpdateType::CALLBACK_QUERY, [
                'message' => ['message_id' => 1, 'from' => [], 'date' => 1703892479, 'text' => 'qualquer'],
                'data' => 'botao-antigo-que-ninguem-conhece',
            ])
            ->reply();

        $this->assertSame(['answerCallbackQuery'], $this->metodos($bot));
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------------
    // uso e teto diário (F3-08)
    // ---------------------------------------------------------------------

    /** Gasta `$custo` hoje, de modo que o teto (US$ 1,00 nos testes) já esteja estourado ou perto disso. */
    private function gastarHoje(string $custo): void
    {
        LlmUsage::factory()->create(['cost_usd' => $custo, 'created_at' => now()->subMinute()]);
    }

    public function test_a_mensagem_respondida_grava_o_uso_em_nome_de_quem_pediu(): void
    {
        $this->modelo($this->texto('A Beatriz não deve nada.'));

        $this->digitar('quanto a Beatriz deve?');

        $linha = LlmUsage::query()->sole();

        $this->assertSame((int) $this->autor->getKey(), (int) $linha->telegram_user_id);
        $this->assertSame(50, $linha->input_tokens);
        $this->assertSame(10, $linha->output_tokens);
        $this->assertSame('0.000010', $linha->cost_usd); // 50 × 0,10 + 10 × 0,50 milionésimos
    }

    public function test_teto_estourado_responde_o_aviso_sem_chamar_a_ia_nem_mandar_digitando(): void
    {
        $this->gastarHoje('1.000000');
        FinanceAgent::fake()->preventStrayPrompts();

        $bot = $this->digitar('quanto a Beatriz deve?', digitando: false);

        $this->assertSame([AgentHandler::BUDGET_REACHED], $this->textosEnviados($bot));
        $this->assertSame(['sendMessage'], $this->metodos($bot), 'sem "digitando…": o modelo não vai ser chamado');
        Http::assertNothingSent();
        $this->assertSame(1, LlmUsage::query()->count(), 'a mensagem bloqueada não gasta nem registra nada');
        $this->assertSame(0, ConversationTurn::query()->count(), 'e não entra na memória da conversa');
    }

    public function test_o_aviso_vale_para_o_viewer_tambem(): void
    {
        $this->gastarHoje('1.500000');

        $bot = $this->digitar('quanto a Beatriz deve?', usuario: self::VIEWER, digitando: false);

        $this->assertSame([AgentHandler::BUDGET_REACHED], $this->textosEnviados($bot));
    }

    public function test_um_centavo_abaixo_do_teto_ainda_conversa(): void
    {
        $this->gastarHoje('0.990000');
        $this->modelo($this->texto('Oi.'));

        $this->assertSame(['Oi.'], $this->textosEnviados($this->digitar('oi')));
    }

    public function test_o_teto_vale_a_partir_da_mensagem_seguinte_a_que_o_cruzou(): void
    {
        // US$ 0,00001 = exatamente o que a 1ª mensagem custa (50 de entrada + 10 de saída).
        config(['financeiro.ai.daily_budget_usd' => '0.00001']);
        $this->modelo($this->texto('Um.'), $this->texto('Dois.'));

        // O bot falso é o mesmo nas duas mensagens e guarda só as chamadas da última: lê-se o que saiu logo depois de cada uma.
        $primeira = $this->textosEnviados($this->digitar('primeira'));
        $segunda = $this->textosEnviados($this->digitar('segunda', digitando: false));

        $this->assertSame(['Um.'], $primeira);
        $this->assertSame([AgentHandler::BUDGET_REACHED], $segunda, 'a 1ª mensagem gastou o teto inteiro; a 2ª já não chama a IA');
        Http::assertSentCount(1);
    }

    public function test_na_virada_do_dia_o_bot_volta_a_conversar(): void
    {
        $this->gastarHoje('1.000000');
        $this->assertSame([AgentHandler::BUDGET_REACHED], $this->textosEnviados($this->digitar('oi', digitando: false)));

        $this->travel(1)->days();
        $this->modelo($this->texto('Bom dia.'));

        $this->assertSame(['Bom dia.'], $this->textosEnviados($this->digitar('oi')));
    }

    public function test_teto_zero_desliga_a_ia_mesmo_sem_gasto(): void
    {
        config(['financeiro.ai.daily_budget_usd' => '0']);

        $bot = $this->digitar('oi', digitando: false);

        $this->assertSame([AgentHandler::BUDGET_REACHED], $this->textosEnviados($bot));
        Http::assertNothingSent();
    }

    public function test_com_o_teto_estourado_os_comandos_continuam_respondendo(): void
    {
        $this->gastarHoje('5.000000');

        $bot = $this->conversar($this->bot(), $this->autor->telegram_id)->hearText('/ajuda')->reply();

        $textos = $this->textosEnviados($bot);
        $this->assertCount(1, $textos);
        $this->assertStringContainsString('Comandos disponíveis', $textos[0]);
        $this->assertStringNotContainsString(AgentHandler::BUDGET_REACHED, $textos[0]);
    }

    public function test_com_o_teto_estourado_os_botoes_das_propostas_continuam_funcionando(): void
    {
        $pendencia = $this->propor($this->propostaDeLancar($this->beatriz, '100', 3));
        $this->servicoVinculaMensagem($pendencia, self::MENSAGEM_DO_PREVIEW);
        $this->gastarHoje('5.000000');

        $bot = $this->conversar($this->bot(), $this->autor->telegram_id)
            ->hearUpdateType(UpdateType::CALLBACK_QUERY, [
                'message' => ['message_id' => self::MENSAGEM_DO_PREVIEW, 'from' => [], 'date' => 1703892479, 'text' => 'Tabela'],
                'data' => "a:{$pendencia->getKey()}:no",
            ])
            ->reply();

        $this->assertSame(PendingStatus::Cancelled, $pendencia->fresh()->status, 'o ❌ é do PHP e não gasta IA');
        $this->assertNotContains(AgentHandler::BUDGET_REACHED, $this->textosEnviados($bot));
        Http::assertNothingSent();
    }

    public function test_se_o_banco_falha_ao_conferir_o_teto_a_conversa_segue_e_o_erro_e_reportado(): void
    {
        Exceptions::fake();
        $this->modelo($this->texto('Oi.'));

        // Só a soma do gasto falha (as demais consultas à tabela, como a gravação do uso, seguem).
        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'COALESCE(SUM(cost_usd)')) {
                throw new RuntimeException('a soma do gasto quebrou');
            }
        });

        $this->assertSame(['Oi.'], $this->textosEnviados($this->digitar('oi')), 'o teto é uma proteção de custo: não pode derrubar o bot');
        Exceptions::assertReported(RuntimeException::class);
    }

    // ---------------------------------------------------------------------
    // o papel vem do .env
    // ---------------------------------------------------------------------

    public function test_quem_perdeu_o_acesso_no_env_fica_sem_as_tools_de_escrita(): void
    {
        // A linha do banco ainda diz "admin", mas o `.env` já não o lista: vira viewer, e o porteiro ainda deixa passar.
        $this->assertSame(Role::Admin, $this->autor->role);
        config(['financeiro.telegram.admin_ids' => [], 'financeiro.telegram.allowed_ids' => [$this->autor->telegram_id]]);

        $this->modelo($this->texto('Ok.'));

        $this->digitar('oi');

        $this->assertCount(7, $this->corpo(0)['tools'], 'as de leitura e o generate_report');
        $this->assertStringContainsString('Papel do usuário: viewer', $this->mensagemDoUsuario(0));
    }

    // ---------------------------------------------------------------------
    // relatórios (F4-02)
    // ---------------------------------------------------------------------

    private function lancamentoDoFulano(): Member
    {
        $fulano = Member::factory()->create(['name' => 'Fulano']);
        Movement::factory()->create(['member_id' => $fulano->id, 'origin_id' => null, 'category_id' => null, 'period' => '2027-01', 'value' => '100.00', 'description' => 'Tênis']);
        Receipt::factory()->create(['member_id' => $fulano->id, 'period' => '2027-01', 'value' => '30.00', 'description' => null]);

        return $fulano;
    }

    /** @return array<string, mixed> */
    private function pedidoDeRelatorio(string $formato = 'pdf', array $extra = []): array
    {
        return $this->pedidoDeTool('generate_report', ['member' => 'Fulano', 'period_from' => '2027-01', 'period_to' => '2027-12', 'format' => $formato] + $extra);
    }

    /** Uma parte do zip do XLSX que o bot mandou (`xl/worksheets/sheet1.xml`…), para conferir o que foi dentro do arquivo. */
    private function parteDoXlsx(string $bytes, string $nome): string
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'teste-xlsx-');
        file_put_contents($caminho, $bytes);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($caminho), 'o arquivo enviado é um zip (XLSX)');
        $conteudo = (string) $zip->getFromName($nome);
        $zip->close();
        unlink($caminho);

        return $conteudo;
    }

    /** O conteúdo do arquivo que o bot mandou no `n`-ésimo `sendDocument`. */
    private function conteudoEnviado(FakeNutgram $bot, int $n = 0): string
    {
        $arquivo = $this->dadosDe($bot, 'sendDocument', $n)['document'];
        $recurso = $arquivo->getTmpResource();
        rewind($recurso);

        return (string) stream_get_contents($recurso);
    }

    public function test_pedido_de_relatorio_manda_o_texto_e_depois_o_pdf_com_nome_e_legenda(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('O relatório do Fulano de 2027 está a caminho.'));

        $bot = $this->digitar('me gera o relatório do fulano de 2027');

        $this->assertSame(['sendChatAction', 'sendMessage', 'sendChatAction', 'sendDocument'], $this->metodos($bot));
        $this->assertSame('typing', $this->dadosDe($bot, 'sendChatAction', 0)['action']);
        $this->assertSame('upload_document', $this->dadosDe($bot, 'sendChatAction', 1)['action']);
        $this->assertSame(['O relatório do Fulano de 2027 está a caminho.'], $this->textosEnviados($bot));

        $envio = $this->dadosDe($bot, 'sendDocument');

        $this->assertSame('relatorio-de-dividas-fulano-2027-01-a-2027-12.pdf', $envio['document']->getName());
        $this->assertSame('Relatório de Dívidas (PDF) · Fulano · 01/2027 a 12/2027', $envio['caption']);
        $this->assertSame((string) $this->autor->telegram_id, (string) $envio['chat_id']);
        $this->assertStringStartsWith('%PDF-', $this->conteudoEnviado($bot));
        $this->assertArrayNotHasKey('parse_mode', $envio, 'a legenda é texto puro');

        // Duas chamadas à API: o pedido da tool e a frase final. O PDF não passou pelo modelo.
        Http::assertSentCount(2);

        // Relatório só lê: o lançamento e o recebimento do cenário continuam os mesmos, e nada foi proposto nem auditado.
        $this->assertSame(1, Movement::query()->count());
        $this->assertSame(1, Receipt::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
        $this->assertSame(0, PendingAction::query()->count());
    }

    public function test_o_modelo_so_recebe_o_resumo_e_nunca_os_bytes_do_arquivo(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('A caminho.'));

        $this->digitar('relatório do fulano de 2027');

        $resultado = $this->corpo(1)['messages'][2]['content'][0];

        $this->assertSame('tool_result', $resultado['type']);
        $this->assertStringContainsString('"gerado":true', $resultado['content']);
        $this->assertStringContainsString('R$ 70,00', $resultado['content']);
        $this->assertStringNotContainsString('%PDF', $resultado['content']);
    }

    public function test_xlsx_sai_como_planilha_de_verdade_com_as_linhas_do_relatorio(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio('xlsx'), $this->texto('A planilha está a caminho.'));

        $bot = $this->digitar('manda a planilha do fulano de 2027');

        $envio = $this->dadosDe($bot, 'sendDocument');
        $bytes = $this->conteudoEnviado($bot);

        $this->assertSame('relatorio-de-dividas-fulano-2027-01-a-2027-12.xlsx', $envio['document']->getName());
        $this->assertSame('Relatório de Dívidas (XLSX) · Fulano · 01/2027 a 12/2027', $envio['caption']);
        $this->assertStringStartsWith('PK', $bytes);

        $planilha = $this->parteDoXlsx($bytes, 'xl/worksheets/sheet1.xml');

        foreach (['Lançamento', 'Recebimento', 'Tênis', 'Sem origem', 'Fulano'] as $texto) {
            $this->assertStringContainsString($texto, $planilha, $texto);
        }

        $this->assertStringContainsString('<v>46388</v>', $planilha, 'a competência 01/2027 vai como data (01/01/2027), não como texto');
        $this->assertStringNotContainsString('2027-01', $planilha);
        $this->assertStringContainsString('<v>100</v>', $planilha, 'o lançamento, como número');
        $this->assertStringContainsString('<v>30</v>', $planilha, 'o recebimento, como número');
    }

    public function test_o_modelo_escolhe_o_tipo_e_o_arquivo_e_o_nome_seguem_o_tipo(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio('pdf', ['type' => 'statement']), $this->texto('O extrato está a caminho.'));

        $bot = $this->digitar('manda o extrato do fulano de 2027');

        $envio = $this->dadosDe($bot, 'sendDocument');

        $this->assertSame('extrato-completo-fulano-2027-01-a-2027-12.pdf', $envio['document']->getName());
        $this->assertSame('Extrato Completo (PDF) · Fulano · 01/2027 a 12/2027', $envio['caption']);
        $this->assertStringStartsWith('%PDF-', $this->conteudoEnviado($bot));
    }

    public function test_viewer_tambem_recebe_o_relatorio(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('A caminho.'));

        $bot = $this->digitar('relatório do fulano de 2027', usuario: self::VIEWER);

        $this->assertContains('sendDocument', $this->metodos($bot));
        $this->assertStringStartsWith('%PDF-', $this->conteudoEnviado($bot));
    }

    public function test_relatorio_sem_registros_nao_manda_arquivo(): void
    {
        Member::factory()->create(['name' => 'Fulano']);
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('Não há lançamentos do Fulano em 2027, então não gerei o relatório.'));

        $bot = $this->digitar('relatório do fulano de 2027');

        $this->assertNotContains('sendDocument', $this->metodos($bot));
        $this->assertSame(['Não há lançamentos do Fulano em 2027, então não gerei o relatório.'], $this->textosEnviados($bot));
    }

    public function test_o_modelo_que_so_pede_o_relatorio_e_se_cala_nao_gera_a_frase_de_nao_consegui(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->mensagemDaApi([]));

        $bot = $this->digitar('relatório do fulano de 2027');

        $this->assertContains('sendDocument', $this->metodos($bot));
        $this->assertNotContains(AgentHandler::NO_ANSWER, $this->textosEnviados($bot));

        // Para o turno não sumir do histórico, fica a nota do arquivo.
        $this->assertSame(ConversationMemory::REPORT_NOTE, ConversationTurn::query()->sole()->assistant_text);
    }

    public function test_telegram_recusa_o_arquivo_e_o_usuario_e_avisado_sem_derrubar_o_bot(): void
    {
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('O relatório está a caminho.'));

        $bot = $this->bot();
        // As respostas do Telegram, na ordem das chamadas do handler; só a última (o sendDocument) é uma recusa.
        $bot->willReceive(true);                                                                         // typing
        $bot->willReceive(['message_id' => 77, 'date' => 1703892479, 'chat' => ['id' => 1, 'type' => 'private']]); // o texto da resposta
        $bot->willReceive(true);                                                                         // upload_document
        $bot->willReceive(['description' => 'Bad Request: file is too big', 'error_code' => 400], ok: false);   // sendDocument

        $bot = $this->conversar($bot, $this->autor->telegram_id)->hearMessage(['text' => 'relatório do fulano de 2027'])->reply();

        $textos = $this->textosEnviados($bot);

        $this->assertSame('O relatório está a caminho.', $textos[0]);
        $this->assertSame(ReportSender::FAILED_TO_SEND, $textos[1]);
    }

    public function test_falha_ao_montar_o_arquivo_vira_frase_e_e_reportada(): void
    {
        Exceptions::fake();
        $this->lancamentoDoFulano();
        $this->modelo($this->pedidoDeRelatorio(), $this->texto('O relatório está a caminho.'));

        // O `ReportPdf` é `final`: a falha vem do dompdf, que ele chama pela fachada.
        Pdf::shouldReceive('setOption')->andThrow(new RuntimeException('dompdf quebrou com dados internos'));

        $bot = $this->digitar('relatório do fulano de 2027');

        $this->assertNotContains('sendDocument', $this->metodos($bot));
        $this->assertContains(ReportSender::FAILED_TO_BUILD, $this->textosEnviados($bot));
        $this->assertStringNotContainsString('dompdf', implode(' ', $this->textosEnviados($bot)));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_dois_relatorios_na_mesma_mensagem_saem_na_ordem_pedida(): void
    {
        $this->lancamentoDoFulano();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->mensagemDaApi([
                ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'generate_report', 'input' => ['member' => 'Fulano', 'format' => 'pdf']],
                ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'generate_report', 'input' => ['member' => 'Fulano', 'format' => 'xlsx']],
            ], 'tool_use'))
            ->push($this->texto('O PDF e a planilha estão a caminho.')),
        ]);

        $bot = $this->digitar('manda em pdf e em planilha o relatório do fulano');

        $this->assertSame(['pdf', 'xlsx'], array_map(
            fn (int $n): string => pathinfo($this->dadosDe($bot, 'sendDocument', $n)['document']->getName(), PATHINFO_EXTENSION),
            [0, 1],
        ));
    }

    public function test_o_relatorio_sai_antes_do_preview_de_uma_proposta_da_mesma_mensagem(): void
    {
        $this->lancamentoDoFulano();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->mensagemDaApi([
                ['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'generate_report', 'input' => ['member' => 'Fulano']],
                ['type' => 'tool_use', 'id' => 'toolu_02', 'name' => 'propose_movements', 'input' => ['items' => [$this->compraDoExemplo()]]],
            ], 'tool_use'))
            ->push($this->texto('O relatório está a caminho e a proposta está pronta para conferir.')),
        ]);

        $bot = $this->digitar('manda o relatório do fulano e lança 10 para a Beatriz no nubank');

        $metodos = array_values(array_filter($this->metodos($bot), fn (string $m): bool => in_array($m, ['sendMessage', 'sendDocument'], true)));

        $this->assertSame(['sendMessage', 'sendDocument', 'sendMessage'], $metodos, 'texto, relatório, preview');
        $this->assertSame(1, PendingAction::query()->count());
    }

    // ---------------------------------------------------------------------

    /** O Telegram diz ao serviço qual mensagem carrega o preview da proposta (como o `PreviewSender` faz ao enviar). */
    private function servicoVinculaMensagem(PendingAction $pendencia, int $mensagem): void
    {
        $this->servico->bindMessage($pendencia, $mensagem);
    }
}
