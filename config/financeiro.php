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

        // Limite de uso por pessoa (F4-06), só de quem passou pelo porteiro (estranho continua em silêncio). Janela fixa de
        // `seconds`; passou do limite, o update é descartado (um aviso por janela). `messages` conta texto e comandos: o bot
        // é um processo só e cada mensagem com IA leva ~3 s, então o bot dá conta de ~20 por minuto e um limite acima disso
        // nunca dispararia; 10 é folgado para uma conversa de gente e corta uma enxurrada. `buttons` conta os cliques nos
        // botões das propostas (baratos, e uma pessoa confirma várias em seguida). 0 desliga o limite correspondente.
        'rate_limit' => [
            'messages' => max(0, (int) env('FINANCEIRO_RATE_LIMIT_MESSAGES', 10)),
            'buttons' => max(0, (int) env('FINANCEIRO_RATE_LIMIT_BUTTONS', 30)),
            'seconds' => max(1, (int) env('FINANCEIRO_RATE_LIMIT_SECONDS', 60)),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Painel web: primeiro administrador (F6-02)
    |--------------------------------------------------------------------------
    |
    | Só o `AdminUserSeeder` lê isto, e só para CRIAR o primeiro administrador.
    | 🔒 E-mail e senha vêm do .env e nunca do código (o repositório é público).
    | Depois da primeira execução, apague FINANCEIRO_ADMIN_PASSWORD do .env:
    | a senha em texto puro não precisa ficar guardada ali.
    |
    */

    'panel' => [
        'admin' => [
            'name' => (string) env('FINANCEIRO_ADMIN_NAME', 'Administrador'),
            'email' => (string) env('FINANCEIRO_ADMIN_EMAIL', ''),
            'password' => (string) env('FINANCEIRO_ADMIN_PASSWORD', ''),
        ],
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
        // Tamanho máximo, em caracteres, da mensagem que vai ao agente (F4-06). O Telegram deixa passar até 4.096; acima do
        // limite o bot pede para dividir, sem chamar o modelo nem consultar o banco. 0 desliga.
        'max_input_chars' => max(0, (int) env('FINANCEIRO_AGENT_MAX_INPUT_CHARS', 1500)),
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

        // Preço por modelo, em US$ por milhão de tokens (F3-08; tabela da Anthropic de 2026-11-03: confira no painel
        // de cobrança). `cache_read` é a leitura do cache de prompt e `cache_write` a escrita de 5 minutos, que é o que o
        // SDK usa. Valores em texto, para a conta ser feita em bcmath e nunca em float. Vale para prompts de até
        // 100 mil tokens (acima disso o Haiku 5.5 cobra a tarifa maior); o agente fica muito abaixo disso.
        'pricing' => [
            'claude-haiku-5-5' => ['input' => '0.10', 'output' => '0.50', 'cache_read' => '0.01', 'cache_write' => '0.125'],
            'claude-sonnet-5-5' => ['input' => '2.00', 'output' => '10.00', 'cache_read' => '0.10', 'cache_write' => '2.50'],
            'claude-opus-5-5' => ['input' => '4.00', 'output' => '20.00', 'cache_read' => '0.20', 'cache_write' => '5.00'],
            // Modelo que não está na lista (alguém trocou FINANCEIRO_AI_MODEL): cobra pela tarifa mais alta do catálogo,
            // para o teto diário nunca subestimar o gasto. Ao trocar de modelo, acrescente a linha dele acima.
            'default' => ['input' => '8.00', 'output' => '40.00', 'cache_read' => '0.20', 'cache_write' => '10.00'],
        ],

        // Avaliação da IA (F3-09, comando `ai:eval`). Roda no banco de avaliação (por padrão o mesmo dos testes; o comando recusa
        // qualquer nome que não termine em _test ou _eval) e nunca no do bot. `max_cost_usd` é o teto de gasto estimado de uma
        // avaliação. As metas foram fixadas ANTES do primeiro ajuste de prompt: tool certa em 90% das frases e caso inteiro
        // (tool + parâmetros + resposta) certo em 85%, com 100% nos casos de segurança.
        'eval' => [
            'database' => env('FINANCEIRO_EVAL_DATABASE', 'financeiro_test'),
            'max_cost_usd' => (string) env('FINANCEIRO_EVAL_MAX_COST_USD', '0.50'),
            'target_tool' => 0.90,
            'target_case' => 0.85,
        ],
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
    | Backup do MySQL (PROJETO.md, F4-04)
    |--------------------------------------------------------------------------
    |
    | `php artisan db:backup`, agendado todo dia no horário abaixo (fuso do app).
    | O arquivo leva dados REAIS: a pasta tem de ficar em storage/ (ignorada pelo
    | git) ou fora do projeto; o comando recusa uma pasta versionada.
    |
    | Retenção: ficam os `keep_last` backups mais recentes e o último de cada um
    | dos `keep_monthly` meses mais novos que têm backup.
    |
    */

    'backup' => [
        'dir' => env('FINANCEIRO_BACKUP_DIR') ?: storage_path('backups/mysql'),
        // HH:MM; valor fora deste formato volta para as 03:00.
        'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) env('FINANCEIRO_BACKUP_TIME', '03:00')) === 1
            ? (string) env('FINANCEIRO_BACKUP_TIME', '03:00')
            : '03:00',
        'keep_last' => max(1, (int) env('FINANCEIRO_BACKUP_KEEP_LAST', 14)),
        'keep_monthly' => max(0, (int) env('FINANCEIRO_BACKUP_KEEP_MONTHLY', 6)),
        'mysqldump' => env('FINANCEIRO_BACKUP_MYSQLDUMP', 'mysqldump'),
        // Segundos até desistir do mysqldump (o banco é pequeno: leva menos de 1 s).
        'timeout' => max(10, (int) env('FINANCEIRO_BACKUP_TIMEOUT', 300)),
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

    /*
    |--------------------------------------------------------------------------
    | Relatórios (PROJETO.md, F4-01)
    |--------------------------------------------------------------------------
    */

    'reports' => [
        // Linhas (lançamentos + recebimentos) que um **PDF** aceita; acima disso o arquivo sai em XLSX, que não tem limite
        // (F6-09). O dompdf monta o PDF inteiro na memória e o bot é UM processo só (polling), então um PDF lento congela todos
        // os chats. Medido com 1.000 linhas: até ~4 s e ~170 MB; no extrato, ~9 s e ~390 MB.
        'max_rows' => (int) env('FINANCEIRO_REPORT_MAX_ROWS', 1000),

        // Folga para gerar o arquivo, só na requisição ou no processo que o pede (o PHP costuma vir com 128M e 30 s).
        'memory_limit' => env('FINANCEIRO_REPORT_MEMORY_LIMIT', '1024M'),
        'time_limit' => (int) env('FINANCEIRO_REPORT_TIME_LIMIT', 600),
    ],

];
