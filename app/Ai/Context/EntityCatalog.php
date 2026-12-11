<?php

namespace App\Ai\Context;

use App\Domain\Enums\EntityKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;

/**
 * Catálogo compacto dos cadastros ativos (devedores, origens e categorias) que vai no prompt de
 * sistema: `id: nome`, para o modelo escrever os nomes como estão cadastrados (PROJETO.md, 8.1).
 *
 * Duas decisões que mexem no **cache de prompt**: a ordem é sempre a mesma (nome, depois id), para
 * que o mesmo conjunto de cadastros gere exatamente o mesmo texto; e nada que mude a cada mensagem
 * (hora, pendências) entra aqui. Arquivados ficam de fora: quem precisar deles usa `find_entities`.
 *
 * Os nomes vêm do usuário, então qualquer quebra de linha é trocada por espaço: um nome não vira
 * título nem instrução dentro do prompt.
 */
final readonly class EntityCatalog
{
    /** Por tipo. Passando disso o catálogo corta e avisa; o resto o modelo acha com `find_entities`. */
    public const LIMIT_PER_KIND = 200;

    /**
     * @param  list<array{id: int, name: string, aliases: list<string>}>  $members
     * @param  list<array{id: int, name: string, kind: string, payday: int|null, owner: string|null}>  $origins
     * @param  list<array{id: int, name: string}>  $categories
     * @param  array<string, bool>  $truncated  por `EntityKind::value`: `true` se havia mais do que o limite
     */
    public function __construct(
        public array $members,
        public array $origins,
        public array $categories,
        public array $truncated = [],
    ) {}

    public static function load(): self
    {
        $members = Member::query()->active()->orderBy('name')->orderBy('id')
            ->limit(self::LIMIT_PER_KIND + 1)->get(['id', 'name', 'aliases']);

        $origins = Origin::query()->active()->with('member:id,name')->orderBy('name')->orderBy('id')
            ->limit(self::LIMIT_PER_KIND + 1)->get(['id', 'name', 'kind', 'payday', 'member_id']);

        $categories = Category::query()->active()->orderBy('name')->orderBy('id')
            ->limit(self::LIMIT_PER_KIND + 1)->get(['id', 'name']);

        return new self(
            members: $members->take(self::LIMIT_PER_KIND)->map(fn (Member $member): array => [
                'id' => $member->id,
                'name' => self::oneLine($member->name),
                'aliases' => array_values(array_filter(array_map(
                    fn (mixed $alias): string => self::oneLine((string) $alias),
                    $member->aliases ?? [],
                ), fn (string $alias): bool => $alias !== '')),
            ])->all(),
            origins: $origins->take(self::LIMIT_PER_KIND)->map(fn (Origin $origin): array => [
                'id' => $origin->id,
                'name' => self::oneLine($origin->name),
                'kind' => $origin->kind->label(),
                'payday' => $origin->payday,
                'owner' => $origin->member === null ? null : self::oneLine($origin->member->name),
            ])->all(),
            categories: $categories->take(self::LIMIT_PER_KIND)->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => self::oneLine($category->name),
            ])->all(),
            truncated: [
                EntityKind::Member->value => $members->count() > self::LIMIT_PER_KIND,
                EntityKind::Origin->value => $origins->count() > self::LIMIT_PER_KIND,
                EntityKind::Category->value => $categories->count() > self::LIMIT_PER_KIND,
            ],
        );
    }

    /** O texto que fecha o prompt de sistema. */
    public function render(): string
    {
        $lines = ['# Cadastros ativos (id: nome)', '', 'Devedores:'];

        foreach ($this->members as $member) {
            $aliases = $member['aliases'] === [] ? '' : ' (também: '.implode(', ', $member['aliases']).')';
            $lines[] = sprintf('- %d: %s%s', $member['id'], $member['name'], $aliases);
        }
        $this->closeSection($lines, $this->members, EntityKind::Member);

        $lines[] = '';
        $lines[] = 'Origens:';

        foreach ($this->origins as $origin) {
            $details = [$origin['kind']];

            if ($origin['payday'] !== null) {
                $details[] = 'vence dia '.$origin['payday'];
            }

            if ($origin['owner'] !== null) {
                $details[] = 'titular '.$origin['owner'];
            }

            $lines[] = sprintf('- %d: %s — %s', $origin['id'], $origin['name'], implode(', ', $details));
        }
        $this->closeSection($lines, $this->origins, EntityKind::Origin);

        $lines[] = '';
        $lines[] = 'Categorias:';

        foreach ($this->categories as $category) {
            $lines[] = sprintf('- %d: %s', $category['id'], $category['name']);
        }
        $this->closeSection($lines, $this->categories, EntityKind::Category);

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $lines
     * @param  list<array<string, mixed>>  $items
     */
    private function closeSection(array &$lines, array $items, EntityKind $kind): void
    {
        if ($items === []) {
            $lines[] = '- (nenhum cadastrado)';
        }

        if ($this->truncated[$kind->value] ?? false) {
            $lines[] = sprintf(
                '- … há mais %s além dos %d acima: use find_entities para achar os outros.',
                match ($kind) {
                    EntityKind::Member => 'devedores',
                    EntityKind::Origin => 'origens',
                    EntityKind::Category => 'categorias',
                },
                self::LIMIT_PER_KIND,
            );
        }
    }

    /** Uma linha só, sem espaços repetidos: o nome não consegue abrir uma linha nova no prompt. */
    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
