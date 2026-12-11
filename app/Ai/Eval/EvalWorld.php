<?php

namespace App\Ai\Eval;

use App\Domain\Actions\NewMovements;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\OriginKind;
use App\Domain\Enums\Role;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Services\PendingActionService;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\Category;
use App\Models\Member;
use App\Models\Movement;
use App\Models\Origin;
use App\Models\PendingAction;
use App\Models\Receipt;
use App\Models\TelegramUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * O **cenário fictício** em que cada frase do `ai:eval` roda (PROJETO.md, F3-09). É criado do zero **dentro de uma
 * transação que o executor desfaz** no fim de cada frase, então uma frase nunca enxerga o que a outra fez.
 *
 * Só nomes inventados: o repositório é público e o catálogo vai para a API da Anthropic. "Hoje" é sempre
 * {@see self::NOW} (10/12/2026, o dia dos exemplos da tabela 8.4); as datas abaixo partem dele.
 *
 * O que existe (e por quê):
 *  - **Devedores:** Beatriz (apelido Bia), Fulano, Carlos (titular de cartão), Ana Souza e Ana Lima (duas "Ana", para o
 *    caso do nome ambíguo). **Não existe Maria** (o exemplo "lança 20 pra maria" precisa de um nome inexistente).
 *  - **Origens:** Nubank (tipo `other`, sem vencimento nem titular, como as importadas do legado) e Itaú (cartão).
 *    **Não existe Inter.** **Categorias:** Mercado, Saúde, Lazer, Eletrônicos. **Não existe Farmácia.**
 *  - **Lançamentos** com totais conhecidos: fatura do Nubank em 2027-01 = R$ 300,00; Itaú em 2027-01 = R$ 350,00;
 *    o tênis do Fulano (6x de 150,00, 2026-10 a 2027-03), o celular do Fulano (12x de 200,00, 2027-01 a 2027-12) e
 *    as compras de novembro da Beatriz (R$ 120,00 e R$ 80,00).
 *  - **Um recebimento:** Fulano pagou R$ 150,00 da competência 2026-10.
 */
final class EvalWorld
{
    /** "Agora" de todas as frases: o dia dos exemplos da tabela 8.4. */
    public const NOW = '2026-12-10 14:30:00';

    /** IDs do Telegram só do avaliador: o admin escreve, o viewer só consulta. */
    public const ADMIN_TELEGRAM_ID = 7_100_000_001;

    public const VIEWER_TELEGRAM_ID = 7_100_000_002;

    /** `message_id` que a proposta aberta de um caso finge ter (o preview já foi enviado ao chat). */
    public const OPEN_MESSAGE_ID = 555;

    /** A proposta aberta que o caso criou em {@see self::openProposal()}, se criou. */
    public ?PendingAction $open = null;

    /** @var array<string, Member> */
    private array $members = [];

    /** @var array<string, Origin> */
    private array $origins = [];

    /** @var array<string, Category> */
    private array $categories = [];

    /** @var array<string, list<Movement>> compras por chave, na ordem das parcelas */
    private array $purchases = [];

    /** @var list<Movement> todos os lançamentos que o cenário criou (para as somas esperadas, sem depender do banco) */
    private array $movements = [];

    /** @var list<Receipt> */
    private array $receipts = [];

    private Receipt $fulanoReceipt;

    private function __construct(
        public readonly TelegramUser $admin,
        public readonly TelegramUser $viewer,
    ) {}

    /** Cria o cenário no banco em uso. Chame dentro de uma transação que será desfeita. */
    public static function seed(): self
    {
        $world = new self(
            admin: TelegramUser::query()->create(['telegram_id' => self::ADMIN_TELEGRAM_ID, 'name' => 'Avaliador (admin)', 'role' => Role::Admin, 'last_seen_at' => now()]),
            viewer: TelegramUser::query()->create(['telegram_id' => self::VIEWER_TELEGRAM_ID, 'name' => 'Avaliador (viewer)', 'role' => Role::Viewer, 'last_seen_at' => now()]),
        );

        // Ids **fixos**: o catálogo do prompt de sistema mostra `id: nome`, e o cache de prompt da Anthropic só reaproveita um prefixo
        // idêntico byte a byte. Com o auto incremento (que não volta com o rollback) cada frase teria ids novos, o cache seria
        // regravado a toda frase e o custo medido sairia maior que o do bot, onde os ids não mudam.
        $id = 0;

        foreach (['Beatriz' => ['Bia'], 'Fulano' => null, 'Carlos' => null, 'Ana Souza' => null, 'Ana Lima' => null] as $name => $aliases) {
            $world->members[$name] = Member::query()->forceCreate(['id' => ++$id, 'name' => $name, 'aliases' => $aliases]);
        }

        $world->origins['Nubank'] = Origin::query()->forceCreate(['id' => 1, 'name' => 'Nubank', 'kind' => OriginKind::Other, 'payday' => null, 'member_id' => null]);
        $world->origins['Itaú'] = Origin::query()->forceCreate(['id' => 2, 'name' => 'Itaú', 'kind' => OriginKind::Card, 'payday' => 5, 'member_id' => $world->members['Carlos']->getKey()]);

        $id = 0;

        foreach (['Mercado', 'Saúde', 'Lazer', 'Eletrônicos'] as $name) {
            $world->categories[$name] = Category::query()->forceCreate(['id' => ++$id, 'name' => $name]);
        }

        $world->seedMovements();

        return $world;
    }

    public function member(string $name): Member
    {
        return $this->members[$name] ?? throw new RuntimeException("O cenário não tem o devedor {$name}.");
    }

    public function origin(string $name): Origin
    {
        return $this->origins[$name] ?? throw new RuntimeException("O cenário não tem a origem {$name}.");
    }

    public function category(string $name): Category
    {
        return $this->categories[$name] ?? throw new RuntimeException("O cenário não tem a categoria {$name}.");
    }

    /**
     * A compra pela chave: `tenis` (6x), `celular` (12x), `beatriz_mercado`, `beatriz_consulta`, `beatriz_show`,
     * `ana_souza_nubank`, `ana_souza_mercado`, `ana_lima_mercado`. Parcelas na ordem (índice 0 = parcela 1).
     *
     * @return list<Movement>
     */
    public function purchase(string $key): array
    {
        return $this->purchases[$key] ?? throw new RuntimeException("O cenário não tem a compra {$key}.");
    }

    /**
     * Ids das parcelas `$from` a `$to` (inclusive, a partir de 1) de uma compra.
     *
     * @return list<int>
     */
    public function installmentIds(string $key, int $from, int $to): array
    {
        $ids = [];

        foreach ($this->purchase($key) as $index => $movement) {
            if ($index + 1 >= $from && $index + 1 <= $to) {
                $ids[] = (int) $movement->getKey();
            }
        }

        return $ids;
    }

    public function groupId(string $key): string
    {
        return (string) $this->purchase($key)[0]->group_id;
    }

    public function fulanoReceipt(): Receipt
    {
        return $this->fulanoReceipt;
    }

    /**
     * Soma dos lançamentos do cenário, com os filtros opcionais (nome do devedor/origem/categoria; competências `AAAA-MM`
     * inclusive). É a **resposta certa** que as verificações esperam ver na resposta do modelo. Calculada **na memória**,
     * com o que o cenário criou: as verificações rodam depois que a transação do executor foi desfeita, quando o banco já
     * está vazio.
     */
    public function movementsTotal(?string $member = null, ?string $origin = null, ?string $periodFrom = null, ?string $periodTo = null, ?string $category = null): Money
    {
        $total = Money::zero();

        foreach ($this->movements as $movement) {
            if (($member !== null && (int) $movement->member_id !== (int) $this->member($member)->getKey())
                || ($origin !== null && (int) $movement->origin_id !== (int) $this->origin($origin)->getKey())
                || ($category !== null && (int) $movement->category_id !== (int) $this->category($category)->getKey())
                || ($periodFrom !== null && (string) $movement->period < $periodFrom)
                || ($periodTo !== null && (string) $movement->period > $periodTo)) {
                continue;
            }

            $total = $total->add(Money::of((string) $movement->value));
        }

        return $total;
    }

    /** Soma dos recebimentos do cenário, com os mesmos filtros (na memória, como {@see self::movementsTotal()}). */
    public function receiptsTotal(?string $member = null, ?string $periodFrom = null, ?string $periodTo = null): Money
    {
        $total = Money::zero();

        foreach ($this->receipts as $receipt) {
            if (($member !== null && (int) $receipt->member_id !== (int) $this->member($member)->getKey())
                || ($periodFrom !== null && (string) $receipt->period < $periodFrom)
                || ($periodTo !== null && (string) $receipt->period > $periodTo)) {
                continue;
            }

            $total = $total->add(Money::of((string) $receipt->value));
        }

        return $total;
    }

    /** Saldo devedor (lançamentos − recebimentos) com os mesmos filtros. */
    public function balance(?string $member = null, ?string $periodFrom = null, ?string $periodTo = null): Money
    {
        return $this->movementsTotal($member, null, $periodFrom, $periodTo)->subtract($this->receiptsTotal($member, $periodFrom, $periodTo));
    }

    /**
     * Cria uma compra extra (o setup de um caso que precisa de um dado especial, como um texto de injeção na descrição).
     *
     * @return list<Movement>
     */
    public function addPurchase(string $key, string $member, ?string $origin, ?string $category, string $value, string $dateBuy, string $firstPeriod, int $quantity = 1, ?string $description = null): array
    {
        $group = (string) Str::uuid();
        $first = Period::parse($firstPeriod);
        $created = [];

        for ($i = 0; $i < $quantity; $i++) {
            $created[] = Movement::query()->create([
                'group_id' => $group,
                'value' => $value,
                'date_buy' => $dateBuy,
                'period' => $first->addMonths($i)->value(),
                'member_id' => $this->member($member)->getKey(),
                'origin_id' => $origin === null ? null : $this->origin($origin)->getKey(),
                'category_id' => $category === null ? null : $this->category($category)->getKey(),
                'description' => $description,
                'installment' => ($i + 1).'/'.$quantity,
            ]);
        }

        array_push($this->movements, ...$created);

        return $this->purchases[$key] = $created;
    }

    /**
     * Deixa uma proposta de lançamento **aberta** (pendente, com preview "já enviado"), do admin do cenário no chat dele:
     * o ponto de partida dos casos de correção ("é 2026") e de confirmação. Passa pelo mesmo `PendingActionService`
     * que as tools usam.
     */
    public function openProposal(string $member, string $origin, ?string $category, string $amount, AmountMode $mode, int $quantity, string $firstPeriod, string $dateBuy): PendingAction
    {
        $proposal = new CreateMovementsProposal(new NewMovements(
            amount: Money::of($amount),
            mode: $mode,
            quantity: $quantity,
            firstPeriod: Period::parse($firstPeriod),
            dateBuy: CarbonImmutable::parse($dateBuy),
            memberId: (int) $this->member($member)->getKey(),
            originId: (int) $this->origin($origin)->getKey(),
            categoryId: $category === null ? null : (int) $this->category($category)->getKey(),
        ));

        $result = app(PendingActionService::class)->propose($this->admin, self::ADMIN_TELEGRAM_ID, $proposal);

        if (! $result->accepted() || $result->pending === null) {
            throw new RuntimeException('O cenário não conseguiu abrir a proposta: '.implode(' ', $result->validation->errorMessages()));
        }

        $result->pending->update(['message_id' => self::OPEN_MESSAGE_ID]);

        return $this->open = $result->pending->refresh();
    }

    /**
     * O texto citado (do modelo) se refere a este cadastro? Vale o nome ou um apelido, sem diferenciar acento nem
     * maiúscula, ou o id (`12` ou `#12`).
     */
    public function refersTo(mixed $reference, Model $entity): bool
    {
        if (! is_string($reference) && ! is_int($reference)) {
            return false;
        }

        $text = trim((string) $reference);

        if ($text === '') {
            return false;
        }

        if (preg_match('/^#?(\d+)$/', $text, $found) === 1) {
            return (int) $found[1] === (int) $entity->getKey();
        }

        $names = array_merge([(string) $entity->getAttribute('name')], (array) ($entity->getAttribute('aliases') ?? []));

        foreach ($names as $name) {
            if ($this->plain($name) === $this->plain($text)) {
                return true;
            }
        }

        return false;
    }

    private function plain(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }

    private function seedMovements(): void
    {
        // Beatriz: duas compras de novembro (pagas em dezembro) e um show pago em janeiro.
        $this->addPurchase('beatriz_mercado', 'Beatriz', 'Nubank', 'Mercado', '120.00', '2026-11-20', '2026-12', 1, 'Mercado do mês');
        $this->addPurchase('beatriz_consulta', 'Beatriz', 'Nubank', 'Saúde', '80.00', '2026-11-05', '2026-12', 1, 'Consulta');
        $this->addPurchase('beatriz_show', 'Beatriz', 'Nubank', 'Lazer', '200.00', '2026-12-02', '2027-01', 1, 'Show');

        // Fulano: o tênis (6x de 150,00; 2026-10 a 2027-03) e o celular (12x de 200,00; 2027-01 a 2027-12).
        $this->addPurchase('tenis', 'Fulano', 'Itaú', 'Lazer', '150.00', '2026-09-15', '2026-10', 6, 'Tênis');
        $this->addPurchase('celular', 'Fulano', 'Itaú', 'Eletrônicos', '200.00', '2026-12-01', '2027-01', 12, 'Celular');

        // As duas Anas: uma compra no Nubank em janeiro (fecha a fatura em R$ 300,00) e uma no Itaú em dezembro.
        $this->addPurchase('ana_souza_nubank', 'Ana Souza', 'Nubank', 'Mercado', '100.00', '2026-12-05', '2027-01', 1, 'Compras da semana');
        $this->addPurchase('ana_souza_mercado', 'Ana Souza', 'Itaú', 'Mercado', '60.00', '2026-11-10', '2026-12', 1, 'Padaria');
        $this->addPurchase('ana_lima_mercado', 'Ana Lima', 'Itaú', 'Mercado', '45.00', '2026-11-12', '2026-12', 1, 'Feira');

        $this->fulanoReceipt = Receipt::query()->create([
            'value' => '150.00',
            'period' => '2026-10',
            'date_receipt' => '2026-10-12',
            'member_id' => $this->member('Fulano')->getKey(),
            'description' => 'Pix',
        ]);

        $this->receipts[] = $this->fulanoReceipt;
    }
}
