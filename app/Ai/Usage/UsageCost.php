<?php

namespace App\Ai\Usage;

/**
 * O custo estimado de uma chamada à API, em US$ (PROJETO.md, F3-08). Tarifas em `financeiro.ai.pricing`, por modelo,
 * em US$ por milhão de tokens. A conta é **toda em bcmath** (nunca float) e o resultado tem 6 casas, como a coluna
 * `llm_usage.cost_usd`; uma chamada do Haiku custa frações de centavo, então o arredondamento é por chamada, meio para cima.
 *
 * Quatro faixas, cada uma com a sua tarifa: entrada sem cache, leitura de cache, escrita de cache e saída. São as colunas
 * de `llm_usage`, que não se sobrepõem. É uma **estimativa**: confira com o painel da Anthropic (seção 14, item 6).
 */
final class UsageCost
{
    /** O nome da linha de tarifa usada para modelo fora da lista. */
    public const FALLBACK = 'default';

    /** @return string o custo em US$ com 6 casas, por exemplo "0.000299" */
    public static function of(string $model, int $input, int $cacheRead, int $cacheWrite, int $output): string
    {
        $rates = self::ratesFor($model);

        $dollarsTimesMillions = '0';

        foreach ([['input', $input], ['cache_read', $cacheRead], ['cache_write', $cacheWrite], ['output', $output]] as [$band, $tokens]) {
            $dollarsTimesMillions = bcadd($dollarsTimesMillions, bcmul((string) max(0, $tokens), $rates[$band], 9), 9);
        }

        // Meio centavo de milionésimo para cima: o `bcadd` corta em 6 casas, então isto arredonda.
        return bcadd(bcdiv($dollarsTimesMillions, '1000000', 12), '0.0000005', 6);
    }

    /**
     * A tarifa do modelo: nome exato, senão o prefixo mais longo que combina (o id pode vir com data no fim), senão a
     * tarifa conservadora de {@see self::FALLBACK}.
     *
     * @return array{input: string, output: string, cache_read: string, cache_write: string}
     */
    public static function ratesFor(string $model): array
    {
        /** @var array<string, array<string, string>> $table */
        $table = (array) config('financeiro.ai.pricing', []);

        $rates = $table[self::matchFor($model) ?? self::FALLBACK] ?? $table[self::FALLBACK] ?? [];

        return [
            'input' => (string) ($rates['input'] ?? '0'),
            'output' => (string) ($rates['output'] ?? '0'),
            'cache_read' => (string) ($rates['cache_read'] ?? '0'),
            'cache_write' => (string) ($rates['cache_write'] ?? '0'),
        ];
    }

    /** O modelo tem tarifa própria na tabela? Falso = o custo dele é estimado pela tarifa conservadora (a mais alta). */
    public static function hasRatesFor(string $model): bool
    {
        return self::matchFor($model) !== null;
    }

    /** O nome da linha de tarifa que vale para o modelo (o exato, ou o prefixo mais longo), ou `null` se nenhuma. */
    private static function matchFor(string $model): ?string
    {
        $match = null;

        foreach (array_keys((array) config('financeiro.ai.pricing', [])) as $name) {
            $name = (string) $name;

            if ($name === self::FALLBACK || ! str_starts_with($model, $name)) {
                continue;
            }

            if ($match === null || strlen($name) > strlen($match)) {
                $match = $name;
            }
        }

        return $match;
    }
}
