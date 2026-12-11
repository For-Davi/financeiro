<?php

namespace Tests\Feature\Ai;

use App\Ai\Context\AgentContextBuilder;
use App\Ai\FinanceAgent;
use App\Domain\Enums\Role;
use App\Models\Category;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Tests\TestCase;

/**
 * F3-02: o `FinanceAgent` sobre o `laravel/ai`, **sem chamar a API de verdade** (cliente HTTP falso). Confere
 * o que ele manda: instruções com `cache_control`, limite de tokens do config, modelo e o texto da pessoa.
 * Só dados fictícios. Banco `financeiro_test`.
 */
class FinanceAgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.anthropic.key' => 'chave-de-teste']);

        Http::preventStrayRequests();
    }

    public function test_os_limites_vem_do_config(): void
    {
        config(['financeiro.ai.max_steps' => 4, 'financeiro.ai.max_tokens' => 1500]);

        $agente = new FinanceAgent('instruções');

        $this->assertSame(4, $agente->maxSteps());
        $this->assertSame(1500, $agente->maxTokens());
    }

    public function test_os_limites_tem_um_piso_para_um_env_errado_nao_travar_o_agente(): void
    {
        config(['financeiro.ai.max_steps' => 0, 'financeiro.ai.max_tokens' => 0]);

        $agente = new FinanceAgent('instruções');

        $this->assertSame(1, $agente->maxSteps());
        $this->assertSame(256, $agente->maxTokens());
    }

    public function test_os_padroes_do_config_sao_seis_passos_e_dois_mil_tokens(): void
    {
        $this->assertSame(6, config('financeiro.ai.max_steps'));
        $this->assertSame(2048, config('financeiro.ai.max_tokens'));
    }

    public function test_manda_as_instrucoes_com_cache_o_limite_de_tokens_e_o_texto_da_pessoa(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_teste',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Tudo certo.']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 50, 'output_tokens' => 4, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ])]);

        Category::factory()->create(['name' => 'Mercado']);
        $usuario = TelegramUser::factory()->admin()->create();
        $contexto = app(AgentContextBuilder::class)->build($usuario, Role::Admin, (int) $usuario->telegram_id);

        $resposta = (new FinanceAgent($contexto->system))->prompt($contexto->prompt('oi'));

        $this->assertSame('Tudo certo.', $resposta->text);
        Http::assertSentCount(1);

        $corpo = json_decode(Http::recorded()->values()[0][0]->body(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('claude-haiku-5-5', $corpo['model']);
        $this->assertSame(2048, $corpo['max_tokens'], 'sem o limite do agente o SDK pede 64.000');
        $this->assertArrayNotHasKey('temperature', $corpo);

        // O prompt de sistema inteiro é UM bloco, com o cache no fim dele, e nada que muda a cada mensagem.
        $this->assertCount(1, $corpo['system']);
        $this->assertSame($contexto->system, $corpo['system'][0]['text']);
        $this->assertSame(['type' => 'ephemeral'], $corpo['system'][0]['cache_control']);
        $this->assertStringContainsString('Mercado', $corpo['system'][0]['text']);
        $this->assertStringNotContainsString('CONTEXTO AUTOMÁTICO — escrito', $corpo['system'][0]['text']);

        // O bloco automático e a frase da pessoa vão na mensagem, depois do trecho cacheado.
        $this->assertCount(1, $corpo['messages']);
        $this->assertSame('user', $corpo['messages'][0]['role']);
        $this->assertSame($contexto->prompt('oi'), $this->textoDaMensagem($corpo['messages'][0]['content']));
    }

    public function test_sem_tools_ainda_o_corpo_nao_leva_tools_nem_tool_choice(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_teste',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Ok']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 5, 'output_tokens' => 1],
        ])]);

        (new FinanceAgent('instruções'))->prompt('oi');

        $corpo = json_decode(Http::recorded()->values()[0][0]->body(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('tools', $corpo, 'as tools entram na F3-03/F3-04');
        $this->assertArrayNotHasKey('tool_choice', $corpo);
    }

    public function test_o_historico_vai_antes_do_prompt_atual_e_fora_do_trecho_cacheado(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_teste', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 5, 'output_tokens' => 1],
        ])]);

        $historico = [
            new Message('user', 'lance 100 para a Beatriz'),
            new AssistantMessage('Preparei a proposta.'),
        ];
        $agente = new FinanceAgent('instruções', [], $historico);

        $this->assertSame($historico, $agente->messages());

        $agente->prompt('é 2026');

        $corpo = json_decode(Http::recorded()->values()[0][0]->body(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['user', 'assistant', 'user'], array_column($corpo['messages'], 'role'));
        $this->assertSame('lance 100 para a Beatriz', $this->textoDaMensagem($corpo['messages'][0]['content']));
        $this->assertSame('Preparei a proposta.', $this->textoDaMensagem($corpo['messages'][1]['content']));
        $this->assertSame('é 2026', $this->textoDaMensagem($corpo['messages'][2]['content']));

        // O histórico muda a cada turno: não entra no prefixo cacheado (só o `system` e as tools levam `cache_control`).
        $this->assertStringNotContainsString('cache_control', json_encode($corpo['messages']));
        $this->assertSame(['type' => 'ephemeral'], $corpo['system'][0]['cache_control']);
    }

    public function test_o_agente_diz_a_quem_o_gasto_e_atribuido(): void
    {
        $this->assertNull((new FinanceAgent('instruções'))->billedTo(), 'sem dono, o uso não é gravado');
        $this->assertSame(42, (new FinanceAgent('instruções', billedTo: 42))->billedTo());
    }

    public function test_sem_historico_so_o_prompt_vai_nas_mensagens(): void
    {
        $this->assertSame([], (new FinanceAgent('instruções'))->messages());
    }

    public function test_a_chave_nunca_vai_no_corpo_so_no_cabecalho(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_teste', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => 'Ok']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 5, 'output_tokens' => 1],
        ])]);

        (new FinanceAgent('instruções'))->prompt('oi');

        $requisicao = Http::recorded()->values()[0][0];

        $this->assertSame(['chave-de-teste'], $requisicao->header('x-api-key'));
        $this->assertStringNotContainsString('chave-de-teste', $requisicao->body());
    }

    /**
     * O SDK manda o conteúdo da mensagem como texto ou como lista de blocos; devolve o texto do primeiro bloco.
     *
     * @param  string|list<array<string, mixed>>  $conteudo
     */
    private function textoDaMensagem(string|array $conteudo): string
    {
        return is_string($conteudo) ? $conteudo : (string) $conteudo[0]['text'];
    }
}
