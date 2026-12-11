<?php

/*
|--------------------------------------------------------------------------
| Configuração do Financeiro
|--------------------------------------------------------------------------
|
| Tudo vem do .env (ver PROJETO.md, seção 12). O env() só pode ser chamado
| em arquivos de config: com `config:cache` o .env deixa de ser lido.
|
| O resto do código lê estes valores com config('financeiro.*').
|
*/

// "1, 2,abc,3" => [1, 2, 3] (ignora lixo; IDs do Telegram são inteiros positivos).
$ids = static fn (string $lista): array => array_values(array_unique(array_map(
    'intval',
    array_filter(array_map('trim', explode(',', $lista)), 'ctype_digit'),
)));

// "+55 (11) 99999-0000, 5511988887777" => ['5511999990000', '5511988887777'] (só dígitos).
$telefones = static fn (string $lista): array => array_values(array_unique(array_filter(
    array_map(static fn (string $t): string => preg_replace('/\D+/', '', $t) ?? '', explode(',', $lista)),
    static fn (string $t): bool => $t !== '',
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Telegram: acesso e papéis
    |--------------------------------------------------------------------------
    |
    | A autoridade é este .env (a tabela telegram_users é só registro).
    | Admin lê e escreve; os demais IDs da lista só leem. O middleware
    | AllowedUsers (F0-08) decide como combinar as duas listas.
    | O token do bot e o secret do webhook ficam na config do Nutgram (F0-07).
    |
    */

    'telegram' => [
        'allowed_ids' => $ids((string) env('TELEGRAM_ALLOWED_IDS', '')),
        'admin_ids' => $ids((string) env('TELEGRAM_ADMIN_IDS', '')),
        'allowed_phones' => $telefones((string) env('TELEGRAM_ALLOWED_PHONES', '')),
        'enable_meuid' => (bool) env('TELEGRAM_ENABLE_MEUID', true),
        // Comandos de teste do fluxo sem IA (/lancar, /receber; F2-08). Desligados por padrão: só em desenvolvimento.
        'enable_dev_commands' => (bool) env('TELEGRAM_ENABLE_DEV_COMMANDS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Camada de IA
    |--------------------------------------------------------------------------
    |
    | Valores em dinheiro ficam como string, para uso com bcmath (nunca float).
    |
    */

    'ai' => [
        'model' => env('FINANCEIRO_AI_MODEL', 'claude-haiku-5-5'),
        'daily_budget_usd' => (string) env('FINANCEIRO_LLM_DAILY_BUDGET_USD', '1.00'),
        'max_steps' => (int) env('FINANCEIRO_AGENT_MAX_STEPS', 6),
        // Teto de tokens de cada resposta do modelo (o padrão do SDK é 64.000). Conta também as
        // chamadas de tool: um lote grande de lançamentos vai nos argumentos da tool.
        'max_tokens' => (int) env('FINANCEIRO_AGENT_MAX_TOKENS', 2048),
        // Espera máxima (segundos) de cada chamada HTTP à API; uma mensagem pode fazer até `max_steps` chamadas.
        'timeout' => (int) env('FINANCEIRO_AGENT_TIMEOUT', 60),
        // Trava por chat (AgentHandler): uma mensagem por vez em cada conversa. `lock_seconds` é quanto a trava dura
        // se o processo morrer sem soltá-la; `lock_wait_seconds`, quanto a mensagem seguinte espera antes de desistir.
        'lock_seconds' => (int) env('FINANCEIRO_AGENT_LOCK_SECONDS', 180),
        'lock_wait_seconds' => (int) env('FINANCEIRO_AGENT_LOCK_WAIT_SECONDS', 20),
        // Memória da conversa (F3-07): quantos turnos (frase da pessoa + resposta) voltam ao modelo e até quando (minutos);
        // o que é mais velho não entra, porque "hoje" e "essa" já não apontam para o que foi dito. 0 turnos desliga.
        'history_turns' => (int) env('FINANCEIRO_AGENT_HISTORY_TURNS', 10),
        'history_minutes' => (int) env('FINANCEIRO_AGENT_HISTORY_MINUTES', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Importação do legado
    |--------------------------------------------------------------------------
    |
    | Pasta do relatório de suspeitos do legacy:import. O relatório leva dados
    | REAIS (nomes, valores, descrições): fica em storage/backups, ignorada pelo
    | git. Nunca aponte para uma pasta versionada.
    |
    */

    'legacy' => [
        'report_dir' => storage_path('backups'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Regras de negócio e limites (PROJETO.md, seções 4.2 e 7.1)
    |--------------------------------------------------------------------------
    */

    'rules' => [
        // Quanto tempo uma proposta espera o clique em ✅ antes de expirar.
        'pending_ttl_minutes' => (int) env('FINANCEIRO_PENDING_TTL_MINUTES', 30),

        // Alertas (o usuário decide):
        'max_future_days' => (int) env('FINANCEIRO_MAX_FUTURE_DAYS', 7),
        'high_value' => (string) env('FINANCEIRO_HIGH_VALUE', '50000'),
        'warn_installments' => 60,
        'warn_months_ahead' => 60,
        'duplicate_window_minutes' => 10,

        // Erros (bloqueiam a proposta):
        'min_value' => '0.01',
        'max_installments' => 1000,
    ],

];
