<?php

namespace Tests\Feature\Telegram\Concerns;

use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

/**
 * Apoio dos testes que olham o que o bot mandou ao Telegram (F2-07): o bot falso do Nutgram guarda o
 * histórico das chamadas, e aqui ele vira "método e dados de cada chamada, na ordem".
 */
trait InspectsTelegramCalls
{
    /** O bot do Nutgram no teste, que o pacote troca pelo falso (nada sai para o Telegram de verdade). */
    protected function bot(): FakeNutgram
    {
        return app(Nutgram::class);
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> método e dados de cada chamada ao Telegram, na ordem */
    protected function chamadas(FakeNutgram $bot): array
    {
        return array_values(array_map(function (array $item): array {
            $request = array_values($item)[0];

            return [$request->getUri()->getPath(), FakeNutgram::getActualData($request)];
        }, $bot->getRequestHistory()));
    }

    /** @return list<string> */
    protected function metodos(FakeNutgram $bot): array
    {
        return array_map(fn (array $chamada): string => $chamada[0], $this->chamadas($bot));
    }

    /** Os dados da `$n`-ésima chamada (a partir de 0) ao método. */
    protected function dadosDe(FakeNutgram $bot, string $metodo, int $n = 0): array
    {
        $achadas = array_values(array_filter($this->chamadas($bot), fn (array $chamada): bool => $chamada[0] === $metodo));

        $this->assertArrayHasKey($n, $achadas, "O método {$metodo} não foi chamado (chamados: ".implode(', ', $this->metodos($bot)).')');

        return $achadas[$n][1];
    }

    /** Um campo que o Telegram recebe como JSON, venha já decodificado (JSON) ou como texto (multipart). */
    protected function decodificar(mixed $valor): mixed
    {
        return is_string($valor) ? json_decode($valor, true, flags: JSON_THROW_ON_ERROR) : $valor;
    }
}
