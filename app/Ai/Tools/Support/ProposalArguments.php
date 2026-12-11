<?php

namespace App\Ai\Tools\Support;

use App\Ai\Tools\ToolInputException;
use App\Domain\Actions\ActiveEntityGuard;
use App\Domain\Actions\CreateEntity;
use App\Domain\Actions\EntityNameGuard;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\MovementSelector;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Services\NameResolver;
use App\Models\Movement;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Laravel\Ai\Tools\Request;

/**
 * Argumentos que o modelo mandou às tools `propose_*` → {@see BuiltProposal}: a **mesma** proposta que o
 * `PendingActionService` valida, guarda e mostra (a Fase 2 já a montava a partir dos comandos fixos; aqui a
 * entrada é o JSON do modelo). Também é por aqui que passa `revise_proposal` ({@see RevisionBuilder}): o que
 * se valida ao propor vale igual ao corrigir.
 *
 * Princípio das tools de leitura, mantido: **o que não se entende vira erro em português, nunca palpite**.
 * Cadastros vêm por nome ou id e só nome exato e único resolve ({@see ToolArguments::entity()}).
 * O que o modelo não disse e tem padrão (data da compra e do recebimento = hoje) vira um **aviso ao modelo**
 * em {@see BuiltProposal::$notes}, para ele contar ao usuário que assumiu.
 *
 * Aqui só se **monta**: valor mínimo, parcelas, datas absurdas e escopo que não existe são do
 * `ProposalValidator`, que recusa com mensagem em português antes de criar qualquer pendência. A exceção são os
 * cadastros, que o validador não olha (decisão da F2-04: as Actions recusam na gravação, depois do clique);
 * por isso nome repetido, arquivado e titular inexistente são conferidos aqui, para o erro vir antes.
 */
final class ProposalArguments
{
    /** Itens por proposta (compras ou recebimentos). */
    public const MAX_ITEMS = 20;

    /** Tamanho máximo da descrição de um lançamento ou recebimento (o do recebimento é a coluna; o do lançamento, por coerência). */
    public const MAX_DESCRIPTION = 255;

    public function __construct(
        private readonly ToolArguments $args,
        private readonly MovementSelector $selector,
        private readonly NameResolver $names,
        private readonly EntityNameGuard $nameGuard,
        private readonly ActiveEntityGuard $activeGuard,
    ) {}

    // ── lançamentos ────────────────────────────────────────────────────────────

    public function createMovements(Request $request): BuiltProposal
    {
        $assumed = false;

        $purchases = $this->eachItem($request, function (Request $item) use (&$assumed): NewMovements {
            return $this->purchase($item, $assumed);
        });

        return new BuiltProposal(
            new CreateMovementsProposal(...$purchases),
            $assumed ? [$this->assumedDateNote('da compra')] : [],
        );
    }

    public function updateMovements(Request $request): BuiltProposal
    {
        $patch = $this->movementPatch($request);

        return new BuiltProposal(new UpdateMovementsProposal($this->movementIds($request), $patch));
    }

    public function deleteMovements(Request $request): BuiltProposal
    {
        return new BuiltProposal(new DeleteMovementsProposal($this->movementIds($request)));
    }

    // ── recebimentos ───────────────────────────────────────────────────────────

    public function createReceipts(Request $request): BuiltProposal
    {
        $assumed = false;

        $receipts = $this->eachItem($request, function (Request $item) use (&$assumed): NewReceipt {
            return $this->receipt($item, $assumed);
        });

        return new BuiltProposal(
            new CreateReceiptsProposal(...$receipts),
            $assumed ? [$this->assumedDateNote('do recebimento')] : [],
        );
    }

    public function updateReceipts(Request $request): BuiltProposal
    {
        $patch = $this->receiptPatch($request);

        return new BuiltProposal(new UpdateReceiptsProposal($this->receiptIds($request), $patch));
    }

    public function deleteReceipts(Request $request): BuiltProposal
    {
        return new BuiltProposal(new DeleteReceiptsProposal($this->receiptIds($request)));
    }

    // ── cadastros ──────────────────────────────────────────────────────────────

    public function entityChange(Request $request): BuiltProposal
    {
        $kind = $this->args->enum($request, 'kind', EntityKind::class)
            ?? throw new ToolInputException('kind é obrigatório: member, origin ou category.');
        $operation = $this->args->enum($request, 'operation', EntityOperation::class)
            ?? throw new ToolInputException('operation é obrigatório: create, rename, archive ou unarchive.');

        return new BuiltProposal(match ($operation) {
            EntityOperation::Create => $this->createEntity($request, $kind),
            EntityOperation::Rename => $this->renameEntity($request, $kind),
            EntityOperation::Archive => $this->archiveEntity($request, $kind),
            EntityOperation::Unarchive => $this->unarchiveEntity($request, $kind),
        });
    }

    // ── peças que a revisão também usa ─────────────────────────────────────────

    /** Hoje, à meia-noite, no fuso do app (acompanha `travelTo` nos testes). */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now()->toDateString());
    }

    /**
     * Texto livre de um lançamento ou recebimento: uma linha só. Passou do limite é **erro**, não corte: o que
     * o modelo mandar é o que será gravado, e cortar em silêncio mudaria o dado sem ninguém ver.
     *
     * @throws ToolInputException
     */
    public function description(Request $request): ?string
    {
        $text = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', (string) $request->string('description')));

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > self::MAX_DESCRIPTION) {
            throw new ToolInputException(sprintf('description tem %d caracteres; o máximo é %d. Resuma.', mb_strlen($text), self::MAX_DESCRIPTION));
        }

        return $text;
    }

    /**
     * Os campos que o pedido quer **tirar** (`clear`), conferidos contra os que o tipo aceita.
     *
     * @param  list<string>  $allowed
     * @return list<string>
     *
     * @throws ToolInputException
     */
    public function clear(Request $request, array $allowed): array
    {
        $raw = $request->all()['clear'] ?? [];

        if (! is_array($raw)) {
            throw new ToolInputException('clear deve ser uma lista de campos: '.implode(', ', $allowed).'.');
        }

        $fields = [];

        foreach ($raw as $field) {
            if (! is_string($field) || ! in_array($field, $allowed, true)) {
                throw new ToolInputException('clear só aceita: '.implode(', ', $allowed).'.');
            }

            $fields[] = $field;
        }

        return array_values(array_unique($fields));
    }

    /**
     * Lista de ids (números); `null` se o campo não veio ou veio vazio.
     *
     * @return list<int>|null
     *
     * @throws ToolInputException
     */
    public function ids(Request $request, string $key = 'ids'): ?array
    {
        $raw = $request->all()[$key] ?? null;

        if ($raw === null || $raw === []) {
            return null;
        }

        if (! is_array($raw)) {
            throw new ToolInputException("{$key} deve ser uma lista de ids (números inteiros).");
        }

        $ids = [];

        foreach ($raw as $value) {
            $id = match (true) {
                is_int($value) => $value,
                is_string($value) && preg_match('/^#?(\d{1,18})$/', trim($value), $m) === 1 => (int) $m[1],
                default => 0,
            };

            if ($id < 1) {
                throw new ToolInputException("{$key} deve ter só ids de verdade (números inteiros maiores que zero), como os que as consultas devolvem.");
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    // ── internos ───────────────────────────────────────────────────────────────

    /**
     * Cada item de `items` vira um `Request` próprio, para reaproveitar os leitores de argumento. Com mais de um
     * item, o erro diz de qual ("Item 2: …").
     *
     * @template T
     *
     * @param  Closure(Request): T  $parse
     * @return list<T>
     */
    private function eachItem(Request $request, Closure $parse): array
    {
        $raw = $request->all()['items'] ?? null;

        if (! is_array($raw) || $raw === [] || ! array_is_list($raw)) {
            throw new ToolInputException('items é obrigatório: uma lista com pelo menos um item.');
        }

        if (count($raw) > self::MAX_ITEMS) {
            throw new ToolInputException(sprintf('No máximo %d itens por proposta; divida em mais de uma.', self::MAX_ITEMS));
        }

        $parsed = [];

        foreach ($raw as $index => $item) {
            $number = $index + 1;

            if (! is_array($item)) {
                throw new ToolInputException("Item {$number}: deve ser um objeto com os campos do item.");
            }

            try {
                $parsed[] = $parse(new Request($item));
            } catch (DomainException|InvalidArgumentException $e) {
                throw count($raw) === 1 ? $e : new ToolInputException("Item {$number}: ".$e->getMessage(), previous: $e);
            }
        }

        return $parsed;
    }

    private function purchase(Request $item, bool &$assumedDate): NewMovements
    {
        $value = $this->args->money($item, 'value')
            ?? throw new ToolInputException('value é obrigatório: o valor em reais, como o usuário disse (ex.: 100,00).');

        $quantity = $item->filled('quantity') ? $item->integer('quantity') : 1;
        $mode = $this->args->enum($item, 'value_mode', AmountMode::class);

        if ($mode === null) {
            if ($quantity > 1) {
                throw new ToolInputException('value_mode é obrigatório em compra parcelada: per_installment (o valor é o de cada parcela) ou total (o valor é o da compra inteira). Se a frase não deixa claro, pergunte ao usuário.');
            }

            $mode = AmountMode::PerInstallment;
        }

        $period = $this->args->period($item, 'first_period')
            ?? throw new ToolInputException('first_period é obrigatório: a competência (AAAA-MM) da primeira parcela. O usuário não disse? Pergunte.');

        $date = $this->args->date($item, 'date_buy');

        if ($date === null) {
            $date = $this->today();
            $assumedDate = true;
        }

        $member = $this->args->entity($item, 'member', EntityKind::Member)
            ?? throw new ToolInputException('member é obrigatório: o devedor (nome ou id). O usuário não disse? Pergunte.');
        $origin = $this->args->entity($item, 'origin', EntityKind::Origin);
        $category = $this->args->entity($item, 'category', EntityKind::Category);

        return new NewMovements($value, $mode, $quantity, $period, $date, $member[0], $origin[0] ?? null, $category[0] ?? null, $this->description($item));
    }

    private function receipt(Request $item, bool &$assumedDate): NewReceipt
    {
        $value = $this->args->money($item, 'value')
            ?? throw new ToolInputException('value é obrigatório: quanto o devedor pagou, em reais.');
        $period = $this->args->period($item, 'period')
            ?? throw new ToolInputException('period é obrigatório: a competência (AAAA-MM) que o pagamento quita. O usuário não disse? Pergunte, sugerindo o mês de hoje.');
        $date = $this->args->date($item, 'date_receipt');

        if ($date === null) {
            $date = $this->today();
            $assumedDate = true;
        }

        $member = $this->args->entity($item, 'member', EntityKind::Member)
            ?? throw new ToolInputException('member é obrigatório: o devedor que pagou (nome ou id).');

        return new NewReceipt($value, $period, $date, $member[0], $this->description($item));
    }

    /** @throws ToolInputException */
    private function movementPatch(Request $request): MovementPatch
    {
        $clear = $this->clear($request, ['origin', 'category', 'description']);
        $patch = MovementPatch::none();

        if (($value = $this->args->money($request, 'value')) !== null) {
            $patch = $patch->value($value);
        }

        if (($date = $this->args->date($request, 'date_buy')) !== null) {
            $patch = $patch->dateBuy($date);
        }

        if (($period = $this->args->period($request, 'period')) !== null) {
            $patch = $patch->period($period);
        }

        if (($shift = $this->shift($request)) !== null) {
            $patch = $patch->shiftPeriod($shift);
        }

        if (($member = $this->args->entity($request, 'member', EntityKind::Member)) !== null) {
            $patch = $patch->member($member[0]);
        }

        if (($origin = $this->args->entity($request, 'origin', EntityKind::Origin)) !== null) {
            $patch = $patch->origin($origin[0]);
        }

        if (($category = $this->args->entity($request, 'category', EntityKind::Category)) !== null) {
            $patch = $patch->category($category[0]);
        }

        if (($description = $this->description($request)) !== null) {
            $patch = $patch->description($description);
        }

        foreach ($clear as $field) {
            $column = ['origin' => 'origin_id', 'category' => 'category_id', 'description' => 'description'][$field];

            if ($patch->has($column)) {
                throw new ToolInputException("{$field}: não dá para trocar e tirar ao mesmo tempo.");
            }

            $patch = match ($field) {
                'origin' => $patch->origin(null),
                'category' => $patch->category(null),
                default => $patch->description(null),
            };
        }

        if ($patch->isEmpty()) {
            throw new ToolInputException('Diga o que mudar: pelo menos um destes campos: value, date_buy, period, shift_months, member, origin, category, description ou clear.');
        }

        return $patch;
    }

    /** @throws ToolInputException */
    private function receiptPatch(Request $request): ReceiptPatch
    {
        $clear = $this->clear($request, ['description']);
        $patch = ReceiptPatch::none();

        if (($value = $this->args->money($request, 'value')) !== null) {
            $patch = $patch->value($value);
        }

        if (($date = $this->args->date($request, 'date_receipt')) !== null) {
            $patch = $patch->dateReceipt($date);
        }

        if (($period = $this->args->period($request, 'period')) !== null) {
            $patch = $patch->period($period);
        }

        if (($member = $this->args->entity($request, 'member', EntityKind::Member)) !== null) {
            $patch = $patch->member($member[0]);
        }

        if (($description = $this->description($request)) !== null) {
            $patch = $patch->description($description);
        }

        if ($clear !== []) {
            if ($patch->has('description')) {
                throw new ToolInputException('description: não dá para trocar e tirar ao mesmo tempo.');
            }

            $patch = $patch->description(null);
        }

        if ($patch->isEmpty()) {
            throw new ToolInputException('Diga o que mudar: pelo menos um destes campos: value, date_receipt, period, member, description ou clear.');
        }

        return $patch;
    }

    /** @throws ToolInputException */
    private function shift(Request $request): ?int
    {
        $raw = $request->all()['shift_months'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/^[+-]?\d{1,3}$/', trim($raw)) === 1) {
            return (int) $raw;
        }

        throw new ToolInputException('shift_months deve ser um número inteiro de meses (positivo adianta, negativo antecipa).');
    }

    /**
     * O escopo de lançamentos (seção 7, regra 6) em **ids**: ou os ids que o modelo mandou, ou o grupo (inteiro ou
     * de uma parcela a outra) resolvido agora, para o preview mostrar exatamente as linhas atingidas.
     *
     * @return list<int>
     *
     * @throws ToolInputException
     */
    private function movementIds(Request $request): array
    {
        $ids = $this->ids($request);
        $group = trim((string) $request->string('group_id'));
        $range = $request->filled('from_installment') || $request->filled('to_installment');

        if ($ids !== null && ($group !== '' || $range)) {
            throw new ToolInputException('Use ids OU group_id (com from_installment e to_installment, se quiser só algumas parcelas), não os dois.');
        }

        if ($ids !== null) {
            return $ids;
        }

        if ($group === '') {
            throw new ToolInputException('Diga quais lançamentos: ids (de query_movements ou list_installments) ou group_id (com from_installment e to_installment opcionais).');
        }

        $from = $request->filled('from_installment') ? $request->integer('from_installment') : null;
        $to = $request->filled('to_installment') ? $request->integer('to_installment') : null;

        $scope = $from === null && $to === null
            ? MovementScope::group($group)
            : MovementScope::installments($group, $from ?? 1, $to);

        return array_map(static fn (Movement $movement): int => (int) $movement->getKey(), $this->selector->resolve($scope));
    }

    /**
     * @return list<int>
     *
     * @throws ToolInputException
     */
    private function receiptIds(Request $request): array
    {
        return $this->ids($request)
            ?? throw new ToolInputException('ids é obrigatório: os ids dos recebimentos (os que query_receipts devolve). Nunca invente ids.');
    }

    private function createEntity(Request $request, EntityKind $kind): CreateEntityProposal
    {
        $name = $this->entityName($request, 'name') ?? throw new ToolInputException('name é obrigatório: o nome do novo cadastro.');

        $this->nameGuard->assertValid($name);
        $this->nameGuard->assertFree($kind, $name);
        $this->assertNoArchivedTwin($kind, $name);

        $aliases = $this->aliases($request, $kind);
        $originKind = $this->args->enum($request, 'origin_kind', OriginKind::class);
        $payday = $this->payday($request);
        $holder = $this->args->entity($request, 'holder', EntityKind::Member);

        if ($kind !== EntityKind::Origin && ($originKind !== null || $payday !== null || $holder !== null)) {
            throw new ToolInputException('origin_kind, payday e holder só valem para origem.');
        }

        if ($holder !== null) {
            $this->activeGuard->assertActive(EntityKind::Member, [$holder[0]]);
        }

        return new CreateEntityProposal(match ($kind) {
            EntityKind::Member => NewEntity::member($name, $aliases),
            EntityKind::Origin => NewEntity::origin($name, $originKind ?? OriginKind::Other, $payday, $holder[0] ?? null),
            EntityKind::Category => NewEntity::category($name),
        });
    }

    private function renameEntity(Request $request, EntityKind $kind): RenameEntityProposal
    {
        $entity = $this->target($request, $kind);

        if ($entity->archived_at !== null) {
            throw new ToolInputException(sprintf('%s «%s» está arquivad%s: desarquive antes de renomear.', ucfirst($kind->label()), $entity->name, $kind->isFeminine() ? 'a' : 'o'));
        }

        $name = $this->entityName($request, 'name') ?? throw new ToolInputException('name é obrigatório: o novo nome.');

        $this->nameGuard->assertValid($name);

        if ($entity->name === $name) {
            throw new ToolInputException(sprintf('%s já se chama «%s».', ucfirst($kind->label()), $name));
        }

        $this->nameGuard->assertFree($kind, $name, (int) $entity->getKey());

        return new RenameEntityProposal($kind, (int) $entity->getKey(), $name);
    }

    private function archiveEntity(Request $request, EntityKind $kind): ArchiveEntityProposal
    {
        $entity = $this->target($request, $kind);

        if ($entity->archived_at !== null) {
            throw new ToolInputException(sprintf('%s «%s» já está arquivad%s.', ucfirst($kind->label()), $entity->name, $kind->isFeminine() ? 'a' : 'o'));
        }

        return new ArchiveEntityProposal($kind, (int) $entity->getKey());
    }

    private function unarchiveEntity(Request $request, EntityKind $kind): UnarchiveEntityProposal
    {
        $entity = $this->target($request, $kind);

        if ($entity->archived_at === null) {
            throw new ToolInputException(sprintf('%s «%s» não está arquivad%s.', ucfirst($kind->label()), $entity->name, $kind->isFeminine() ? 'a' : 'o'));
        }

        $this->nameGuard->assertFree($kind, (string) $entity->name, (int) $entity->getKey());

        return new UnarchiveEntityProposal($kind, (int) $entity->getKey());
    }

    /** O cadastro que `target` aponta (nome ou id; arquivado também). */
    private function target(Request $request, EntityKind $kind): Model
    {
        $found = $this->args->entity($request, 'target', $kind)
            ?? throw new ToolInputException('target é obrigatório: o nome ou o id do cadastro que já existe.');

        return $kind->modelClass()::query()->find($found[0])
            ?? throw new ToolInputException(sprintf('Não existe %s com o id %d.', $kind->label(), $found[0]));
    }

    /** Nome limpo (espaços); `null` se não veio. O tamanho e o conteúdo quem confere é o {@see EntityNameGuard}. */
    private function entityName(Request $request, string $key): ?string
    {
        $name = EntityNameGuard::clean((string) $request->string($key));

        return $name === '' ? null : $name;
    }

    /** Criar um cadastro com o nome de um **arquivado** é quase sempre engano: o certo é desarquivar. */
    private function assertNoArchivedTwin(EntityKind $kind, string $name): void
    {
        $resolution = $this->names->resolve($kind, $name, includeArchived: true, limit: PHP_INT_MAX);

        foreach ($resolution->candidates as $candidate) {
            if ($candidate->score === 100 && $candidate->archived) {
                throw new ToolInputException(sprintf(
                    'Já existe %s arquivad%s «%s» (#%d). Para voltar a usar, desarquive (operation unarchive) em vez de criar outro.',
                    $kind->label(),
                    $kind->isFeminine() ? 'a' : 'o',
                    $candidate->name,
                    $candidate->id,
                ));
            }
        }
    }

    /**
     * Apelidos do devedor (`aliases`), limpos e conferidos como o nome.
     *
     * @return list<string>
     */
    private function aliases(Request $request, EntityKind $kind): array
    {
        $raw = $request->all()['aliases'] ?? [];

        if (! is_array($raw)) {
            throw new ToolInputException('aliases deve ser uma lista de apelidos (textos).');
        }

        if ($raw !== [] && $kind !== EntityKind::Member) {
            throw new ToolInputException('aliases só vale para devedor.');
        }

        $aliases = [];

        foreach ($raw as $alias) {
            if (! is_string($alias)) {
                throw new ToolInputException('aliases deve ser uma lista de apelidos (textos).');
            }

            $alias = EntityNameGuard::clean($alias);

            if ($alias === '') {
                continue;
            }

            $this->nameGuard->assertValid($alias, 'apelido');
            $this->nameGuard->assertFree(EntityKind::Member, $alias);

            $aliases[] = $alias;
        }

        return $aliases;
    }

    /** @throws ToolInputException */
    private function payday(Request $request): ?int
    {
        $raw = $request->all()['payday'] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        $day = is_int($raw) ? $raw : (is_string($raw) && preg_match('/^\d{1,2}$/', trim($raw)) === 1 ? (int) $raw : 0);

        if ($day < CreateEntity::MIN_PAYDAY || $day > CreateEntity::MAX_PAYDAY) {
            throw new ToolInputException(sprintf('O dia de vencimento (payday) deve ser um número de %d a %d.', CreateEntity::MIN_PAYDAY, CreateEntity::MAX_PAYDAY));
        }

        return $day;
    }

    private function assumedDateNote(string $which): string
    {
        return sprintf('A data %s não foi dita: o sistema assumiu HOJE (%s). Conte isso ao usuário em uma frase.', $which, $this->today()->format('d/m/Y'));
    }
}
