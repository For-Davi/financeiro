<?php

namespace Tests\Feature\Ai;

use App\Ai\FinanceAgent;
use App\Ai\Usage\RecordLlmUsage;
use App\Models\LlmUsage;
use App\Models\TelegramUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RuntimeException;
use Stringable;
use Tests\TestCase;

/**
 * F3-08: o registro do uso da API em `llm_usage` ({@see RecordLlmUsage}), **uma linha por chamada**. A API
 * da Anthropic é falsa (`Http::fake`) e devolve o `usage` que cada teste combina; o `laravel/ai` de verdade monta o
 * pedido e dispara os eventos. Banco `financeiro_test`, só dados fictícios.
 */
class RecordLlmUsageTest extends TestCase
{
    use RefreshDatabase;

    private TelegramUser $ana;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.providers.anthropic.key' => 'chave-de-teste']);

        Http::preventStrayRequests();

        $this->ana = TelegramUser::factory()->admin()->create();
    }

    // ---------------------------------------------------------------------
    // apoio
    // ---------------------------------------------------------------------

    /**
     * @param  array{input?: int, cache_write?: int, cache_read?: int, output?: int}  $uso  `input` é só a entrada sem cache,
     *                                                                                      como a API da Anthropic a informa
     * @param  list<array<string, mixed>>  $conteudo
     * @return array<string, mixed>
     */
    private function resposta(array $conteudo, array $uso, string $parada = 'end_turn', string $modelo = 'claude-haiku-5-5'): array
    {
        return [
            'id' => 'msg_teste', 'type' => 'message', 'role' => 'assistant', 'model' => $modelo,
            'content' => $conteudo, 'stop_reason' => $parada, 'stop_sequence' => null,
            'usage' => [
                'input_tokens' => $uso['input'] ?? 0,
                'cache_creation_input_tokens' => $uso['cache_write'] ?? 0,
                'cache_read_input_tokens' => $uso['cache_read'] ?? 0,
                'output_tokens' => $uso['output'] ?? 0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function texto(string $texto, array $uso, string $modelo = 'claude-haiku-5-5'): array
    {
        return $this->resposta([['type' => 'text', 'text' => $texto]], $uso, modelo: $modelo);
    }

    /** @return array<string, mixed> */
    private function pedidoDeTool(array $uso): array
    {
        return $this->resposta([['type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_balance', 'input' => ['member' => 'Beatriz']]], $uso, 'tool_use');
    }

    private function agente(?int $dono, array $tools = []): FinanceAgent
    {
        return new FinanceAgent('instruções de teste', $tools, [], billedTo: $dono);
    }

    private function ferramenta(): Tool
    {
        return new class implements Tool
        {
            public function name(): string
            {
                return 'get_balance';
            }

            public function description(): Stringable|string
            {
                return 'Saldo de um devedor.';
            }

            public function schema(JsonSchema $schema): array
            {
                return ['member' => $schema->string()->required()];
            }

            public function handle(Request $request): Stringable|string
            {
                return 'R$ 10,00';
            }
        };
    }

    private function modelo(array ...$respostas): void
    {
        $sequencia = Http::sequence();

        foreach ($respostas as $resposta) {
            $sequencia->push($resposta);
        }

        Http::fake(['api.anthropic.com/*' => $sequencia]);
    }

    // ---------------------------------------------------------------------
    // o que é gravado
    // ---------------------------------------------------------------------

    public function test_uma_chamada_vira_uma_linha_com_os_tokens_e_o_custo(): void
    {
        $this->modelo($this->texto('Oi.', ['input' => 740, 'cache_read' => 15_000, 'output' => 150]));

        $this->agente($this->ana->getKey())->prompt('oi');

        $linha = LlmUsage::query()->sole();

        $this->assertSame((int) $this->ana->getKey(), (int) $linha->telegram_user_id);
        $this->assertSame('claude-haiku-5-5', $linha->model);
        $this->assertSame(740, $linha->input_tokens, 'só a entrada sem cache');
        $this->assertSame(15_000, $linha->cache_read_tokens);
        $this->assertSame(0, $linha->cache_write_tokens);
        $this->assertSame(150, $linha->output_tokens);
        $this->assertSame('0.000299', $linha->cost_usd);
        $this->assertSame(15_740, $linha->inputTokensTotal());
    }

    public function test_a_escrita_de_cache_e_gravada_a_parte_e_custa_mais_que_a_leitura(): void
    {
        $this->modelo($this->texto('Oi.', ['input' => 740, 'cache_write' => 15_000, 'output' => 150]));

        $this->agente($this->ana->getKey())->prompt('oi');

        $linha = LlmUsage::query()->sole();

        $this->assertSame(740, $linha->input_tokens);
        $this->assertSame(15_000, $linha->cache_write_tokens);
        $this->assertSame(0, $linha->cache_read_tokens);
        $this->assertSame('0.002024', $linha->cost_usd);
    }

    public function test_uma_mensagem_com_ferramenta_grava_uma_linha_por_chamada_com_o_uso_de_cada_uma(): void
    {
        $this->modelo(
            $this->pedidoDeTool(['input' => 800, 'cache_read' => 12_000, 'output' => 60]),
            $this->texto('A Beatriz deve R$ 10,00.', ['input' => 200, 'cache_read' => 12_900, 'output' => 40]),
        );

        $this->agente($this->ana->getKey(), [$this->ferramenta()])->prompt('quanto a Beatriz deve?');

        $linhas = LlmUsage::query()->orderBy('id')->get();

        $this->assertCount(2, $linhas, 'duas idas à API, duas linhas');
        $this->assertSame([800, 200], $linhas->pluck('input_tokens')->all());
        $this->assertSame([12_000, 12_900], $linhas->pluck('cache_read_tokens')->all());
        $this->assertSame([60, 40], $linhas->pluck('output_tokens')->all());
        // 800×0,10 + 12.000×0,01 + 60×0,50 = 230 e 200×0,10 + 12.900×0,01 + 40×0,50 = 169 milionésimos
        $this->assertSame(['0.000230', '0.000169'], $linhas->pluck('cost_usd')->all());
    }

    public function test_o_modelo_que_respondeu_e_o_que_define_a_tarifa(): void
    {
        $this->modelo($this->texto('Oi.', ['input' => 1_000_000], modelo: 'claude-sonnet-5-5'));

        $this->agente($this->ana->getKey())->prompt('oi');

        $linha = LlmUsage::query()->sole();

        $this->assertSame('claude-sonnet-5-5', $linha->model);
        $this->assertSame('2.000000', $linha->cost_usd);
    }

    // ---------------------------------------------------------------------
    // quem paga, e quando não grava
    // ---------------------------------------------------------------------

    public function test_agente_sem_dono_nao_grava_nada_e_nem_tenta(): void
    {
        Exceptions::fake();
        $this->modelo($this->texto('Oi.', ['input' => 100, 'output' => 10]));

        $this->agente(null)->prompt('oi');

        $this->assertSame(0, LlmUsage::query()->count());
        Exceptions::assertNothingReported(); // gravar sem dono bateria na chave estrangeira e só o `report()` esconderia
    }

    public function test_chamada_sem_nenhum_token_nao_grava_linha(): void
    {
        $this->modelo($this->texto('Oi.', []));

        $this->agente($this->ana->getKey())->prompt('oi');

        $this->assertSame(0, LlmUsage::query()->count());
    }

    public function test_o_gasto_e_atribuido_a_quem_pediu(): void
    {
        $bia = TelegramUser::factory()->viewer()->create();
        $this->modelo($this->texto('Um.', ['input' => 10, 'output' => 1]), $this->texto('Dois.', ['input' => 20, 'output' => 2]));

        $this->agente($this->ana->getKey())->prompt('oi');
        $this->agente($bia->getKey())->prompt('oi');

        $this->assertSame([(int) $this->ana->getKey(), (int) $bia->getKey()], LlmUsage::query()->orderBy('id')->pluck('telegram_user_id')->map(fn ($id): int => (int) $id)->all());
    }

    // ---------------------------------------------------------------------
    // falhas
    // ---------------------------------------------------------------------

    public function test_se_o_modelo_cai_depois_de_um_passo_pago_esse_gasto_fica_registrado(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->pedidoDeTool(['input' => 800, 'cache_read' => 12_000, 'output' => 60]))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        try {
            $this->agente($this->ana->getKey(), [$this->ferramenta()])->prompt('quanto a Beatriz deve?');
            $this->fail('a 2ª chamada devia ter falhado');
        } catch (\Throwable) {
            // esperado: a API ficou sobrecarregada
        }

        $linha = LlmUsage::query()->sole();
        $this->assertSame(800, $linha->input_tokens, 'a 1ª chamada foi cobrada pela Anthropic e entra no teto');
        $this->assertSame('0.000230', $linha->cost_usd);
    }

    public function test_falha_ao_gravar_o_uso_nao_derruba_a_resposta_e_e_reportada(): void
    {
        Exceptions::fake();
        $this->modelo($this->texto('Tudo certo.', ['input' => 100, 'output' => 10]));

        DB::listen(function ($consulta): void {
            if (str_contains($consulta->sql, 'llm_usage')) {
                throw new RuntimeException('a tabela de uso quebrou');
            }
        });

        $resposta = $this->agente($this->ana->getKey())->prompt('oi');

        $this->assertSame('Tudo certo.', $resposta->text, 'a linha de custo não pode matar a resposta ao usuário');
        Exceptions::assertReported(RuntimeException::class);
    }
}
