<?php

namespace Tests\Feature\Panel\Concerns;

/**
 * Lê os erros que a tela receberia, como o `assertSessionHasErrors` do framework lê.
 *
 * Logo depois da requisição o valor de `errors` ainda está como array (não como ViewErrorBag); o `start()` recarrega a
 * sessão e o devolve como objeto. Ler `session('errors')` direto, antes de qualquer asserção da resposta, quebra.
 */
trait LeErrosDaSessao
{
    /** @return array<string, list<string>> */
    private function errosDaSessao(): array
    {
        $sessao = $this->app['session.store'];
        $sessao->start();

        return $sessao->get('errors')->getBag('default')->toArray();
    }
}
