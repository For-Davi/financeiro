<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Services\NameCandidate;
use App\Domain\Services\NameResolver;
use App\Domain\Support\NameNormalizer;

/**
 * Regras de nome das entidades (devedor, origem, categoria) e dos apelidos de devedor:
 *
 *  - tem letras ou números e cabe em {@see self::MAX_LENGTH} caracteres (o tamanho da coluna);
 *  - **não repete** o nome (ou apelido) de outra entidade **ativa** do mesmo tipo, ignorando acento,
 *    caixa e pontuação. O banco não tem unicidade (o legado repete nomes), mas um nome repetido
 *    deixa o {@see NameResolver} sem saber quem o usuário quis dizer (`candidates` em vez de
 *    `exact`) e obriga o bot a perguntar sempre. Nome só **parecido** ("Nu Bank" × "Nubank") não
 *    bloqueia: o resolvedor já pede confirmação nesses casos.
 *
 * Arquivadas ficam de fora da comparação (não aparecem na resolução); por isso desarquivar também
 * confere o nome.
 */
final class EntityNameGuard
{
    public const MAX_LENGTH = 120;

    public function __construct(private readonly NameResolver $resolver) {}

    /** Espaços das pontas somem e qualquer sequência de espaços (inclusive o não separável) vira um. */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  string  $text  já passado por {@see self::clean()}
     * @param  string  $what  `nome` ou `apelido`, para a mensagem
     *
     * @throws ActionException
     */
    public function assertValid(string $text, string $what = 'nome'): void
    {
        if ($text === '') {
            throw new ActionException("Informe o {$what}.");
        }

        if (NameNormalizer::normalize($text) === '') {
            throw new ActionException("O {$what} «{$text}» precisa ter letras ou números.");
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            throw new ActionException(sprintf('O %s pode ter no máximo %d caracteres.', $what, self::MAX_LENGTH));
        }
    }

    /**
     * A **outra** entidade ativa do tipo que já tem esse nome ou apelido (igual, ignorando acento,
     * caixa e pontuação), ou `null` se está livre. Com mais de uma, a primeira na ordem do resolvedor.
     * `alias` do candidato só vem preenchido quando foi o apelido que casou.
     *
     * @param  int|null  $exceptId  a própria entidade, ao renomear ou desarquivar
     */
    public function findConflict(EntityKind $kind, string $text, ?int $exceptId = null): ?NameCandidate
    {
        $resolution = $this->resolver->resolve($kind, $text, includeArchived: false, limit: PHP_INT_MAX);

        foreach ($resolution->candidates as $candidate) {
            if ($candidate->score === 100 && $candidate->id !== $exceptId) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Garante que nenhuma **outra** entidade ativa do tipo tem esse nome ou apelido.
     *
     * @throws ActionException
     */
    public function assertFree(EntityKind $kind, string $text, ?int $exceptId = null): void
    {
        $conflict = $this->findConflict($kind, $text, $exceptId);

        if ($conflict !== null) {
            throw new ActionException(sprintf(
                '«%s» não pode ser usado: já existe %s «%s» com %s.',
                $text,
                $kind->label(),
                $conflict->name,
                $conflict->alias === null ? 'esse nome' : 'esse apelido',
            ));
        }
    }
}
