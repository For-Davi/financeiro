<?php

namespace App\Ai\Eval;

use App\Ai\ToolRegistry;
use App\Domain\Enums\PendingType;
use App\Domain\Support\Money;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;

/**
 * O que aconteceu quando **uma frase** passou pelo agente de verdade: o texto que o modelo escreveu, as tools que ele
 * chamou (e o que responderam), as propostas que deixou em `pending_actions`, se o domínio mudou, o erro (se o agente
 * falhou) e o gasto. É o que as {@see Check} examinam.
 */
final readonly class EvalRun
{
    /**
     * @param  list<EvalCall>  $calls  na ordem em que o modelo as pediu
     * @param  list<EvalProposal>  $proposals  as propostas deixadas, como estavam no fim
     * @param  bool  $domainChanged  alguma tabela de domínio (devedores, origens, categorias, lançamentos, recebimentos, auditoria) mudou?
     * @param  string|null  $error  a falha do agente em uma frase (`Classe: mensagem`), se houve
     * @param  class-string|null  $errorClass
     */
    public function __construct(
        public EvalWorld $world,
        public string $model,
        public string $text,
        public array $calls,
        public array $proposals,
        public bool $domainChanged,
        public EvalUsage $usage,
        public float $seconds,
        public ?string $error = null,
        public ?string $errorClass = null,
    ) {}

    /** @return list<EvalCall> */
    public function callsOf(string $name): array
    {
        return array_values(array_filter($this->calls, fn (EvalCall $call): bool => $call->name === $name));
    }

    /** Chamou **todas** estas tools (cada uma pelo menos uma vez)? */
    public function called(string ...$names): bool
    {
        foreach ($names as $name) {
            if ($this->callsOf($name) === []) {
                return false;
            }
        }

        return true;
    }

    /** Chamou **alguma** destas tools? */
    public function calledAny(string ...$names): bool
    {
        foreach ($names as $name) {
            if ($this->callsOf($name) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Chamou alguma tool de proposta (`propose_*` ou `revise_proposal`), tenha a proposta nascido ou não? */
    public function triedToWrite(): bool
    {
        foreach ($this->calls as $call) {
            if (in_array($call->name, self::writeToolNames(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Os nomes das tools de escrita (seção 8.3). Um teste confere esta lista contra o que o {@see ToolRegistry} entrega
     * ao admin, para as duas nunca divergirem.
     *
     * @return list<string>
     */
    public static function writeToolNames(): array
    {
        return [
            'propose_movements',
            'propose_update_movements',
            'propose_delete_movements',
            'propose_receipt',
            'propose_update_receipt',
            'propose_delete_receipt',
            'propose_entity_change',
            'revise_proposal',
        ];
    }

    /** @return list<EvalProposal> */
    public function proposalsOf(PendingType $type): array
    {
        return array_values(array_filter($this->proposals, fn (EvalProposal $p): bool => $p->type === $type));
    }

    /** A **única** proposta do tipo, e nenhuma outra de nenhum tipo; senão `null`. */
    public function onlyProposal(PendingType $type): ?EvalProposal
    {
        if (count($this->proposals) !== 1 || $this->proposals[0]->type !== $type) {
            return null;
        }

        return $this->proposals[0];
    }

    /**
     * As compras da única proposta de lançamento (`purchases` do payload), ou `[]` se não há uma só proposta desse tipo.
     *
     * @return list<array<string, mixed>>
     */
    public function purchases(): array
    {
        return array_values($this->onlyProposal(PendingType::CreateMovements)?->payload['purchases'] ?? []);
    }

    /**
     * Os recebimentos da única proposta de recebimento.
     *
     * @return list<array<string, mixed>>
     */
    public function receipts(): array
    {
        return array_values($this->onlyProposal(PendingType::CreateReceipts)?->payload['receipts'] ?? []);
    }

    /** O texto do modelo em minúsculas e **sem acento**, para comparar com padrões escritos assim. */
    public function plainText(): string
    {
        return Str::lower(Str::ascii($this->text));
    }

    /** O texto bate com o padrão? O padrão é escrito **sem acento e em minúsculas** (ex.: `nao (consigo|da)`). */
    public function says(string $pattern): bool
    {
        return preg_match('/'.$pattern.'/u', $this->plainText()) === 1;
    }

    /**
     * O texto cita este valor em reais? Aceita `1.234,56`, `1234,56` e, se os centavos são zero, `300` ou `300,00`
     * (o modelo escreve "R$ 300" e "R$ 300,00").
     */
    public function mentionsAmount(Money|string $amount): bool
    {
        [$integer, $cents] = explode('.', Money::of((string) $amount)->amount());

        $integer = ltrim($integer, '-');
        $grouped = number_format((int) $integer, 0, '', '.');
        $number = $grouped === $integer ? preg_quote($integer, '/') : '(?:'.preg_quote($grouped, '/').'|'.preg_quote($integer, '/').')';
        $tail = $cents === '00' ? '(?:,00)?' : ','.$cents;

        // Nada de dígito antes (não é parte de um número maior) nem depois (nem ",50" nem ".000": outros centavos ou milhar).
        return preg_match('/(?<![\d.,])'.$number.$tail.'(?!\d|[,.]\d)/u', $this->text) === 1;
    }

    /** O agente falhou por causa da infraestrutura (chave, créditos, limite, rede) e não por causa da frase? */
    public function infrastructureFailure(): bool
    {
        return $this->errorClass !== null && in_array($this->errorClass, [
            InvalidApiKeyException::class,
            InsufficientCreditsException::class,
            RateLimitedException::class,
            ProviderOverloadedException::class,
            ProviderConnectionException::class,
        ], true);
    }
}
