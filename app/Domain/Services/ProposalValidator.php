<?php

namespace App\Domain\Services;

use App\Domain\Actions\ActionException;
use App\Domain\Actions\ActiveEntityGuard;
use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\MovementScope;
use App\Domain\Actions\MovementSelector;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Actions\ReceiptSelector;
use App\Domain\Enums\AmountMode;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\IssueCode;
use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use App\Models\Movement;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Confere uma proposta **antes** de ela virar pendência (PROJETO.md, seção 7.1): separa o que
 * **bloqueia** (erro) do que só **avisa** (alerta, o usuário decide no preview). Só lê o banco;
 * nunca grava. Uma proposta com erro não vira `PendingAction`.
 *
 * Trabalha sobre os mesmos objetos que as Actions executam (`NewMovements`, `MovementPatch`,
 * `NewReceipt`…), que já saem dos parsers da F2-01 com data, período e valor válidos (o parser recusa
 * com mensagem em português); aqui entram as regras que dependem de contexto: limites, "hoje",
 * entidades e escopo existentes, repetição recente.
 *
 * **Erros** (os mesmos que a Action recusaria na hora de gravar, com a mesma mensagem): valor abaixo
 * de R$ 0,01, quantidade de parcelas fora de 1–1000, período fora de 0001–9999, devedor/origem/
 * categoria inexistente ou arquivado, escopo que não acha lançamentos/recebimentos ativos, alteração
 * vazia, período exato em várias linhas. A Action continua revalidando tudo na gravação.
 *
 * **Alertas** (limites em `config/financeiro.php`, `rules`): data mais de `max_future_days` à frente
 * de hoje; período anterior ao mês da compra; período a mais de `warn_months_ahead` meses à frente;
 * valor acima de `high_value`; mais de `warn_installments` parcelas; possível duplicata (mesmo
 * devedor, valor, origem e data, criado há menos de `duplicate_window_minutes`).
 *
 * Detalhes de decisão:
 *  - um item com **erro** não recebe alertas (a proposta vai ser corrigida de qualquer jeito);
 *  - o alerta de **período** de uma compra parcelada olha a **primeira** parcela (onde o erro de
 *    digitação aparece); a quantidade grande tem alerta próprio;
 *  - o alerta de **valor alto** compara o valor **como foi informado** (por parcela ou total, conforme
 *    o modo): é o que o usuário digitou, e o que um zero a mais denuncia;
 *  - recebimento recebe os mesmos alertas de data, período, valor e duplicata, menos o de "período
 *    anterior ao mês da compra" (pagar uma competência passada é o normal);
 *  - uma alteração só é conferida no que ela **toca**: mudar a descrição não reacende alertas de
 *    período de um lançamento que já era assim.
 *
 * Com vários itens, cada problema leva o número do item ({@see ProposalIssue::$item}).
 */
final class ProposalValidator
{
    public function __construct(
        private readonly ActiveEntityGuard $guard,
        private readonly MovementSelector $movements,
        private readonly ReceiptSelector $receipts,
    ) {}

    // ── lançamentos ────────────────────────────────────────────────────────────

    public function createMovements(NewMovements ...$purchases): ValidationResult
    {
        if ($purchases === []) {
            return $this->single(IssueCode::NothingToDo, 'Não há nada para lançar.');
        }

        $issues = [];

        foreach ($purchases as $index => $purchase) {
            $item = count($purchases) > 1 ? $index + 1 : null;

            // Item com erro não recebe alertas: a proposta vai ser corrigida de qualquer jeito.
            $found = $this->purchaseErrors($purchase, $item);

            if ($found === []) {
                $found = $this->purchaseWarnings($purchase, $item);
            }

            array_push($issues, ...$found);
        }

        return ValidationResult::of($issues);
    }

    public function updateMovements(MovementScope $scope, MovementPatch $patch): ValidationResult
    {
        if ($patch->isEmpty()) {
            return $this->single(IssueCode::NothingToDo, 'Não há nada para alterar.');
        }

        $errors = [];

        if ($patch->has('value') && ! $patch->get('value')->isPositive()) {
            $errors[] = $this->issue(IssueCode::ValueTooSmall, $this->minimumValueMessage());
        }

        try {
            $rows = $this->movements->resolve($scope);
        } catch (ActionException $e) {
            return ValidationResult::of([...$errors, $this->issue(IssueCode::ScopeUnavailable, $e->getMessage())]);
        }

        if ($patch->has('period') && count($rows) > 1) {
            $errors[] = $this->issue(
                IssueCode::PeriodOnManyRows,
                'Para mudar o período de várias parcelas de uma vez, informe o deslocamento em meses; o período exato só vale para um lançamento.',
            );
        }

        // Só o que o patch muda: `origin(null)` e `category(null)` limpam o campo (não há o que conferir).
        $refs = [];

        foreach ([
            'member_id' => EntityKind::Member,
            'origin_id' => EntityKind::Origin,
            'category_id' => EntityKind::Category,
        ] as $field => $kind) {
            if ($patch->has($field)) {
                $refs[] = [$kind, $patch->get($field)];
            }
        }

        array_push($errors, ...$this->entityIssues($refs, null));

        if ($patch->has('shift_months')) {
            $shiftError = $this->shiftError($rows, $patch->get('shift_months'));

            if ($shiftError !== null) {
                $errors[] = $shiftError;
            }
        }

        if ($errors !== []) {
            return ValidationResult::of($errors);
        }

        return ValidationResult::of($this->movementUpdateWarnings($rows, $patch));
    }

    public function deleteMovements(MovementScope $scope): ValidationResult
    {
        try {
            $this->movements->resolve($scope);
        } catch (ActionException $e) {
            return $this->single(IssueCode::ScopeUnavailable, $e->getMessage());
        }

        return ValidationResult::of([]);
    }

    // ── recebimentos ───────────────────────────────────────────────────────────

    public function createReceipts(NewReceipt ...$receipts): ValidationResult
    {
        if ($receipts === []) {
            return $this->single(IssueCode::NothingToDo, 'Não há nenhum recebimento para registrar.');
        }

        $issues = [];

        foreach ($receipts as $index => $receipt) {
            $item = count($receipts) > 1 ? $index + 1 : null;
            $found = [];

            if (! $receipt->value->isPositive()) {
                $found[] = $this->issue(IssueCode::ValueTooSmall, $this->minimumValueMessage(), $item);
            }

            array_push($found, ...$this->entityIssues([[EntityKind::Member, $receipt->memberId]], $item));

            if ($found === []) {
                $found = $this->receiptWarnings($receipt, $item);
            }

            array_push($issues, ...$found);
        }

        return ValidationResult::of($issues);
    }

    /** @param  array<int>  $ids */
    public function updateReceipts(array $ids, ReceiptPatch $patch): ValidationResult
    {
        if ($patch->isEmpty()) {
            return $this->single(IssueCode::NothingToDo, 'Não há nada para alterar.');
        }

        $errors = [];

        if ($patch->has('value') && ! $patch->get('value')->isPositive()) {
            $errors[] = $this->issue(IssueCode::ValueTooSmall, $this->minimumValueMessage());
        }

        try {
            $this->receipts->resolve($ids);
        } catch (ActionException $e) {
            return ValidationResult::of([...$errors, $this->issue(IssueCode::ScopeUnavailable, $e->getMessage())]);
        }

        if ($patch->has('member_id')) {
            array_push($errors, ...$this->entityIssues([[EntityKind::Member, $patch->get('member_id')]], null));
        }

        if ($errors !== []) {
            return ValidationResult::of($errors);
        }

        $warnings = [];

        if ($patch->has('value') && $this->isHigh($patch->get('value'))) {
            $warnings[] = $this->issue(IssueCode::HighValue, $this->highValueMessage($patch->get('value')));
        }

        if ($patch->has('date_receipt') && $this->isTooFarAhead($patch->get('date_receipt'))) {
            $warnings[] = $this->issue(IssueCode::DateTooFarAhead, sprintf(
                'A nova data do recebimento (%s) está a mais de %d dias à frente de hoje.',
                $patch->get('date_receipt')->format('d/m/Y'),
                $this->rule('max_future_days'),
            ));
        }

        if ($patch->has('period') && $this->isPeriodTooFarAhead($patch->get('period'))) {
            $warnings[] = $this->issue(IssueCode::PeriodTooFarAhead, $this->periodTooFarMessage($patch->get('period'), 'O novo período'));
        }

        return ValidationResult::of($warnings);
    }

    /** @param  array<int>  $ids */
    public function deleteReceipts(array $ids): ValidationResult
    {
        try {
            $this->receipts->resolve($ids);
        } catch (ActionException $e) {
            return $this->single(IssueCode::ScopeUnavailable, $e->getMessage());
        }

        return ValidationResult::of([]);
    }

    // ── compra nova: erros e alertas ───────────────────────────────────────────

    /** @return list<ProposalIssue> */
    private function purchaseErrors(NewMovements $purchase, ?int $item): array
    {
        $errors = [];

        if ($purchase->quantity < NewMovements::MIN_QUANTITY || $purchase->quantity > NewMovements::MAX_QUANTITY) {
            // Sem quantidade válida não há como calcular as parcelas: o resto dos números fica de fora.
            $errors[] = $this->issue(IssueCode::QuantityOutOfRange, sprintf(
                'A quantidade de parcelas deve ficar entre %d e %d (veio %d).',
                NewMovements::MIN_QUANTITY,
                NewMovements::MAX_QUANTITY,
                $purchase->quantity,
            ), $item);
        } else {
            // Em qualquer modo a menor parcela é a primeira (a última absorve a sobra).
            if (! $purchase->installmentValues()[0]->isPositive()) {
                $errors[] = $this->issue(IssueCode::ValueTooSmall, $this->tooSmallMessage($purchase), $item);
            }

            try {
                $purchase->firstPeriod->addMonths($purchase->quantity - 1);
            } catch (ParseException) {
                $errors[] = $this->issue(IssueCode::PeriodOutOfRange, sprintf(
                    'Com %d parcelas a partir de %s, o período da última sairia do intervalo de anos permitido (0001 a 9999).',
                    $purchase->quantity,
                    $purchase->firstPeriod->label(),
                ), $item);
            }
        }

        array_push($errors, ...$this->entityIssues([
            [EntityKind::Member, $purchase->memberId],
            [EntityKind::Origin, $purchase->originId],
            [EntityKind::Category, $purchase->categoryId],
        ], $item));

        return $errors;
    }

    /** @return list<ProposalIssue> */
    private function purchaseWarnings(NewMovements $purchase, ?int $item): array
    {
        $warnings = [];

        if ($purchase->quantity > $this->rule('warn_installments')) {
            $warnings[] = $this->issue(IssueCode::ManyInstallments, sprintf(
                'São %d parcelas (acima de %d): confira a quantidade.',
                $purchase->quantity,
                $this->rule('warn_installments'),
            ), $item);
        }

        if ($this->isTooFarAhead($purchase->dateBuy)) {
            $warnings[] = $this->issue(IssueCode::DateTooFarAhead, sprintf(
                'A data da compra (%s) está a mais de %d dias à frente de hoje.',
                $purchase->dateBuy->format('d/m/Y'),
                $this->rule('max_future_days'),
            ), $item);
        }

        $purchaseMonth = Period::fromDate($purchase->dateBuy);

        if ($purchase->firstPeriod->isBefore($purchaseMonth)) {
            $warnings[] = $this->issue(IssueCode::PeriodBeforePurchase, sprintf(
                'O período (%s) é anterior ao mês da compra (%s).',
                $purchase->firstPeriod->label(),
                $purchaseMonth->label(),
            ), $item);
        }

        if ($this->isPeriodTooFarAhead($purchase->firstPeriod)) {
            $warnings[] = $this->issue(IssueCode::PeriodTooFarAhead, $this->periodTooFarMessage($purchase->firstPeriod, 'O período'), $item);
        }

        if ($this->isHigh($purchase->amount)) {
            $warnings[] = $this->issue(IssueCode::HighValue, $this->highValueMessage($purchase->amount, match (true) {
                $purchase->mode === AmountMode::Total => 'no total',
                $purchase->quantity > 1 => 'por parcela',
                default => null,
            }), $item);
        }

        if ($this->movementLooksDuplicated($purchase)) {
            $warnings[] = $this->issue(IssueCode::PossibleDuplicate, sprintf(
                'Parece repetido: já existe um lançamento com o mesmo devedor, valor, origem e data criado há menos de %d minutos.',
                $this->rule('duplicate_window_minutes'),
            ), $item);
        }

        return $warnings;
    }

    private function movementLooksDuplicated(NewMovements $purchase): bool
    {
        return Movement::query()
            ->where('member_id', $purchase->memberId)
            ->when(
                $purchase->originId === null,
                fn ($query) => $query->whereNull('origin_id'),
                fn ($query) => $query->where('origin_id', $purchase->originId),
            )
            ->where('value', $purchase->installmentValues()[0]->amount())
            ->whereDate('date_buy', $purchase->dateBuy->toDateString())
            ->where('created_at', '>=', $this->now()->subMinutes($this->rule('duplicate_window_minutes')))
            ->exists();
    }

    // ── alteração de lançamentos: o que ela toca ───────────────────────────────

    /**
     * @param  list<Movement>  $rows
     */
    private function shiftError(array $rows, int $months): ?ProposalIssue
    {
        foreach ($rows as $row) {
            try {
                Period::parse((string) $row->period)->addMonths($months);
            } catch (ParseException) {
                return $this->issue(IssueCode::PeriodOutOfRange, sprintf(
                    'Não dá para deslocar %+d mês(es) o período do lançamento #%d (%s): sairia do intervalo permitido.',
                    $months,
                    $row->id,
                    $row->period,
                ));
            }
        }

        return null;
    }

    /**
     * @param  list<Movement>  $rows
     * @return list<ProposalIssue>
     */
    private function movementUpdateWarnings(array $rows, MovementPatch $patch): array
    {
        $warnings = [];

        if ($patch->has('value') && $this->isHigh($patch->get('value'))) {
            $warnings[] = $this->issue(IssueCode::HighValue, $this->highValueMessage($patch->get('value')));
        }

        if ($patch->has('date_buy') && $this->isTooFarAhead($patch->get('date_buy'))) {
            $warnings[] = $this->issue(IssueCode::DateTooFarAhead, sprintf(
                'A nova data da compra (%s) está a mais de %d dias à frente de hoje.',
                $patch->get('date_buy')->format('d/m/Y'),
                $this->rule('max_future_days'),
            ));
        }

        $touchesPeriod = $patch->has('period') || $patch->has('shift_months');

        if (! $touchesPeriod && ! $patch->has('date_buy')) {
            return $warnings;
        }

        $beforePurchase = [];
        $tooFar = [];

        foreach ($rows as $row) {
            $period = $this->resultingPeriod($row, $patch);

            if ($period === null) {
                continue;
            }

            $date = $patch->has('date_buy') ? $patch->get('date_buy') : $row->date_buy;

            if ($date !== null && $period->isBefore(Period::fromDate($date))) {
                $beforePurchase[] = [$row, $period, Period::fromDate($date)];
            }

            if ($touchesPeriod && $this->isPeriodTooFarAhead($period)) {
                $tooFar[] = [$row, $period];
            }
        }

        if ($beforePurchase !== []) {
            [$row, $period, $month] = $beforePurchase[0];

            $warnings[] = $this->issue(IssueCode::PeriodBeforePurchase, count($beforePurchase) === 1
                ? sprintf('O período do lançamento #%d (%s) ficaria anterior ao mês da compra (%s).', $row->id, $period->label(), $month->label())
                : sprintf(
                    'O período de %d lançamentos ficaria anterior ao mês da compra (o primeiro: #%d, %s antes de %s).',
                    count($beforePurchase),
                    $row->id,
                    $period->label(),
                    $month->label(),
                ));
        }

        if ($tooFar !== []) {
            [$row, $period] = $tooFar[0];

            $warnings[] = $this->issue(IssueCode::PeriodTooFarAhead, count($tooFar) === 1
                ? sprintf('O período do lançamento #%d (%s) ficaria a mais de %d meses à frente.', $row->id, $period->label(), $this->rule('warn_months_ahead'))
                : sprintf(
                    'O período de %d lançamentos ficaria a mais de %d meses à frente (o primeiro: #%d, %s).',
                    count($tooFar),
                    $this->rule('warn_months_ahead'),
                    $row->id,
                    $period->label(),
                ));
        }

        return $warnings;
    }

    /** O período da linha depois da alteração; `null` se o dela não dá para ler (legado). */
    private function resultingPeriod(Movement $row, MovementPatch $patch): ?Period
    {
        if ($patch->has('period')) {
            return $patch->get('period');
        }

        $current = Period::tryParse((string) $row->period);

        if ($current === null || ! $patch->has('shift_months')) {
            return $current;
        }

        try {
            return $current->addMonths($patch->get('shift_months'));
        } catch (ParseException) {
            return null; // já recusado em shiftError()
        }
    }

    // ── recebimento novo: alertas ──────────────────────────────────────────────

    /** @return list<ProposalIssue> */
    private function receiptWarnings(NewReceipt $receipt, ?int $item): array
    {
        $warnings = [];

        if ($this->isTooFarAhead($receipt->dateReceipt)) {
            $warnings[] = $this->issue(IssueCode::DateTooFarAhead, sprintf(
                'A data do recebimento (%s) está a mais de %d dias à frente de hoje.',
                $receipt->dateReceipt->format('d/m/Y'),
                $this->rule('max_future_days'),
            ), $item);
        }

        if ($this->isPeriodTooFarAhead($receipt->period)) {
            $warnings[] = $this->issue(IssueCode::PeriodTooFarAhead, $this->periodTooFarMessage($receipt->period, 'O período'), $item);
        }

        if ($this->isHigh($receipt->value)) {
            $warnings[] = $this->issue(IssueCode::HighValue, $this->highValueMessage($receipt->value), $item);
        }

        if ($this->receiptLooksDuplicated($receipt)) {
            $warnings[] = $this->issue(IssueCode::PossibleDuplicate, sprintf(
                'Parece repetido: já existe um recebimento com o mesmo devedor, valor, competência e data criado há menos de %d minutos.',
                $this->rule('duplicate_window_minutes'),
            ), $item);
        }

        return $warnings;
    }

    private function receiptLooksDuplicated(NewReceipt $receipt): bool
    {
        return Receipt::query()
            ->where('member_id', $receipt->memberId)
            ->where('value', $receipt->value->amount())
            ->where('period', $receipt->period->value())
            ->whereDate('date_receipt', $receipt->dateReceipt->toDateString())
            ->where('created_at', '>=', $this->now()->subMinutes($this->rule('duplicate_window_minutes')))
            ->exists();
    }

    // ── regras de limite ───────────────────────────────────────────────────────

    /** Mais de `max_future_days` dias à frente de hoje (compara só o dia, no fuso do app). */
    private function isTooFarAhead(CarbonInterface $date): bool
    {
        return $date->toDateString() > $this->now()->addDays($this->rule('max_future_days'))->toDateString();
    }

    private function isPeriodTooFarAhead(Period $period): bool
    {
        return Period::fromDate($this->now())->monthsUntil($period) > $this->rule('warn_months_ahead');
    }

    /** Agora, no fuso do app. Via `now()` do Laravel, que os testes congelam com `travelTo`. */
    private function now(): CarbonImmutable
    {
        return now()->toImmutable();
    }

    private function isHigh(Money $value): bool
    {
        return $value->compare(Money::of((string) config('financeiro.rules.high_value'))) > 0;
    }

    private function rule(string $key): int
    {
        return (int) config("financeiro.rules.{$key}");
    }

    // ── mensagens e peças ──────────────────────────────────────────────────────

    private function minimumValueMessage(): string
    {
        return 'O valor precisa ser de pelo menos '.Money::of('0.01')->format().'.';
    }

    private function tooSmallMessage(NewMovements $purchase): string
    {
        if ($purchase->quantity > 1 && $purchase->amount->isPositive()) {
            return sprintf(
                '%s em %dx deixaria menos de %s por parcela.',
                $purchase->amount->format(),
                $purchase->quantity,
                Money::of('0.01')->format(),
            );
        }

        return $this->minimumValueMessage();
    }

    private function highValueMessage(Money $value, ?string $how = null): string
    {
        return sprintf(
            'O valor informado (%s%s) passa de %s.',
            $value->format(),
            $how === null ? '' : " {$how}",
            Money::of((string) config('financeiro.rules.high_value'))->format(),
        );
    }

    private function periodTooFarMessage(Period $period, string $subject): string
    {
        return sprintf('%s (%s) está a mais de %d meses à frente.', $subject, $period->label(), $this->rule('warn_months_ahead'));
    }

    /**
     * Cada referência é conferida com o {@see ActiveEntityGuard} da gravação: mesma regra, mesma
     * mensagem. `null` é ignorado (origem e categoria são opcionais).
     *
     * @param  list<array{EntityKind, int|null}>  $refs
     * @return list<ProposalIssue>
     */
    private function entityIssues(array $refs, ?int $item): array
    {
        $issues = [];

        foreach ($refs as [$kind, $id]) {
            try {
                $this->guard->assertActive($kind, [$id]);
            } catch (ActionException $e) {
                $issues[] = $this->issue(IssueCode::EntityUnavailable, $e->getMessage(), $item);
            }
        }

        return $issues;
    }

    private function single(IssueCode $code, string $message): ValidationResult
    {
        return ValidationResult::of([$this->issue($code, $message)]);
    }

    private function issue(IssueCode $code, string $message, ?int $item = null): ProposalIssue
    {
        return new ProposalIssue($code, $message, $item);
    }
}
