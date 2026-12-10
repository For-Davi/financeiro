<?php

namespace App\Telegram\Dev;

use App\Domain\Enums\EntityKind;
use App\Domain\Services\NameCandidate;
use App\Domain\Services\NameResolver;
use App\Domain\Support\ParseException;

/**
 * Nome digitado → ID de devedor/origem, para os comandos de desenvolvimento. Segue a regra do projeto
 * (seção 7, regra 5): só um nome **igual** (ignorando acento e caixa) resolve; parecido ou ambíguo
 * nunca é escolhido sozinho. Aqui, sem botões de escolha ainda (chegam com o agente, Fase 3), o
 * usuário recebe a lista e digita o nome completo.
 */
final class DevEntityResolver
{
    public function __construct(private readonly NameResolver $names) {}

    /** @throws DevCommandException o nome não existe ou não é único */
    public function id(EntityKind $kind, string $text): int
    {
        $resolution = $this->names->resolve($kind, $text);
        $entity = $resolution->entity();

        if ($entity !== null) {
            return $entity->id;
        }

        $quoted = '"'.ParseException::excerpt($text).'"';

        if ($resolution->isNone()) {
            throw new DevCommandException(sprintf(
                'Não achei %s %s %s.',
                $kind->isFeminine() ? 'nenhuma' : 'nenhum',
                $kind->label(),
                $kind->isFeminine() ? "chamada {$quoted}" : "chamado {$quoted}",
            ));
        }

        $options = array_map(
            fn (NameCandidate $candidate): string => sprintf('%s (#%d)', $candidate->name, $candidate->id),
            $resolution->candidates,
        );

        throw new DevCommandException(sprintf(
            'Não sei qual %s você quis dizer com %s: %s. Digite o nome completo.',
            $kind->label(),
            $quoted,
            implode(', ', $options),
        ));
    }
}
