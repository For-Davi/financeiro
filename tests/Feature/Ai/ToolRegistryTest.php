<?php

namespace Tests\Feature\Ai;

use App\Ai\Context\AgentContextBuilder;
use App\Ai\FinanceAgent;
use App\Ai\MessageTools;
use App\Ai\ToolRegistry;
use App\Ai\Tools\AgentTool;
use App\Domain\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\NoSuchToolException;
use Laravel\Ai\Tools\Request;
use Tests\Feature\Domain\Concerns\MakesPendingActions;
use Tests\TestCase;

/**
 * Registro de tools por papel (F3-05): o viewer **não recebe** as tools de escrita (recebe as 7 de leitura, com o
 * `generate_report` da F4-02), o admin recebe as 15 da seção 8, e cada mensagem ganha tools, sessão de proposta e caixa de
 * relatórios novas. O que sai para a API é conferido com o cliente HTTP falso (nada de chamada real). Só nomes fictícios.
 */
class ToolRegistryTest extends TestCase
{
    use MakesPendingActions;
    use RefreshDatabase;

    /** As seis de leitura, na ordem da seção 8.2 (a ordem faz parte do prefixo cacheado). */
    private const LEITURA = ['find_entities', 'query_movements', 'aggregate', 'get_balance', 'list_installments', 'query_receipts'];

    /** O relatório (seção 8.2, F4-02): lê e pede o arquivo; todo papel o recebe, logo depois das de leitura. */
    private const RELATORIO = ['generate_report'];

    /** As oito de proposta, na ordem da seção 8.3. */
    private const ESCRITA = [
        'propose_movements', 'propose_update_movements', 'propose_delete_movements', 'propose_receipt',
        'propose_update_receipt', 'propose_delete_receipt', 'propose_entity_change', 'revise_proposal',
    ];

    private const USO = ['input_tokens' => 50, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'output_tokens' => 10];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararServico();

        config(['ai.providers.anthropic.key' => 'chave-de-teste']);

        // Nenhuma chamada sem resposta combinada: nada vai para a internet.
        Http::preventStrayRequests();
    }

    private function registro(): ToolRegistry
    {
        return $this->app->make(ToolRegistry::class);
    }

    private function mensagem(Role $papel = Role::Admin, ?TelegramUser $autor = null, int $chat = 555): MessageTools
    {
        return $this->registro()->forMessage($autor ?? $this->autor, $papel, $chat);
    }

    // ---------------------------------------------------------------------------------------------
    // Quem recebe o quê
    // ---------------------------------------------------------------------------------------------

    public function test_o_admin_recebe_as_15_tools_da_secao_8_na_ordem(): void
    {
        $this->assertSame([...self::LEITURA, ...self::RELATORIO, ...self::ESCRITA], $this->mensagem(Role::Admin)->names());
        $this->assertCount(15, $this->mensagem(Role::Admin)->tools);
    }

    public function test_o_viewer_recebe_so_as_de_leitura_e_o_relatorio(): void
    {
        $nomes = $this->mensagem(Role::Viewer)->names();

        $this->assertSame([...self::LEITURA, ...self::RELATORIO], $nomes);

        foreach ($nomes as $nome) {
            $this->assertStringStartsNotWith('propose_', $nome);
            $this->assertNotSame('revise_proposal', $nome);
        }
    }

    public function test_o_papel_vem_do_parametro_e_nao_da_linha_do_banco(): void
    {
        // A linha de `telegram_users` diz "admin", mas quem manda é o papel que o middleware resolveu pelo `.env`.
        $this->assertSame(Role::Admin, $this->autor->role);

        $this->assertSame([...self::LEITURA, ...self::RELATORIO], $this->mensagem(Role::Viewer, $this->autor)->names());

        // E o contrário: linha de viewer, `.env` diz admin → recebe as 15.
        $viewerNoBanco = TelegramUser::factory()->viewer()->create();
        $this->assertCount(15, $this->mensagem(Role::Admin, $viewerNoBanco)->tools);
    }

    public function test_so_os_nomes_do_registro_existem_e_nao_se_repetem(): void
    {
        $tools = $this->mensagem(Role::Admin)->tools;
        $nomes = array_map(static fn (AgentTool $t): string => $t->name(), $tools);

        $this->assertSame($nomes, array_values(array_unique($nomes)), 'dois nomes iguais para o modelo');
        $this->assertCount(count(ToolRegistry::READ_TOOLS) + count(ToolRegistry::REPORT_TOOLS) + count(ToolRegistry::WRITE_TOOLS), $tools);

        foreach ($nomes as $nome) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z_]*$/', $nome, 'o nome da tool é snake_case');
        }
    }

    public function test_o_prompt_cita_cada_tool_que_o_registro_entrega(): void
    {
        $prompt = $this->app->make(AgentContextBuilder::class)->system();

        foreach ($this->mensagem(Role::Admin)->names() as $nome) {
            $this->assertStringContainsString("`{$nome}`", $prompt, "o prompt não cita a tool {$nome}");
        }
    }

    public function test_generate_report_esta_no_registro_dos_dois_papeis_e_o_prompt_o_explica(): void
    {
        // O prompt dizia que relatório em PDF/CSV não existia (F3-05). Com a F4-02 isso virou o contrário, e as frases travam.
        $this->assertContains('generate_report', $this->mensagem(Role::Admin)->names());
        $this->assertContains('generate_report', $this->mensagem(Role::Viewer)->names());

        $prompt = $this->app->make(AgentContextBuilder::class)->system();

        $this->assertStringNotContainsString('Relatórios em PDF ou CSV ainda não existem', $prompt);
        $this->assertStringContainsString('o sistema envia o arquivo ao chat logo depois da sua resposta', $prompt);
        $this->assertStringContainsString('não diga que já foi enviado', $prompt);
    }

    public function test_o_prompt_ensina_os_cinco_tipos_e_que_planilha_e_xlsx(): void
    {
        $prompt = $this->app->make(AgentContextBuilder::class)->system();

        foreach (['`debts`', '`origin`', '`category`', '`statement`', '`balance`'] as $tipo) {
            $this->assertStringContainsString($tipo, $prompt, "o prompt não explica o tipo {$tipo}");
        }

        $this->assertStringContainsString('"planilha" ou "excel" é XLSX', $prompt);
        $this->assertStringContainsString('não existe CSV', $prompt, 'o modelo não pode oferecer CSV');
        $this->assertStringNotContainsString('PDF ou CSV', $prompt);
        $this->assertStringNotContainsString('ainda não existe', $prompt, 'o relatório por origem e por categoria agora existem');
    }

    public function test_cada_mensagem_ganha_uma_caixa_de_relatorios_nova_e_a_tool_usa_a_da_sua_mensagem(): void
    {
        $beatriz = Member::factory()->create(['name' => 'Beatriz']);
        Movement::factory()->create(['member_id' => $beatriz->id, 'origin_id' => null, 'category_id' => null, 'period' => '2027-01', 'value' => '10.00']);

        $a = $this->mensagem(Role::Admin, chat: 111);
        $b = $this->mensagem(Role::Admin, chat: 222);

        $this->assertNotSame($a->outbox, $b->outbox);

        $resposta = $this->chamar($a, 'generate_report', ['member' => 'Beatriz']);

        $this->assertTrue($resposta['gerado'], json_encode($resposta, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $a->outbox->requested());
        $this->assertSame([], $b->outbox->requested(), 'o relatório de uma mensagem não vaza para a outra');
    }

    // ---------------------------------------------------------------------------------------------
    // Uma sessão por mensagem
    // ---------------------------------------------------------------------------------------------

    public function test_cada_mensagem_ganha_tools_e_sessao_novas(): void
    {
        $a = $this->mensagem(Role::Admin, chat: 111);
        $b = $this->mensagem(Role::Admin, chat: 222);

        $this->assertNotSame($a->session, $b->session);
        $this->assertSame(111, $a->session->chatId);
        $this->assertSame(222, $b->session->chatId);
        $this->assertSame($this->autor->getKey(), $a->session->author->getKey());

        foreach ($a->tools as $i => $tool) {
            $this->assertNotSame($tool, $b->tools[$i], 'a tool não pode ser repartida entre mensagens');
        }
    }

    public function test_a_proposta_de_uma_mensagem_nao_aparece_na_sessao_da_outra(): void
    {
        $this->cadastros();

        $a = $this->mensagem(Role::Admin, chat: 111);
        $b = $this->mensagem(Role::Admin, chat: 222);

        $this->chamar($a, 'propose_movements', ['items' => [$this->compraDoExemplo()]]);

        $this->assertCount(1, $a->session->proposed());
        $this->assertSame([], $b->session->proposed());
    }

    public function test_as_oito_tools_de_escrita_dividem_a_mesma_sessao(): void
    {
        $this->cadastros();

        $mensagem = $this->mensagem(Role::Admin);

        // Propõe e depois revisa a mesma proposta, cada uma por uma tool diferente: a sessão fica com UMA proposta (a revisada).
        $criada = $this->chamar($mensagem, 'propose_movements', ['items' => [$this->compraDoExemplo()]]);
        $this->assertTrue($criada['criada']);
        $this->assertCount(1, $mensagem->session->proposed());

        $revisada = $this->chamar($mensagem, 'revise_proposal', ['id' => $criada['id'], 'value' => '20']);
        $this->assertTrue($revisada['revisada'], json_encode($revisada, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $mensagem->session->proposed());
        $this->assertSame($criada['id'], (string) $mensagem->session->proposed()[0]->pending->getKey());

        // Uma proposta de outro tipo entra na mesma sessão, depois da primeira.
        $segunda = $this->chamar($mensagem, 'propose_entity_change', ['kind' => 'category', 'operation' => 'create', 'name' => 'Mercado']);
        $this->assertTrue($segunda['criada'], json_encode($segunda, JSON_UNESCAPED_UNICODE));
        $this->assertCount(2, $mensagem->session->proposed());
    }

    // ---------------------------------------------------------------------------------------------
    // O que o SDK manda para a API e o que o viewer não consegue
    // ---------------------------------------------------------------------------------------------

    public function test_o_corpo_do_admin_leva_as_15_tools_com_o_cache_na_ultima(): void
    {
        $this->falsearTexto('Oi.');

        $this->perguntar(Role::Admin, 'oi');

        $corpo = $this->corpo(0);

        $this->assertSame([...self::LEITURA, ...self::RELATORIO, ...self::ESCRITA], array_column($corpo['tools'], 'name'));
        $this->assertSame(['type' => 'ephemeral'], $corpo['tools'][array_key_last($corpo['tools'])]['cache_control']);
        $this->assertSame('revise_proposal', $corpo['tools'][array_key_last($corpo['tools'])]['name']);
        $this->assertSame(['type' => 'auto'], $corpo['tool_choice']);
    }

    public function test_o_corpo_do_viewer_nao_leva_nenhuma_tool_de_escrita(): void
    {
        $this->falsearTexto('Oi.');

        $this->perguntar(Role::Viewer, 'oi');

        $corpo = $this->corpo(0);

        $this->assertSame([...self::LEITURA, ...self::RELATORIO], array_column($corpo['tools'], 'name'));
        $this->assertSame(['type' => 'ephemeral'], $corpo['tools'][array_key_last($corpo['tools'])]['cache_control']);
        $this->assertSame('generate_report', $corpo['tools'][array_key_last($corpo['tools'])]['name']);
        $this->assertStringNotContainsString('propose_', json_encode($corpo['tools']));
        $this->assertStringNotContainsString('revise_proposal', json_encode($corpo['tools']));
    }

    public function test_viewer_que_o_modelo_manda_propor_derruba_a_execucao_e_nada_e_criado(): void
    {
        $this->cadastros();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]])),
        ]);

        try {
            $this->perguntar(Role::Viewer, 'lance 10 para a Beatriz');
            $this->fail('o SDK devia recusar a tool que o viewer não tem');
        } catch (NoSuchToolException) {
            // O AgentHandler (F3-06) captura isto e responde com uma frase de recusa.
        }

        Http::assertSentCount(1);
        $this->assertSame(0, PendingAction::query()->count());
        $this->assertSame(0, Movement::query()->count());
    }

    public function test_admin_pede_a_tool_e_a_proposta_nasce_sem_gravar_nada_no_dominio(): void
    {
        $this->cadastros();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->chamadaDeTool('propose_movements', ['items' => [$this->compraDoExemplo()]]))
            ->push($this->mensagemDaApi([['type' => 'text', 'text' => 'Pronto para conferir.']], 'end_turn')),
        ]);

        $mensagem = $this->mensagem(Role::Admin);
        $resposta = $this->agente($mensagem)->prompt('lance 10 para a Beatriz no Nubank');

        $this->assertSame('Pronto para conferir.', $resposta->text);
        Http::assertSentCount(2);

        // O que o modelo recebeu de volta foi o resumo da tool, e a proposta ficou na sessão para o handler enviar o preview.
        $resultado = $this->corpo(1)['messages'][2]['content'][0];
        $this->assertSame('tool_result', $resultado['type']);
        $this->assertStringContainsString('AINDA NÃO foi gravada', $resultado['content']);

        $this->assertCount(1, $mensagem->session->proposed());
        $this->assertSame(1, PendingAction::query()->count());

        // Princípio central: o domínio continua intacto.
        $this->assertSame(0, Movement::query()->count());
        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame(0, AuditLog::query()->count());
    }

    // ---------------------------------------------------------------------------------------------
    // Ajudantes
    // ---------------------------------------------------------------------------------------------

    private function cadastros(): void
    {
        Member::factory()->create(['name' => 'Beatriz']);
        Origin::factory()->create(['name' => 'Nubank']);
    }

    /** @return array<string, mixed> */
    private function compraDoExemplo(): array
    {
        return ['value' => '10', 'first_period' => '2027-01', 'date_buy' => '10/12/2026', 'member' => 'Beatriz', 'origin' => 'Nubank'];
    }

    /**
     * Chama a tool pelo nome, como o SDK faria (`handle(Request)`), e devolve o JSON que o modelo leria.
     *
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private function chamar(MessageTools $mensagem, string $nome, array $argumentos): array
    {
        $tool = collect($mensagem->tools)->first(fn (AgentTool $t): bool => $t->name() === $nome);
        $this->assertNotNull($tool, "a mensagem não tem a tool {$nome}");

        $json = json_decode((string) $tool->handle(new Request($argumentos)), true);
        $this->assertIsArray($json);

        return $json;
    }

    private function agente(MessageTools $mensagem, Role $papel = Role::Admin): FinanceAgent
    {
        $contexto = $this->app->make(AgentContextBuilder::class)->build($this->autor, $papel, 555);

        return new FinanceAgent($contexto->system, $mensagem->tools);
    }

    /** Monta o agente do papel como o handler fará (F3-06) e manda a frase. */
    private function perguntar(Role $papel, string $frase): void
    {
        $this->agente($this->mensagem($papel), $papel)->prompt($frase);
    }

    private function falsearTexto(string $texto): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->mensagemDaApi([['type' => 'text', 'text' => $texto]], 'end_turn'))]);
    }

    /** @param  array<string, mixed>  $entrada */
    private function chamadaDeTool(string $nome, array $entrada): array
    {
        return $this->mensagemDaApi([['type' => 'tool_use', 'id' => 'toolu_01', 'name' => $nome, 'input' => $entrada]], 'tool_use');
    }

    /** @param  list<array<string, mixed>>  $conteudo */
    private function mensagemDaApi(array $conteudo, string $parada): array
    {
        return [
            'id' => 'msg_teste', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => $conteudo, 'stop_reason' => $parada, 'stop_sequence' => null, 'usage' => self::USO,
        ];
    }

    /** @return array<string, mixed> o corpo da n-ésima requisição que o SDK mandou (0 = primeira) */
    private function corpo(int $indice): array
    {
        /** @var HttpRequest $requisicao */
        $requisicao = Http::recorded()->values()[$indice][0];

        return json_decode($requisicao->body(), true, flags: JSON_THROW_ON_ERROR);
    }
}
