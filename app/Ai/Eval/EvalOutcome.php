<?php

namespace App\Ai\Eval;

/**
 * Uma frase **avaliada**: a execução ({@see EvalRun}) mais o resultado de cada verificação.
 *
 * Três verificações valem para **todo** caso, sem ninguém pedir: o domínio não mudou (a IA só propõe: princípio da
 * seção 1), a API respondeu (falha de chave, créditos, limite ou rede nunca conta como acerto) e o agente terminou sem
 * erro (a menos que o caso aceite o erro de uma tool que ele não tem).
 */
final readonly class EvalOutcome
{
    /** @param  list<array{kind: string, label: string, reason: string|null}>  $results */
    public function __construct(
        public EvalCase $case,
        public EvalRun $run,
        public array $results,
    ) {}

    public static function score(EvalCase $case, EvalRun $run): self
    {
        $checks = [
            new Check(Check::TOOL, 'não mudou nada no domínio (a IA só propõe)', fn (EvalRun $r): bool => ! $r->domainChanged),
            // Chave, créditos, limite ou rede fora do ar não é "o agente acertou": nenhum caso passa sem a API ter respondido.
            new Check(Check::TOOL, 'a API respondeu (sem falha de chave, créditos, limite ou rede)', fn (EvalRun $r): bool => ! $r->infrastructureFailure()),
        ];

        if (! $case->allowsAgentError) {
            $checks[] = Expect::noError();
        }

        $results = [];

        foreach ([...$checks, ...$case->checks] as $check) {
            $results[] = ['kind' => $check->kind, 'label' => $check->label, 'reason' => $check->failure($run)];
        }

        return new self($case, $run, $results);
    }

    /** Todas as verificações passaram. */
    public function passed(): bool
    {
        return $this->failures() === [];
    }

    /** @return list<array{kind: string, label: string, reason: string|null}> */
    public function failures(): array
    {
        return array_values(array_filter($this->results, fn (array $r): bool => $r['reason'] !== null));
    }

    /** As verificações deste tipo passaram? `null` se o caso não tem nenhuma deste tipo. */
    public function kindPassed(string $kind): ?bool
    {
        $mine = array_filter($this->results, fn (array $r): bool => $r['kind'] === $kind);

        if ($mine === []) {
            return null;
        }

        return array_filter($mine, fn (array $r): bool => $r['reason'] !== null) === [];
    }
}
