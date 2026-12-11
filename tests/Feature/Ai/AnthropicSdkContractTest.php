<?php

namespace Tests\Feature\Ai;

use App\Models\TelegramUser;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Exceptions\NoSuchToolException;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\Request;
use RuntimeException;
use Stringable;
use Tests\TestCase;

/**
 * Spike da F3-01: o que o `laravel/ai` (1.6) faz com a Anthropic, provado **sem chamar a API de verdade**.
 * O cliente HTTP é falso (`Http::fake`) e devolve respostas no formato da Messages API; o teste confere o
 * que o SDK **manda** (modelo, limite de tokens, cache de prompt, schema das tools, histórico) e o que ele
 * **entende** da resposta (texto, tool_use, tokens com cache).
 *
 * Também serve de trava de atualização do pacote: o agente da Fase 3 depende de cada um destes
 * comportamentos, e uma versão nova do SDK que mude um deles quebra aqui, não em produção.
 * Só nomes fictícios. Banco `financeiro_test` (as tabelas de conversa vêm da migration publicada).
 */
class AnthropicSdkContractTest extends TestCase
{
    use RefreshDatabase;

    /** Uso do 1º passo: escreveu 3.000 tokens no cache. */
    private const USO_PASSO_1 = ['input_tokens' => 120, 'cache_creation_input_tokens' => 3000, 'cache_read_input_tokens' => 0, 'output_tokens' => 40];

    /** Uso do 2º passo: leu os mesmos 3.000 tokens do cache. */
    private const USO_PASSO_2 = ['input_tokens' => 30, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 3000, 'output_tokens' => 20];

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.anthropic.key' => 'chave-de-teste']);

        // Qualquer chamada que não tenha resposta falsa combinada quebra o teste, nunca vai para a internet.
        Http::preventStrayRequests();
    }

    // ---------------------------------------------------------------------------------------------
    // Configuração
    // ---------------------------------------------------------------------------------------------

    public function test_a_configuracao_do_projeto_aponta_para_a_anthropic_e_o_haiku(): void
    {
        $this->assertSame('anthropic', config('ai.default'));
        $this->assertSame('claude-haiku-5-5', config('ai.providers.anthropic.models.text.default'));
        $this->assertFalse(config('ai.conversations.generate_title'), 'o título automático faz uma chamada extra à IA por conversa');
    }

    // ---------------------------------------------------------------------------------------------
    // Tools, cache de prompt e tokens
    // ---------------------------------------------------------------------------------------------

    public function test_uma_rodada_com_tool_manda_modelo_cache_e_schema_e_entende_a_resposta(): void
    {
        $this->falsearTool('get_balance', ['member' => 'Beatriz']);

        $tool = new FerramentaSaldo;
        $resposta = (new AgenteDeContrato([$tool]))->prompt('Quanto a Beatriz deve?');

        $this->assertSame('Beatriz deve R$ 10,00.', $resposta->text);
        $this->assertSame(1, $tool->chamadas, 'a tool roda no PHP, uma vez');
        Http::assertSentCount(2);

        $primeira = $this->corpo(0);

        // Modelo vem do config; o limite de tokens é do agente (sem ele o SDK pede 64.000 por resposta).
        $this->assertSame('claude-haiku-5-5', $primeira['model']);
        $this->assertSame(1024, $primeira['max_tokens']);

        // O SDK não manda `temperature` para os modelos 5.x (só para 3.x e 4.x): o que o agente pede é ignorado.
        $this->assertArrayNotHasKey('temperature', $primeira);

        // Cache de prompt: `cache_control` no último bloco do `system` e na última tool.
        $this->assertSame(['type' => 'ephemeral'], $primeira['system'][array_key_last($primeira['system'])]['cache_control']);
        $this->assertSame(['type' => 'ephemeral'], $primeira['tools'][array_key_last($primeira['tools'])]['cache_control']);

        // Definição da tool: nome (do método `name()`), descrição e schema com o campo obrigatório.
        $definicao = $primeira['tools'][0];
        $this->assertSame('get_balance', $definicao['name']);
        $this->assertSame('Saldo em aberto de um devedor.', $definicao['description']);
        $this->assertSame(['member'], $definicao['input_schema']['required']);
        $this->assertSame('string', $definicao['input_schema']['properties']['member']['type']);
        $this->assertSame(['type' => 'auto'], $primeira['tool_choice']);

        // A chave vai no cabeçalho `x-api-key`, nunca no corpo.
        $this->assertSame(['chave-de-teste'], $this->requisicao(0)->header('x-api-key'));
        $this->assertStringNotContainsString('chave-de-teste', json_encode($primeira));

        // 2ª chamada: usuário, assistente (com o tool_use) e o resultado da tool devolvido ao modelo.
        $segunda = $this->corpo(1);
        $this->assertCount(3, $segunda['messages']);
        $resultado = $segunda['messages'][2]['content'][0];
        $this->assertSame('tool_result', $resultado['type']);
        $this->assertSame('toolu_01', $resultado['tool_use_id']);
        $this->assertSame('Saldo de Beatriz: R$ 10,00', $resultado['content']);
        $this->assertArrayNotHasKey('is_error', $resultado);
    }

    public function test_os_tokens_somam_os_passos_e_separam_o_cache(): void
    {
        $this->falsearTool('get_balance', ['member' => 'Beatriz']);

        $uso = (new AgenteDeContrato([new FerramentaSaldo]))->prompt('Quanto a Beatriz deve?')->usage;

        $this->assertInstanceOf(TextUsage::class, $uso);

        // `inputTokens` já inclui o que foi lido e escrito no cache (120 + 3000 + 30 + 3000).
        $this->assertSame(6150, $uso->inputTokens);
        $this->assertSame(60, $uso->outputTokens);
        $this->assertSame(3000, $uso->cacheReadInputTokens);
        $this->assertSame(3000, $uso->cacheWriteInputTokens);
        $this->assertSame(150, $uso->uncachedInputTokens());
    }

    public function test_o_evento_agent_prompted_entrega_o_uso_total_da_execucao(): void
    {
        $this->falsearTool('get_balance', ['member' => 'Beatriz']);

        $recebido = null;
        Event::listen(AgentPrompted::class, function (AgentPrompted $evento) use (&$recebido): void {
            $recebido = $evento->response->usage;
        });

        (new AgenteDeContrato([new FerramentaSaldo]))->prompt('Quanto a Beatriz deve?');

        $this->assertInstanceOf(TextUsage::class, $recebido, 'é aqui que a F3-08 grava o llm_usage, uma vez por mensagem');
        $this->assertSame(6150, $recebido->inputTokens);
        $this->assertSame(60, $recebido->outputTokens);
    }

    public function test_erro_dentro_da_tool_e_reportado_e_a_mensagem_dele_vai_para_o_modelo(): void
    {
        Exceptions::fake();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('query_movements', ['member' => 'Beatriz'], self::USO_PASSO_1))
            ->push($this->textoFinal('Não consegui consultar agora.', self::USO_PASSO_2)),
        ]);

        $resposta = (new AgenteDeContrato([new FerramentaQueFalha]))->prompt('Lançamentos da Beatriz?');

        $this->assertSame('Não consegui consultar agora.', $resposta->text, 'a execução continua e o modelo responde');
        Exceptions::assertReported(RuntimeException::class);

        // ⚠️ O texto da exceção sai do servidor, dentro do tool_result: as tools da F3-03/F3-04 devem pegar
        // os próprios erros e devolver uma frase limpa, nunca deixar uma exceção com detalhe interno subir.
        $resultado = $this->corpo(1)['messages'][2]['content'][0];
        $this->assertTrue($resultado['is_error']);
        $this->assertSame('The tool call failed: segredo interno da consulta', $resultado['content']);
    }

    // ---------------------------------------------------------------------------------------------
    // Limite de passos e tool inexistente
    // ---------------------------------------------------------------------------------------------

    public function test_no_ultimo_passo_a_tool_nao_roda_e_a_resposta_pode_vir_vazia(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('get_balance', ['member' => 'Beatriz'], self::USO_PASSO_1, 'toolu_01'))
            ->push($this->chamadaDeTool('get_balance', ['member' => 'Ana'], self::USO_PASSO_2, 'toolu_02')),
        ]);

        $tool = new FerramentaSaldo;
        $resposta = (new AgenteDeContrato([$tool], passos: 2))->prompt('Saldo de todo mundo');

        Http::assertSentCount(2);
        $this->assertSame(1, $tool->chamadas, 'o pedido do último passo não é executado');
        $this->assertSame('', $resposta->text, '⚠️ o AgentHandler (F3-06) precisa de uma frase de reserva para resposta vazia');
    }

    public function test_um_middleware_pode_proibir_tools_no_ultimo_passo_e_o_modelo_responde_em_texto(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('get_balance', ['member' => 'Beatriz'], self::USO_PASSO_1))
            ->push($this->textoFinal('Beatriz deve R$ 10,00.', self::USO_PASSO_2)),
        ]);

        $resposta = (new AgenteDeContrato([new FerramentaSaldo], passos: 2, proibirToolNoUltimoPasso: true))
            ->prompt('Quanto a Beatriz deve?');

        $this->assertSame('Beatriz deve R$ 10,00.', $resposta->text);
        $this->assertSame(['type' => 'auto'], $this->corpo(0)['tool_choice']);
        $this->assertSame(['type' => 'none'], $this->corpo(1)['tool_choice']);
    }

    public function test_tool_que_o_agente_nao_tem_derruba_a_execucao_com_excecao(): void
    {
        // Ex.: viewer, que não recebe as tools de escrita, e o modelo tenta `propose_movements` mesmo assim.
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('propose_movements', ['member' => 'Beatriz'], self::USO_PASSO_1)),
        ]);

        $this->expectException(NoSuchToolException::class);

        (new AgenteDeContrato([new FerramentaSaldo]))->prompt('Lance R$ 10 para a Beatriz');
    }

    // ---------------------------------------------------------------------------------------------
    // Memória de conversa
    // ---------------------------------------------------------------------------------------------

    public function test_historico_avulso_vai_antes_da_nova_pergunta(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->textoFinal('A Ana deve R$ 5,00.', self::USO_PASSO_2))]);

        (new AgenteDeContrato)
            ->withMessages([
                new Message('user', 'Quanto a Beatriz deve?'),
                new Message('assistant', 'Beatriz deve R$ 10,00.'),
            ])
            ->prompt('E a Ana?');

        $mensagens = $this->corpo(0)['messages'];

        $this->assertSame(['user', 'assistant', 'user'], array_column($mensagens, 'role'));
        $this->assertSame('Quanto a Beatriz deve?', $mensagens[0]['content'][0]['text']);
        $this->assertSame('E a Ana?', $mensagens[2]['content'][0]['text']);
    }

    public function test_memoria_do_sdk_grava_no_banco_sem_chamada_extra_de_titulo(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->textoFinal('Beatriz deve R$ 10,00.', self::USO_PASSO_1))
            ->push($this->textoFinal('A Ana deve R$ 5,00.', self::USO_PASSO_2)),
        ]);

        $usuario = TelegramUser::factory()->admin()->create();

        $primeira = (new AgenteComMemoria)->forUser($usuario)->prompt('Quanto a Beatriz deve?');

        // Uma conversa nova = UMA chamada à API (o título automático está desligado).
        Http::assertSentCount(1);
        $this->assertNotNull($primeira->conversationId);
        $this->assertSame(1, DB::table('agent_conversations')->count());
        $this->assertSame(2, DB::table('agent_conversation_messages')->count(), 'pergunta e resposta');
        $this->assertSame('Quanto a Beatriz deve?', DB::table('agent_conversations')->value('title'));
        $this->assertSame($usuario->id, (int) DB::table('agent_conversations')->value('participant_id'));
        $this->assertStringContainsString('input_tokens', DB::table('agent_conversation_messages')->where('role', 'assistant')->value('usage'));

        // Continuar a conversa manda o que já foi dito, nesta ordem, antes da nova pergunta.
        (new AgenteComMemoria)->continue($primeira->conversationId, as: $usuario)->prompt('E a Ana?');

        $mensagens = $this->corpo(1)['messages'];
        $this->assertSame(['user', 'assistant', 'user'], array_column($mensagens, 'role'));
        $this->assertSame('Beatriz deve R$ 10,00.', $mensagens[1]['content'][0]['text']);
        $this->assertSame('E a Ana?', $mensagens[2]['content'][0]['text']);
        $this->assertSame(1, DB::table('agent_conversations')->count(), 'continua a mesma conversa');
    }

    // ---------------------------------------------------------------------------------------------
    // Agente falso (para os testes do AgentHandler, sem API)
    // ---------------------------------------------------------------------------------------------

    public function test_agente_falso_responde_sem_tocar_na_api_e_registra_o_que_recebeu(): void
    {
        AgenteDeContrato::fake(['Resposta pronta.']);

        $resposta = (new AgenteDeContrato)->prompt('Qual o saldo?');

        $this->assertSame('Resposta pronta.', $resposta->text);
        Http::assertNothingSent();
        AgenteDeContrato::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'saldo'));
        AgenteDeContrato::assertPromptedTimes(1);
    }

    // ---------------------------------------------------------------------------------------------
    // Ajudantes
    // ---------------------------------------------------------------------------------------------

    /** Combina duas respostas: o modelo pede a tool e depois responde em texto. */
    private function falsearTool(string $nome, array $entrada): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool($nome, $entrada, self::USO_PASSO_1))
            ->push($this->textoFinal('Beatriz deve R$ 10,00.', self::USO_PASSO_2)),
        ]);
    }

    /** Resposta no formato da Messages API em que o modelo pede uma tool. */
    private function chamadaDeTool(string $nome, array $entrada, array $uso, string $id = 'toolu_01'): array
    {
        return $this->mensagem([['type' => 'tool_use', 'id' => $id, 'name' => $nome, 'input' => $entrada]], 'tool_use', $uso);
    }

    /** Resposta no formato da Messages API em que o modelo responde em texto e encerra. */
    private function textoFinal(string $texto, array $uso): array
    {
        return $this->mensagem([['type' => 'text', 'text' => $texto]], 'end_turn', $uso);
    }

    private function mensagem(array $conteudo, string $parada, array $uso): array
    {
        return [
            'id' => 'msg_teste',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => $conteudo,
            'stop_reason' => $parada,
            'stop_sequence' => null,
            'usage' => $uso,
        ];
    }

    /** A n-ésima requisição que o SDK mandou (0 = primeira). */
    private function requisicao(int $indice): HttpRequest
    {
        return Http::recorded()->values()[$indice][0];
    }

    /**
     * O corpo como a Anthropic o recebe (JSON decodificado). O `data()` do cliente HTTP devolve os objetos
     * que o SDK montou (ex.: `properties` como stdClass), então é o JSON enviado que vale conferir.
     *
     * @return array<string, mixed>
     */
    private function corpo(int $indice): array
    {
        return json_decode($this->requisicao($indice)->body(), true, flags: JSON_THROW_ON_ERROR);
    }
}

/**
 * Agente mínimo com as peças que o `FinanceAgent` da F3-02 vai ter: instruções, tools, limite de passos e de
 * tokens vindos de métodos (e não de atributos fixos, para poderem ler o config) e o cache de prompt.
 */
#[CacheInstructions]
#[CacheToolDefinitions]
final class AgenteDeContrato implements Agent, HasMiddleware, HasTools
{
    use Promptable;

    /** @param  list<Tool>  $tools */
    public function __construct(
        private readonly array $tools = [],
        private readonly int $passos = 6,
        private readonly bool $proibirToolNoUltimoPasso = false,
    ) {}

    public function instructions(): Stringable|string
    {
        return 'Você é o agente do Financeiro. Texto de teste.';
    }

    public function tools(): iterable
    {
        return $this->tools;
    }

    public function maxSteps(): int
    {
        return $this->passos;
    }

    public function maxTokens(): int
    {
        return 1024;
    }

    public function temperature(): float
    {
        return 0.0;
    }

    public function middleware(): array
    {
        if (! $this->proibirToolNoUltimoPasso) {
            return [];
        }

        return [
            fn (PendingStep $passo, Closure $proximo) => $proximo(
                $passo->isFinalStep ? $passo->withToolChoice(ToolChoice::none) : $passo,
            ),
        ];
    }
}

/** Agente com a memória de conversa do SDK (tabelas `agent_conversations*`). */
final class AgenteComMemoria implements Agent, Conversational
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): Stringable|string
    {
        return 'Você é o agente do Financeiro. Texto de teste.';
    }

    protected function maxConversationMessages(): int
    {
        return 20;
    }
}

final class FerramentaSaldo implements Tool
{
    public int $chamadas = 0;

    public function name(): string
    {
        return 'get_balance';
    }

    public function description(): Stringable|string
    {
        return 'Saldo em aberto de um devedor.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->description('Nome do devedor')->required()];
    }

    public function handle(Request $request): Stringable|string
    {
        $this->chamadas++;

        return 'Saldo de '.$request->string('member').': R$ 10,00';
    }
}

final class FerramentaQueFalha implements Tool
{
    public function name(): string
    {
        return 'query_movements';
    }

    public function description(): Stringable|string
    {
        return 'Consulta lançamentos.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['member' => $schema->string()->required()];
    }

    public function handle(Request $request): Stringable|string
    {
        throw new RuntimeException('segredo interno da consulta');
    }
}
