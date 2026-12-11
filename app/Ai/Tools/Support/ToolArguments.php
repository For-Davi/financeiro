<?php

namespace App\Ai\Tools\Support;

use App\Ai\Tools\ToolInputException;
use App\Domain\Enums\EntityKind;
use App\Domain\Queries\MovementFilter;
use App\Domain\Queries\ReceiptFilter;
use App\Domain\Services\NameCandidate;
use App\Domain\Services\NameResolver;
use App\Domain\Support\DateParser;
use App\Domain\Support\Money;
use App\Domain\Support\MoneyParser;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request;

/**
 * Lê os argumentos que o modelo mandou para as tools de leitura e os transforma em tipos de domínio.
 *
 * Princípio: **o que não se entende vira erro em português, nunca palpite**. Um nome ambíguo ou só
 * parecido não é escolhido sozinho (seção 7, regra 5): o erro lista os candidatos com `#id` para o modelo
 * perguntar ao usuário. Por ser consulta de histórico, cadastros **arquivados** também são achados.
 *
 * Cada campo é opcional; o que está em branco é ignorado.
 */
final class ToolArguments
{
    public function __construct(private readonly NameResolver $names) {}

    /**
     * Devedor, origem ou categoria, por **nome** (ou apelido) ou por **id** (só dígitos).
     *
     * @return array{0: int, 1: string}|null `[id, nome]`; `null` se o argumento não veio
     *
     * @throws ToolInputException nome inexistente, ambíguo ou só parecido; id que não existe
     */
    public function entity(Request $request, string $key, EntityKind $kind): ?array
    {
        $raw = trim((string) $request->string($key));

        if ($raw === '') {
            return null;
        }

        if (ctype_digit($raw)) {
            $entity = $kind->modelClass()::query()->find((int) $raw);

            if ($entity === null) {
                throw new ToolInputException("Não existe {$kind->label()} com o id {$raw}. Use find_entities para achar pelo nome.");
            }

            return [(int) $entity->getKey(), ToolPresenter::text((string) $entity->name, 60) ?? '(sem nome)'];
        }

        $typed = ToolPresenter::text($raw, 60) ?? '';
        $resolution = $this->names->resolve($kind, $raw, includeArchived: true);

        if ($resolution->isExact()) {
            $candidate = $resolution->entity();

            return [$candidate->id, ToolPresenter::text($candidate->name, 60) ?? '(sem nome)'];
        }

        if ($resolution->isNone()) {
            throw new ToolInputException("Não achei {$kind->label()} chamado \"{$typed}\". Use find_entities para conferir; se não existir, diga isso ao usuário e ofereça criar o cadastro.");
        }

        $list = implode('; ', array_map(
            fn (NameCandidate $c): string => sprintf('#%d %s%s', $c->id, ToolPresenter::text($c->name, 60), $c->archived ? ' (arquivado)' : ''),
            $resolution->candidates,
        ));

        $allEqual = array_reduce($resolution->candidates, fn (bool $all, NameCandidate $c): bool => $all && $c->score === 100, true);

        throw new ToolInputException($allEqual
            ? "Mais de um cadastro de {$kind->label()} se chama \"{$typed}\": {$list}. Pergunte ao usuário qual é e use o id."
            : "Não achei {$kind->label()} chamado exatamente \"{$typed}\". Parecidos: {$list}. Confirme com o usuário qual é antes de usar.");
    }

    /** @throws ToolInputException */
    public function period(Request $request, string $key): ?Period
    {
        $raw = trim((string) $request->string($key));

        if ($raw === '') {
            return null;
        }

        try {
            return Period::parse($raw);
        } catch (ParseException $e) {
            throw new ToolInputException("{$key}: ".$e->getMessage());
        }
    }

    /** @throws ToolInputException */
    public function date(Request $request, string $key): ?CarbonImmutable
    {
        $raw = trim((string) $request->string($key));

        if ($raw === '') {
            return null;
        }

        try {
            return DateParser::parse($raw);
        } catch (ParseException $e) {
            throw new ToolInputException("{$key}: ".$e->getMessage());
        }
    }

    /** @throws ToolInputException */
    public function money(Request $request, string $key): ?Money
    {
        $raw = trim((string) $request->string($key));

        if ($raw === '') {
            return null;
        }

        try {
            return MoneyParser::parse($raw);
        } catch (ParseException $e) {
            throw new ToolInputException("{$key}: ".$e->getMessage());
        }
    }

    /** Texto livre de busca: uma linha, até `$max` caracteres. */
    public function text(Request $request, string $key, int $max = 100): ?string
    {
        return ToolPresenter::text((string) $request->string($key), $max);
    }

    /**
     * Um valor de um `enum`, ou `null` se o argumento não veio.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     *
     * @throws ToolInputException
     */
    public function enum(Request $request, string $key, string $enum): ?BackedEnum
    {
        $raw = trim((string) $request->string($key));

        if ($raw === '') {
            return null;
        }

        return $enum::tryFrom($raw)
            ?? throw new ToolInputException(sprintf('%s deve ser um destes: %s.', $key, implode(', ', array_column($enum::cases(), 'value'))));
    }

    /** Quantas linhas pedir: o padrão se não veio, nunca menos que 1 nem mais que `$max`. */
    public function limit(Request $request, int $default, int $max): int
    {
        return $request->filled('limit') ? max(1, min($max, $request->integer('limit'))) : $default;
    }

    /** O filtro de `query_movements` e `aggregate` (ver {@see MovementFilterSchema}). */
    public function movementFilter(Request $request): ParsedFilter
    {
        $applied = [];

        $member = $this->entity($request, 'member', EntityKind::Member);
        $origin = $this->entity($request, 'origin', EntityKind::Origin);
        $category = $this->entity($request, 'category', EntityKind::Category);

        foreach ([[EntityKind::Member, $member], [EntityKind::Origin, $origin], [EntityKind::Category, $category]] as [$kind, $found]) {
            if ($found !== null) {
                $applied[] = sprintf('%s: %s (#%d)', $kind->label(), $found[1], $found[0]);
            }
        }

        $periodFrom = $this->period($request, 'period_from');
        $periodTo = $this->period($request, 'period_to');
        $dateFrom = $this->date($request, 'date_buy_from');
        $dateTo = $this->date($request, 'date_buy_to');
        $min = $this->money($request, 'min_value');
        $max = $this->money($request, 'max_value');
        $text = $this->text($request, 'text');
        $group = trim((string) $request->string('installment_group'));

        if ($group !== '' && ! Str::isUuid($group)) {
            throw new ToolInputException('installment_group deve ser o id (uuid) de um grupo de parcelas, como o que list_installments devolve.');
        }

        $this->describe($applied, 'competência', $periodFrom?->label(), $periodTo?->label());
        $this->describe($applied, 'data da compra', ToolPresenter::date($dateFrom), ToolPresenter::date($dateTo));
        $this->describe($applied, 'valor por parcela', $min?->format(), $max?->format());

        if ($text !== null) {
            $applied[] = "descrição contém \"{$text}\"";
        }

        if ($group !== '') {
            $applied[] = 'só as parcelas do grupo informado';
        }

        return new ParsedFilter(new MovementFilter(
            memberId: $member[0] ?? null,
            originId: $origin[0] ?? null,
            categoryId: $category[0] ?? null,
            periodFrom: $periodFrom,
            periodTo: $periodTo,
            dateBuyFrom: $dateFrom,
            dateBuyTo: $dateTo,
            minValue: $min,
            maxValue: $max,
            text: $text,
            groupId: $group === '' ? null : $group,
        ), $applied);
    }

    /** O filtro de `query_receipts`. */
    public function receiptFilter(Request $request): ParsedFilter
    {
        $applied = [];

        $member = $this->entity($request, 'member', EntityKind::Member);

        if ($member !== null) {
            $applied[] = sprintf('devedor: %s (#%d)', $member[1], $member[0]);
        }

        $periodFrom = $this->period($request, 'period_from');
        $periodTo = $this->period($request, 'period_to');
        $dateFrom = $this->date($request, 'date_from');
        $dateTo = $this->date($request, 'date_to');
        $min = $this->money($request, 'min_value');
        $max = $this->money($request, 'max_value');
        $text = $this->text($request, 'text');

        $this->describe($applied, 'competência', $periodFrom?->label(), $periodTo?->label());
        $this->describe($applied, 'data do recebimento', ToolPresenter::date($dateFrom), ToolPresenter::date($dateTo));
        $this->describe($applied, 'valor', $min?->format(), $max?->format());

        if ($text !== null) {
            $applied[] = "descrição contém \"{$text}\"";
        }

        return new ParsedFilter(new ReceiptFilter(
            memberId: $member[0] ?? null,
            periodFrom: $periodFrom,
            periodTo: $periodTo,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            minValue: $min,
            maxValue: $max,
            text: $text,
        ), $applied);
    }

    /**
     * "competência de 01/2027 a 02/2027", "competência 01/2027", "… a partir de …", "… até …".
     *
     * @param  list<string>  $applied
     */
    private function describe(array &$applied, string $label, ?string $from, ?string $to): void
    {
        $text = match (true) {
            $from !== null && $to !== null => $from === $to ? "{$label} {$from}" : "{$label} de {$from} a {$to}",
            $from !== null => "{$label} a partir de {$from}",
            $to !== null => "{$label} até {$to}",
            default => null,
        };

        if ($text !== null) {
            $applied[] = $text;
        }
    }
}
