<?php

/** @var Nutgram $bot */

use App\Telegram\Commands\AjudaCommand;
use App\Telegram\Commands\CustoCommand;
use App\Telegram\Commands\DesfazerCommand;
use App\Telegram\Commands\MeuIdCommand;
use App\Telegram\Commands\StartCommand;
use App\Telegram\Dev\DevCommandHandler;
use App\Telegram\Handlers\AgentHandler;
use App\Telegram\Handlers\ExceptionHandler;
use App\Telegram\Handlers\PendingActionHandler;
use App\Telegram\Keyboards\PendingButton;
use App\Telegram\Middleware\AllowedUsers;
use App\Telegram\Middleware\UserRateLimit;
use SergiX44\Nutgram\Nutgram;

/*
|--------------------------------------------------------------------------
| Handlers do bot (carregados pelo NutgramServiceProvider)
|--------------------------------------------------------------------------
*/

// Porteiro: roda antes de TODO handler (inclusive o fallback). Quem não está na
// allowlist não recebe resposta nenhuma. Ver App\Telegram\Middleware\AllowedUsers.
$bot->middleware(AllowedUsers::class);

// Limite de uso por pessoa (F4-06). Os middlewares globais rodam na ordem em que são registrados, então este vem DEPOIS do
// porteiro de propósito: estranho nunca chega aqui (nem gasta cache, nem recebe o aviso). Não troque por `$bot->throttle()`:
// o do Nutgram roda antes do porteiro. Ver App\Telegram\Middleware\UserRateLimit.
$bot->middleware(UserRateLimit::fromConfig());

// Tratador geral (F4-06): o que nenhum handler tratou vira log com código + uma frase amigável para quem passou pelo porteiro.
// Sem ele o Nutgram só escreve a exceção crua no STDERR e a pessoa fica sem resposta. Ver App\Telegram\Handlers\ExceptionHandler.
// (Este arquivo não tem namespace: não acrescente `use Throwable;` aqui, o PHP avisa e o Laravel o transforma em ErrorException.)
$bot->onException(fn (Nutgram $bot, Throwable $e) => app(ExceptionHandler::class)($bot, $e));

$bot->registerCommand(StartCommand::class);
$bot->registerCommand(AjudaCommand::class);

// /desfazer (F2-09): propõe reverter a última ação confirmada do usuário (preview + ✅/❌, como qualquer
// alteração). Faz parte do produto: fica fora da chave dos comandos de desenvolvimento.
$bot->registerCommand(DesfazerCommand::class);

// /custo (F4-03): o gasto com IA de hoje e do mês, o que falta do teto diário e os tokens que ainda cabem. Só lê
// `llm_usage` (nunca chama a IA, então segue funcionando com o teto estourado) e só o administrador vê.
$bot->registerCommand(CustoCommand::class);

// Desligue com TELEGRAM_ENABLE_MEUID=false quando todos os IDs estiverem no .env.
// Mesmo desligado aqui, o middleware também deixa de abrir a exceção para estranhos.
if (config('financeiro.telegram.enable_meuid')) {
    $bot->registerCommand(MeuIdCommand::class);
}

// Botões de uma proposta: `a:{uuid}:ok|no|ed|all` (PROJETO.md, 4.2). O clique nunca passa por IA:
// o handler só pergunta ao PendingActionService (autor, papel, prazo, idempotência) e edita a mensagem.
// Os parâmetros são opcionais na assinatura de propósito: o handler valida e sempre responde ao callback.
$bot->onCallbackQueryData(
    PendingButton::ROUTE,
    fn (Nutgram $bot, ?string $id = null, ?string $action = null) => app(PendingActionHandler::class)->handle($bot, $id, $action),
)
    ->where('id', PendingButton::UUID_PATTERN)
    ->whereIn('action', PendingButton::actions());

// Comandos de desenvolvimento (F2-08): exercitam o fluxo de proposta → preview → ✅/❌ sem IA. Só ligam
// com TELEGRAM_ENABLE_DEV_COMMANDS=true e são removíveis (apague este bloco, a pasta app/Telegram/Dev e a
// chave de config). O padrão `lancar{args}` casa `/lancar` sozinho e `/lancar` + espaço + argumentos,
// mas não `/lancarxyz`; os argumentos chegam como `?string` e o handler os interpreta.
if (config('financeiro.telegram.enable_dev_commands')) {
    $argumentos = '(?:\s.+)';

    $bot->onCommand(
        'lancar{args}',
        fn (Nutgram $bot, ?string $args = null) => app(DevCommandHandler::class)->lancar($bot, $args),
    )->where('args', $argumentos);

    $bot->onCommand(
        'receber{args}',
        fn (Nutgram $bot, ?string $args = null) => app(DevCommandHandler::class)->receber($bot, $args),
    )->where('args', $argumentos);

    $bot->onCommand(
        'editar{args}',
        fn (Nutgram $bot, ?string $args = null) => app(DevCommandHandler::class)->editar($bot, $args),
    )->where('args', $argumentos);

    $bot->onCommand(
        'apagar{args}',
        fn (Nutgram $bot, ?string $args = null) => app(DevCommandHandler::class)->apagar($bot, $args),
    )->where('args', $argumentos);
}

// Texto livre vai para o agente de IA (F3-06). Só quem passou pelo porteiro chega aqui; para os demais o
// middleware já fez o log. O AgentHandler também responde ao que não é texto (foto, voz) e a comando desconhecido,
// sem gastar chamada à IA.
$bot->fallback(function (Nutgram $bot) {
    // O fallback também recebe clique de botão que nenhuma rota reconheceu (botão antigo, dados que
    // o bot não conhece). Isso não é "mensagem livre": só responde ao callback, para o botão parar de girar.
    if ($bot->callbackQuery() !== null) {
        $bot->answerCallbackQuery();

        return;
    }

    app(AgentHandler::class)->handle($bot);
});
