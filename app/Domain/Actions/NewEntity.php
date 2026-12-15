<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Support\NameNormalizer;

/**
 * Uma entidade a criar (PROJETO.md, seção 7, regra 5: "nome inexistente → oferece criar na mesma
 * confirmação"): devedor, origem ou categoria. É também o estado desejado que a {@see UpdateEntity}
 * grava numa entidade que já existe (F6-06). Use a fábrica do tipo:
 *
 *     NewEntity::member('Beatriz', ['Bia'])
 *     NewEntity::origin('Nubank', OriginKind::Card, payday: 10, memberId: 3)
 *     NewEntity::category('Mercado')
 *
 * Só carrega e **limpa** os dados (espaços das pontas e repetidos viram um só; apelido em branco
 * some; apelido repetido, ou igual ao nome, também). Quem confere tamanho, vencimento, titular e
 * nome já em uso é a {@see CreateEntity}.
 */
final readonly class NewEntity
{
    /** @var list<string> só devedor tem apelidos */
    public array $aliases;

    /**
     * @param  list<string>  $aliases
     */
    private function __construct(
        public EntityKind $kind,
        public string $name,
        array $aliases = [],
        public OriginKind $originKind = OriginKind::Other,
        public ?int $payday = null,
        public ?int $memberId = null,
    ) {
        $this->aliases = self::cleanAliases($name, $aliases);
    }

    /** @param  list<string>  $aliases outros nomes pelos quais o devedor é citado ("Bia" para "Beatriz") */
    public static function member(string $name, array $aliases = []): self
    {
        return new self(EntityKind::Member, EntityNameGuard::clean($name), $aliases);
    }

    /**
     * @param  OriginKind  $kind  sem informar, `Other` (como as origens importadas do legado)
     * @param  int|null  $payday  dia do mês (1–31) do vencimento; lote e banco podem não ter
     * @param  int|null  $memberId  titular do cartão/conta
     */
    public static function origin(string $name, OriginKind $kind = OriginKind::Other, ?int $payday = null, ?int $memberId = null): self
    {
        return new self(EntityKind::Origin, EntityNameGuard::clean($name), [], $kind, $payday, $memberId);
    }

    public static function category(string $name): self
    {
        return new self(EntityKind::Category, EntityNameGuard::clean($name));
    }

    /**
     * @param  list<string>  $aliases
     * @return list<string>
     */
    private static function cleanAliases(string $name, array $aliases): array
    {
        $seen = [NameNormalizer::normalize($name) => true];
        $clean = [];

        foreach ($aliases as $alias) {
            $alias = EntityNameGuard::clean($alias);

            if ($alias === '') {
                continue;
            }

            // Sem letras nem números (ex.: "!!"): a forma normalizada é vazia e não serve para
            // comparar; o alias segue adiante e a CreateEntity recusa.
            $key = NameNormalizer::normalize($alias);

            if ($key !== '' && isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $clean[] = $alias;
        }

        return $clean;
    }
}
