<?php

namespace App\Domain\Services;

use App\Domain\Enums\EntityKind;
use App\Domain\Support\NameNormalizer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Nome digitado → entidade (seção 4.3 e seção 7, regra 5). Devolve um {@see NameResolution}:
 *
 *  - `exact`: uma só entidade tem exatamente esse nome (ou apelido), ignorando acento, caixa e
 *    pontuação. É o único caso em que o fluxo segue sem perguntar.
 *  - `candidates`: duas ou mais têm exatamente esse nome (nome ambíguo) **ou** nenhuma tem, mas há
 *    parecidas. Em ambos o usuário escolhe/confirma; aproximação **nunca** resolve sozinha.
 *  - `none`: nada parecido; o fluxo oferece criar.
 *
 * Como a aproximação é feita, em camadas (cada palavra digitada precisa casar com alguma palavra
 * do nome; vale a camada mais fraca entre as palavras):
 *
 *   100  texto igual ao nome/apelido (normalizado)
 *    90  mesmas palavras: "ana" em "Ana Paula"; fora de ordem; sem as partículas de/da/do/das/dos;
 *        ou iguais sem os espaços ("nu bank" × "Nubank")
 *    70  começo de palavra, com 3+ letras: "bea" em "Beatriz"
 *    60  erro de digitação (Levenshtein 1 em palavras de 4–6 letras, 2 em palavras de 7+):
 *        "beatris" em "Beatriz"
 *
 * Se o usuário escreveu **mais** palavras do que o nome cadastrado tem ("ana paula" × "Ana"), não
 * é candidato: seria chutar. Todas as comparações são em PHP, sobre a lista inteira da tabela
 * (dezenas de linhas, no uso pessoal deste sistema); se algum dia passar de alguns milhares,
 * reavaliar.
 *
 * Só lê. Entidades arquivadas ficam de fora, a menos que se peça `$includeArchived` (consultar o
 * histórico de quem já foi arquivado).
 */
final class NameResolver
{
    public const DEFAULT_LIMIT = 5;

    private const SCORE_EXACT = 100;

    private const SCORE_WORDS = 90;

    private const SCORE_PREFIX = 70;

    private const SCORE_TYPO = 60;

    /** Ignoradas ao comparar palavras: "João da Silva" ≈ "João Silva". */
    private const PARTICLES = ['de', 'da', 'do', 'das', 'dos'];

    /** @param  int  $limit  no máximo quantos candidatos devolver (mínimo 1) */
    public function resolve(
        EntityKind $kind,
        string $query,
        bool $includeArchived = false,
        int $limit = self::DEFAULT_LIMIT,
    ): NameResolution {
        $full = NameNormalizer::normalize($query);

        if ($full === '') {
            return NameResolution::ofNone();
        }

        $words = self::significantWords($full);
        $found = [];

        foreach ($this->load($kind, $includeArchived) as $entity) {
            $candidate = $this->candidateFor($kind, $entity, $full, $words);

            if ($candidate !== null) {
                $found[] = $candidate;
            }
        }

        // Mais parecido primeiro; empate pelo nome (já sem acento) e depois pelo id: ordem estável.
        usort($found, fn (NameCandidate $a, NameCandidate $b) => [$b->score, NameNormalizer::normalize($a->name), $a->id]
            <=> [$a->score, NameNormalizer::normalize($b->name), $b->id]);

        $limit = max(1, $limit);
        $exact = array_values(array_filter($found, fn (NameCandidate $c) => $c->score === self::SCORE_EXACT));

        if (count($exact) === 1) {
            return NameResolution::ofExact($exact[0]);
        }

        // Nome ambíguo: só as que batem exatamente; misturar aproximadas atrapalharia a escolha.
        if ($exact !== []) {
            return NameResolution::ofCandidates(array_slice($exact, 0, $limit));
        }

        return $found === []
            ? NameResolution::ofNone()
            : NameResolution::ofCandidates(array_slice($found, 0, $limit));
    }

    /** @return Collection<int, Model> */
    private function load(EntityKind $kind, bool $includeArchived): Collection
    {
        $query = $kind->modelClass()::query();

        if (! $includeArchived) {
            $query->active();
        }

        return $query->get($kind->hasAliases()
            ? ['id', 'name', 'aliases', 'archived_at']
            : ['id', 'name', 'archived_at']);
    }

    /** @param  list<string>  $words  palavras significativas do que foi digitado */
    private function candidateFor(EntityKind $kind, Model $entity, string $full, array $words): ?NameCandidate
    {
        $name = (string) $entity->name;
        $best = $this->score($name, $full, $words);
        $alias = null;

        if ($kind->hasAliases()) {
            foreach ((array) $entity->aliases as $text) {
                if (! is_string($text)) {
                    continue;
                }

                // Empate fica com o nome: o apelido só aparece quando foi ele que fez a diferença.
                $score = $this->score($text, $full, $words);

                if ($score > $best) {
                    [$best, $alias] = [$score, $text];
                }
            }
        }

        if ($best === 0) {
            return null;
        }

        return new NameCandidate(
            id: (int) $entity->id,
            name: $name,
            score: $best,
            alias: $alias,
            archived: $entity->archived_at !== null,
        );
    }

    /** Quão bem `$label` (nome ou apelido) casa com o que foi digitado; 0 = não casa. */
    private function score(string $label, string $full, array $words): int
    {
        $normalized = NameNormalizer::normalize($label);

        if ($normalized === '') {
            return 0;
        }

        if ($normalized === $full) {
            return self::SCORE_EXACT;
        }

        // "nu bank" × "Nubank", "mercadolivre" × "Mercado Livre"
        if (str_replace(' ', '', $normalized) === str_replace(' ', '', $full)) {
            return self::SCORE_WORDS;
        }

        $labelWords = self::significantWords($normalized);
        $weakest = self::SCORE_WORDS;

        foreach ($words as $word) {
            $best = 0;

            foreach ($labelWords as $labelWord) {
                $best = max($best, self::wordScore($word, $labelWord));
            }

            if ($best === 0) {
                return 0;
            }

            $weakest = min($weakest, $best);
        }

        return $weakest;
    }

    private static function wordScore(string $word, string $labelWord): int
    {
        if ($word === $labelWord) {
            return self::SCORE_WORDS;
        }

        if (strlen($word) >= 3 && str_starts_with($labelWord, $word)) {
            return self::SCORE_PREFIX;
        }

        $tolerance = match (true) {
            strlen($word) >= 7 => 2,
            strlen($word) >= 4 => 1,
            default => 0, // palavra curta: uma letra trocada já é outro nome (Ana × Ani)
        };

        return $tolerance > 0 && levenshtein($word, $labelWord) <= $tolerance ? self::SCORE_TYPO : 0;
    }

    /**
     * Palavras do texto normalizado sem as partículas; se só tinha partículas, mantém todas.
     *
     * @return list<string>
     */
    private static function significantWords(string $normalized): array
    {
        $words = explode(' ', $normalized);
        $significant = array_values(array_diff($words, self::PARTICLES));

        return $significant === [] ? $words : $significant;
    }
}
