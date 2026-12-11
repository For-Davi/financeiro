<?php

namespace App\Ai\Eval;

use Closure;
use Throwable;

/**
 * Uma verificação sobre o que a frase fez. O `label` diz **o que se esperava** (é o que o relatório mostra quando falha).
 *
 * Três tipos, que viram as três notas do relatório:
 *  - **tool**: escolheu a(s) tool(s) certa(s) e criou (ou não) a proposta certa;
 *  - **params**: os parâmetros estão certos (valor, competência, devedor… conferidos no que **ficou gravado na proposta**, já
 *    resolvido pelo PHP, e não no texto que o modelo mandou);
 *  - **answer**: o texto de resposta está certo (pergunta o que falta, cita o número que veio da tool, não diz que salvou).
 */
final readonly class Check
{
    public const TOOL = 'tool';

    public const PARAMS = 'params';

    public const ANSWER = 'answer';

    /** @param  Closure(EvalRun): bool  $test */
    public function __construct(
        public string $kind,
        public string $label,
        private Closure $test,
    ) {}

    /** `null` se passou; senão o que se esperava (e, se a verificação em si quebrou, por quê). */
    public function failure(EvalRun $run): ?string
    {
        try {
            return ($this->test)($run) ? null : $this->label;
        } catch (Throwable $e) {
            return $this->label.' (a verificação não conseguiu rodar: '.$e->getMessage().')';
        }
    }
}
