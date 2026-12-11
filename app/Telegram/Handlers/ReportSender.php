<?php

namespace App\Telegram\Handlers;

use App\Ai\Tools\Support\ReportRequest;
use App\Domain\Services\ReportFiles;
use App\Telegram\Support\TelegramCall;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatAction;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use Throwable;

/**
 * Gera o arquivo de um relatório pedido pelo agente ({@see ReportRequest}) e o manda ao chat com `sendDocument`
 * (PROJETO.md, F4-02). É o par do {@see PreviewSender} para arquivos: o conteúdo vem do PHP, a partir dos dados que a
 * tool leu, nunca do texto do modelo.
 *
 * **Nunca lança**: o relatório é uma resposta, não uma decisão já gravada, então uma falha vira uma frase para o
 * usuário (devolvida por {@see self::send()}) e o `nutgram:run` segue. O PDF é montado em memória e leva ~2 s no teto
 * de linhas (F4-01): o "enviando arquivo…" sai antes.
 */
final class ReportSender
{
    public const FAILED_TO_BUILD = 'Não consegui gerar o relatório agora. Tente de novo em instantes.';

    public const FAILED_TO_SEND = 'Não consegui enviar o arquivo do relatório. Tente de novo em instantes.';

    public function __construct(
        private readonly ReportFiles $files,
    ) {}

    /** @return string|null a frase a dizer ao usuário se algo falhou; `null` se o arquivo chegou ao Telegram */
    public function send(Nutgram $bot, int $chatId, ReportRequest $request): ?string
    {
        TelegramCall::attempt('sendChatAction', fn () => $bot->sendChatAction(ChatAction::UPLOAD_DOCUMENT));

        try {
            $document = $this->files->make($request->report, $request->format);
        } catch (Throwable $e) {
            report($e);

            return self::FAILED_TO_BUILD;
        }

        $stream = fopen('php://temp', 'r+b');

        if ($stream === false) {
            return self::FAILED_TO_BUILD;
        }

        // Sem `fclose`: o `InputFile` embrulha o stream e o fecha sozinho quando sai de escopo. Fechar aqui invalidaria o
        // corpo da requisição, que o cliente HTTP (e o bot falso dos testes) ainda lê depois do envio.
        try {
            fwrite($stream, $document->contents);
            rewind($stream);

            $bot->sendDocument(
                document: InputFile::make($stream, $document->filename),
                chat_id: $chatId,
                caption: $document->caption,
            );

            return null;
        } catch (Throwable $e) {
            // Só a descrição do Telegram (sem dado do usuário). Erro de rede traz a URL da API, que leva o token do bot:
            // para esses, só a classe.
            Log::warning('telegram.chamada_falhou', [
                'metodo' => 'sendDocument',
                'erro' => $e instanceof TelegramException ? $e->getMessage() : $e::class,
            ]);

            return self::FAILED_TO_SEND;
        }
    }
}
