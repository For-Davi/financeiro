<?php

namespace Tests\Feature\Telegram;

use Tests\TestCase;

/**
 * F4-06: os padrões e as travas da configuração dos limites (`config/financeiro.php`). O arquivo é avaliado de novo com as
 * variáveis `FINANCEIRO_*` do limite **limpas**, para o teste não depender do `.env` de quem roda (o Carlos pode ter mudado
 * um valor lá) e para provar o que acontece com um valor absurdo.
 */
class LimitsConfigTest extends TestCase
{
    private const VARIAVEIS = [
        'FINANCEIRO_RATE_LIMIT_MESSAGES',
        'FINANCEIRO_RATE_LIMIT_BUTTONS',
        'FINANCEIRO_RATE_LIMIT_SECONDS',
        'FINANCEIRO_AGENT_MAX_INPUT_CHARS',
    ];

    /** @var array<string, array{0: bool, 1: mixed, 2: bool, 3: mixed}> o que havia em cada variável, para devolver no fim */
    private array $guardado = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARIAVEIS as $nome) {
            $this->guardado[$nome] = [array_key_exists($nome, $_ENV), $_ENV[$nome] ?? null, array_key_exists($nome, $_SERVER), $_SERVER[$nome] ?? null];
            unset($_ENV[$nome], $_SERVER[$nome]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->guardado as $nome => [$noEnv, $valorEnv, $noServer, $valorServer]) {
            unset($_ENV[$nome], $_SERVER[$nome]);

            if ($noEnv) {
                $_ENV[$nome] = $valorEnv;
            }

            if ($noServer) {
                $_SERVER[$nome] = $valorServer;
            }
        }

        parent::tearDown();
    }

    /** O `config/financeiro.php` avaliado agora, com o ambiente como está. */
    private function config(): array
    {
        return require config_path('financeiro.php');
    }

    public function test_os_padroes(): void
    {
        $config = $this->config();

        $this->assertSame(['messages' => 10, 'buttons' => 30, 'seconds' => 60], $config['telegram']['rate_limit']);
        $this->assertSame(1500, $config['ai']['max_input_chars']);
    }

    public function test_valor_negativo_vira_zero_que_desliga_e_janela_zero_vira_um_segundo(): void
    {
        $_ENV['FINANCEIRO_RATE_LIMIT_MESSAGES'] = $_SERVER['FINANCEIRO_RATE_LIMIT_MESSAGES'] = '-5';
        $_ENV['FINANCEIRO_RATE_LIMIT_BUTTONS'] = $_SERVER['FINANCEIRO_RATE_LIMIT_BUTTONS'] = '-1';
        $_ENV['FINANCEIRO_RATE_LIMIT_SECONDS'] = $_SERVER['FINANCEIRO_RATE_LIMIT_SECONDS'] = '0';
        $_ENV['FINANCEIRO_AGENT_MAX_INPUT_CHARS'] = $_SERVER['FINANCEIRO_AGENT_MAX_INPUT_CHARS'] = '-10';

        $config = $this->config();

        // Um limite negativo nunca pode bloquear todo mundo; uma janela de 0 s nunca pode dividir por nada nem durar para sempre.
        $this->assertSame(['messages' => 0, 'buttons' => 0, 'seconds' => 1], $config['telegram']['rate_limit']);
        $this->assertSame(0, $config['ai']['max_input_chars']);
    }

    public function test_valores_do_env_sao_lidos(): void
    {
        $_ENV['FINANCEIRO_RATE_LIMIT_MESSAGES'] = $_SERVER['FINANCEIRO_RATE_LIMIT_MESSAGES'] = '7';
        $_ENV['FINANCEIRO_RATE_LIMIT_BUTTONS'] = $_SERVER['FINANCEIRO_RATE_LIMIT_BUTTONS'] = '9';
        $_ENV['FINANCEIRO_RATE_LIMIT_SECONDS'] = $_SERVER['FINANCEIRO_RATE_LIMIT_SECONDS'] = '45';
        $_ENV['FINANCEIRO_AGENT_MAX_INPUT_CHARS'] = $_SERVER['FINANCEIRO_AGENT_MAX_INPUT_CHARS'] = '800';

        $config = $this->config();

        $this->assertSame(['messages' => 7, 'buttons' => 9, 'seconds' => 45], $config['telegram']['rate_limit']);
        $this->assertSame(800, $config['ai']['max_input_chars']);
    }
}
