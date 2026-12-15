<?php

namespace App\Domain\Reports;

/**
 * A folga que um relatório grande precisa: memória e tempo além do padrão do PHP (128 MB e 30 s). Só **aumenta**, nunca
 * diminui, e vale até o fim da requisição (ou do processo, no bot).
 */
final class ReportResources
{
    private function __construct() {}

    public static function reserve(): void
    {
        $wanted = (string) config('financeiro.reports.memory_limit');
        $current = (string) ini_get('memory_limit');

        if ($current !== '-1' && ini_parse_quantity($current) < ini_parse_quantity($wanted)) {
            ini_set('memory_limit', $wanted);
        }

        $seconds = (int) ini_get('max_execution_time');

        // Na linha de comando (o bot) não há limite de tempo (zero), e chamar set_time_limit CRIARIA um.
        if ($seconds > 0) {
            set_time_limit(max($seconds, (int) config('financeiro.reports.time_limit')));
        }
    }
}
