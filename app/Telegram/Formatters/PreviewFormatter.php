<?php

namespace App\Telegram\Formatters;

use App\Domain\Actions\MovementPatch;
use App\Domain\Actions\NewMovements;
use App\Domain\Actions\NewReceipt;
use App\Domain\Actions\ReceiptPatch;
use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\PendingType;
use App\Domain\Enums\UndoOperation;
use App\Domain\Proposals\ArchiveEntityProposal;
use App\Domain\Proposals\CreateEntityProposal;
use App\Domain\Proposals\CreateMovementsProposal;
use App\Domain\Proposals\CreateReceiptsProposal;
use App\Domain\Proposals\DeleteMovementsProposal;
use App\Domain\Proposals\DeleteReceiptsProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RenameEntityProposal;
use App\Domain\Proposals\UnarchiveEntityProposal;
use App\Domain\Proposals\UndoProposal;
use App\Domain\Proposals\UpdateMovementsProposal;
use App\Domain\Proposals\UpdateReceiptsProposal;
use App\Domain\Services\UndoPlanner;
use App\Domain\Services\UndoStep;
use App\Domain\Services\ValidationResult;
use App\Domain\Support\Money;
use App\Domain\Support\ParseException;
use App\Domain\Support\Period;
use App\Models\Movement;
use App\Models\PendingAction;
use App\Models\Receipt;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Monta o preview de uma proposta (PROJETO.md, 4.1, item 7): o texto que o usuário lê antes de
 * clicar em ✅. ⚠️ Sai **da proposta e do banco**, nunca do texto do modelo de IA: o que aparece é
 * exatamente o que será gravado.
 *
 * Formato (HTML do Telegram): título, os dados que valem para todas as linhas (devedor, origem…),
 * **uma tabela em `<pre>`** com as linhas que serão gravadas ou atingidas, o resumo (total, "vai
 * mudar") e os alertas da validação. Valores em `R$ 1.250,50`, datas em `10/12/2026` e competências
 * em `02/2027`. Tudo que veio do banco ou do usuário passa por {@see PreviewText::escape()}.
 *
 * Cabe em {@see PreviewDocument::LIMIT} caracteres: se a tabela for grande, mostra as primeiras e as
 * últimas linhas e o {@see Preview} traz as páginas completas para o botão "ver todas".
 *
 * Os alertas vêm de `PendingActionService::revalidate()` (eles não ficam gravados no payload).
 */
final class PreviewFormatter
{
    /** Quantos erros/alertas a mensagem mostra; o resto fica no "ver todas". */
    public const MAX_NOTES = 6;

    /** Nome ou descrição numa linha só: até 80 caracteres e até 120 já escapados (`<` vira `&lt;`). */
    public const VALUE_LENGTH = 80;

    public const VALUE_HTML = 120;

    /** Um erro ou alerta: até 160 caracteres e até 200 já escapados. */
    public const NOTE_LENGTH = 160;

    public const NOTE_HTML = 200;

    public function format(Proposal $proposal, ValidationResult $validation): Preview
    {
        $names = new PreviewNames;

        $body = match (true) {
            $proposal instanceof CreateMovementsProposal => $this->createMovements($proposal, $names),
            $proposal instanceof UpdateMovementsProposal => $this->updateMovements($proposal, $names),
            $proposal instanceof DeleteMovementsProposal => $this->deleteMovements($proposal, $names),
            $proposal instanceof CreateReceiptsProposal => $this->createReceipts($proposal, $names),
            $proposal instanceof UpdateReceiptsProposal => $this->updateReceipts($proposal, $names),
            $proposal instanceof DeleteReceiptsProposal => $this->deleteReceipts($proposal, $names),
            $proposal instanceof CreateEntityProposal => $this->createEntity($proposal, $names),
            $proposal instanceof RenameEntityProposal => $this->renameEntity($proposal, $names),
            $proposal instanceof ArchiveEntityProposal => $this->archiveEntity($proposal, $names),
            $proposal instanceof UnarchiveEntityProposal => $this->unarchiveEntity($proposal, $names),
            $proposal instanceof UndoProposal => $this->undo($proposal, $names),
            default => throw new LogicException('Proposta sem preview: '.$proposal::class),
        };

        [$notes, $fullNotes] = $this->notes($validation);

        $head = [$body->title];

        if ($body->details !== []) {
            $head = [...$head, '', ...$body->details];
        }

        if ($body->table !== null) {
            $head[] = '';
        }

        $document = new PreviewDocument(
            $head,
            $body->table->header ?? '',
            $body->table->lines ?? [],
            [...$body->summary, ...$notes],
            $fullNotes === null ? null : [...$body->summary, ...$fullNotes],
        );

        return $document->build($validation->isValid());
    }

    /**
     * A mensagem de quando o pedido **não virou proposta** (`ProposalResult` sem pendência): os erros
     * em lista, para o usuário corrigir e pedir de novo.
     */
    public function errors(ValidationResult $validation): string
    {
        $messages = $validation->errorMessages();
        $lines = ['⛔ <b>Não consegui preparar esse pedido</b>', ''];

        foreach (array_slice($messages, 0, self::MAX_NOTES) as $message) {
            $lines[] = '• '.PreviewText::html($message, self::NOTE_LENGTH, self::NOTE_HTML);
        }

        if (count($messages) > self::MAX_NOTES) {
            $lines[] = '• … e mais '.(count($messages) - self::MAX_NOTES);
        }

        return implode("\n", $lines);
    }

    // ---------------------------------------------------------------- lançamentos

    private function createMovements(CreateMovementsProposal $proposal, PreviewNames $names): PreviewBody
    {
        $purchases = $proposal->purchases;

        $names->load(EntityKind::Member, ...array_map(fn (NewMovements $p): int => $p->memberId, $purchases));
        $names->load(EntityKind::Origin, ...array_map(fn (NewMovements $p): ?int => $p->originId, $purchases));
        $names->load(EntityKind::Category, ...array_map(fn (NewMovements $p): ?int => $p->categoryId, $purchases));

        $rows = [];
        $values = [];

        foreach ($purchases as $purchase) {
            $common = [
                'member' => $names->label(EntityKind::Member, $purchase->memberId),
                'origin' => $names->label(EntityKind::Origin, $purchase->originId),
                'category' => $names->label(EntityKind::Category, $purchase->categoryId),
                'date' => $purchase->dateBuy->format('d/m/Y'),
                'description' => $this->clean($purchase->description),
            ];

            foreach ($purchase->installmentValues() as $index => $value) {
                $rows[] = [
                    'installment' => ($index + 1).'/'.$purchase->quantity,
                    'period' => $this->period($purchase->firstPeriod, $index),
                    'value' => $value->format(),
                ] + $common;
                $values[] = $value;
            }
        }

        $table = PreviewTable::layout($this->movementColumns(), $rows);
        $total = $this->sum($values);

        if (count($purchases) === 1) {
            $first = $values[0] ?? Money::zero();
            $last = $values[count($values) - 1] ?? Money::zero();

            $summary = count($values) <= 1
                ? '<b>Total:</b> '.$total->format()
                : 'Por parcela: '.$first->format().($first->equals($last) ? '' : ' (a última: '.$last->format().')')
                    .' · <b>Total:</b> '.$total->format();
        } else {
            $summary = count($purchases).' compras · '.count($values).' parcelas · <b>Total:</b> '.$total->format();
        }

        return new PreviewBody(
            '🧾 <b>Lançar '.($this->plural(count($purchases), 'compra', 'compras', false)).'</b>',
            $this->hoisted($table),
            $table,
            [$summary],
        );
    }

    private function updateMovements(UpdateMovementsProposal $proposal, PreviewNames $names): PreviewBody
    {
        [$rows, $values] = $this->existingMovements($proposal->ids, $names);
        $table = PreviewTable::layout($this->movementColumns(), $rows);

        $total = '<b>Total:</b> '.$this->sum($values)->format();

        if ($proposal->patch->has('value') && $values !== []) {
            /** @var Money $new */
            $new = $proposal->patch->get('value');
            $total .= ' → '.$this->sum(array_fill(0, count($values), $new))->format();
        }

        return new PreviewBody(
            '✏️ <b>Alterar '.$this->plural(count($proposal->ids), 'lançamento', 'lançamentos').'</b>',
            $this->hoisted($table),
            $table,
            [$total, '', '<b>Vai mudar:</b>', ...$this->movementChanges($proposal->patch, $names)],
        );
    }

    private function deleteMovements(DeleteMovementsProposal $proposal, PreviewNames $names): PreviewBody
    {
        [$rows, $values] = $this->existingMovements($proposal->ids, $names);
        $table = PreviewTable::layout($this->movementColumns(), $rows);

        return new PreviewBody(
            '🗑️ <b>Apagar '.$this->plural(count($proposal->ids), 'lançamento', 'lançamentos').'</b>',
            $this->hoisted($table),
            $table,
            ['<b>Total:</b> '.$this->sum($values)->format()],
        );
    }

    /** @return list<PreviewColumn> */
    private function movementColumns(): array
    {
        return [
            new PreviewColumn('installment', 'Parc.'),
            new PreviewColumn('period', 'Período'),
            new PreviewColumn('value', 'Valor', right: true),
            new PreviewColumn('member', 'Devedor', hoist: true, max: 14),
            new PreviewColumn('origin', 'Origem', hoist: true, max: 14),
            new PreviewColumn('category', 'Categoria', hoist: true, max: 14),
            new PreviewColumn('date', 'Compra', hoist: true),
            new PreviewColumn('description', 'Descrição', hoist: true, max: 20),
        ];
    }

    /**
     * Os lançamentos que a proposta atinge, na ordem dos IDs. ID que não existe (mais) vira uma linha
     * "#12 · não encontrado" para o usuário ver que há algo errado, em vez de sumir da lista.
     *
     * @param  list<int>  $ids
     * @return array{0: list<array<string, ?string>>, 1: list<Money>}
     */
    private function existingMovements(array $ids, PreviewNames $names): array
    {
        $found = Movement::query()->whereIn('id', $ids)->get()->keyBy('id');

        $names->load(EntityKind::Member, ...$found->pluck('member_id')->values()->all());
        $names->load(EntityKind::Origin, ...$found->pluck('origin_id')->values()->all());
        $names->load(EntityKind::Category, ...$found->pluck('category_id')->values()->all());

        $rows = [];
        $values = [];

        foreach ($ids as $id) {
            /** @var Movement|null $movement */
            $movement = $found->get($id);

            if ($movement === null) {
                $rows[] = ['installment' => "#{$id}", 'period' => 'não encontrado', 'value' => null];

                continue;
            }

            $value = Money::of((string) $movement->value);
            $rows[] = [
                'installment' => $movement->installment ?? '—',
                'period' => Period::tryParse($movement->period)?->label() ?? $movement->period,
                'value' => $value->format(),
                'member' => $names->label(EntityKind::Member, $movement->member_id),
                'origin' => $names->label(EntityKind::Origin, $movement->origin_id),
                'category' => $names->label(EntityKind::Category, $movement->category_id),
                'date' => $movement->date_buy->format('d/m/Y'),
                'description' => $this->clean($movement->description),
            ];
            $values[] = $value;
        }

        return [$rows, $values];
    }

    /** @return list<string> */
    private function movementChanges(MovementPatch $patch, PreviewNames $names): array
    {
        $names->load(EntityKind::Member, $patch->has('member_id') ? (int) $patch->get('member_id') : null);
        $names->load(EntityKind::Origin, $patch->has('origin_id') && $patch->get('origin_id') !== null ? (int) $patch->get('origin_id') : null);
        $names->load(EntityKind::Category, $patch->has('category_id') && $patch->get('category_id') !== null ? (int) $patch->get('category_id') : null);

        $lines = [];

        if ($patch->has('value')) {
            /** @var Money $value */
            $value = $patch->get('value');
            $lines[] = $this->change('Valor por parcela', $value->format());
        }

        if ($patch->has('date_buy')) {
            /** @var CarbonImmutable $date */
            $date = $patch->get('date_buy');
            $lines[] = $this->change('Data da compra', $date->format('d/m/Y'));
        }

        if ($patch->has('period')) {
            /** @var Period $period */
            $period = $patch->get('period');
            $lines[] = $this->change('Período', $period->label());
        }

        if ($patch->has('shift_months')) {
            $lines[] = $this->change('Período', $this->shift((int) $patch->get('shift_months')));
        }

        if ($patch->has('member_id')) {
            $lines[] = $this->change('Devedor', (string) $names->label(EntityKind::Member, (int) $patch->get('member_id')));
        }

        if ($patch->has('origin_id')) {
            $lines[] = $this->change('Origem', $this->entityOrNone($names, EntityKind::Origin, $patch->get('origin_id')));
        }

        if ($patch->has('category_id')) {
            $lines[] = $this->change('Categoria', $this->entityOrNone($names, EntityKind::Category, $patch->get('category_id')));
        }

        if ($patch->has('description')) {
            $lines[] = $this->change('Descrição', $this->descriptionOrNone($patch->get('description')));
        }

        return $lines === [] ? ['• Nada para alterar.'] : $lines;
    }

    // --------------------------------------------------------------- recebimentos

    private function createReceipts(CreateReceiptsProposal $proposal, PreviewNames $names): PreviewBody
    {
        $names->load(EntityKind::Member, ...array_map(fn (NewReceipt $r): int => $r->memberId, $proposal->receipts));

        $rows = [];
        $values = [];

        foreach ($proposal->receipts as $receipt) {
            $rows[] = [
                'period' => $receipt->period->label(),
                'value' => $receipt->value->format(),
                'member' => $names->label(EntityKind::Member, $receipt->memberId),
                'date' => $receipt->dateReceipt->format('d/m/Y'),
                'description' => $this->clean($receipt->description),
            ];
            $values[] = $receipt->value;
        }

        $table = PreviewTable::layout($this->receiptColumns(), $rows);
        $count = count($values);

        return new PreviewBody(
            '💰 <b>Registrar '.$this->plural($count, 'recebimento', 'recebimentos', false).'</b>',
            $this->hoisted($table),
            $table,
            [$this->receiptTotal($count, $values)],
        );
    }

    private function updateReceipts(UpdateReceiptsProposal $proposal, PreviewNames $names): PreviewBody
    {
        [$rows, $values] = $this->existingReceipts($proposal->ids, $names);
        $table = PreviewTable::layout($this->receiptColumns(), $rows);

        $total = '<b>Total:</b> '.$this->sum($values)->format();

        if ($proposal->patch->has('value') && $values !== []) {
            /** @var Money $new */
            $new = $proposal->patch->get('value');
            $total .= ' → '.$this->sum(array_fill(0, count($values), $new))->format();
        }

        return new PreviewBody(
            '✏️ <b>Alterar '.$this->plural(count($proposal->ids), 'recebimento', 'recebimentos').'</b>',
            $this->hoisted($table),
            $table,
            [$total, '', '<b>Vai mudar:</b>', ...$this->receiptChanges($proposal->patch, $names)],
        );
    }

    private function deleteReceipts(DeleteReceiptsProposal $proposal, PreviewNames $names): PreviewBody
    {
        [$rows, $values] = $this->existingReceipts($proposal->ids, $names);
        $table = PreviewTable::layout($this->receiptColumns(), $rows);

        return new PreviewBody(
            '🗑️ <b>Apagar '.$this->plural(count($proposal->ids), 'recebimento', 'recebimentos').'</b>',
            $this->hoisted($table),
            $table,
            ['<b>Total:</b> '.$this->sum($values)->format()],
        );
    }

    /** @return list<PreviewColumn> */
    private function receiptColumns(): array
    {
        return [
            new PreviewColumn('period', 'Período'),
            new PreviewColumn('value', 'Valor', right: true),
            new PreviewColumn('member', 'Devedor', hoist: true, max: 14),
            new PreviewColumn('date', 'Recebido em', hoist: true),
            new PreviewColumn('description', 'Descrição', hoist: true, max: 20),
        ];
    }

    /** @param  list<Money>  $values */
    private function receiptTotal(int $count, array $values): string
    {
        $total = '<b>Total:</b> '.$this->sum($values)->format();

        return $count === 1 ? $total : "{$count} recebimentos · {$total}";
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: list<array<string, ?string>>, 1: list<Money>}
     */
    private function existingReceipts(array $ids, PreviewNames $names): array
    {
        $found = Receipt::query()->whereIn('id', $ids)->get()->keyBy('id');

        $names->load(EntityKind::Member, ...$found->pluck('member_id')->values()->all());

        $rows = [];
        $values = [];

        foreach ($ids as $id) {
            /** @var Receipt|null $receipt */
            $receipt = $found->get($id);

            if ($receipt === null) {
                $rows[] = ['period' => 'não encontrado', 'value' => null];

                continue;
            }

            $value = Money::of((string) $receipt->value);
            $rows[] = [
                'period' => Period::tryParse($receipt->period)?->label() ?? $receipt->period,
                'value' => $value->format(),
                'member' => $names->label(EntityKind::Member, $receipt->member_id),
                'date' => $receipt->date_receipt->format('d/m/Y'),
                'description' => $this->clean($receipt->description),
            ];
            $values[] = $value;
        }

        return [$rows, $values];
    }

    /** @return list<string> */
    private function receiptChanges(ReceiptPatch $patch, PreviewNames $names): array
    {
        $names->load(EntityKind::Member, $patch->has('member_id') ? (int) $patch->get('member_id') : null);

        $lines = [];

        if ($patch->has('value')) {
            /** @var Money $value */
            $value = $patch->get('value');
            $lines[] = $this->change('Valor', $value->format());
        }

        if ($patch->has('date_receipt')) {
            /** @var CarbonImmutable $date */
            $date = $patch->get('date_receipt');
            $lines[] = $this->change('Recebido em', $date->format('d/m/Y'));
        }

        if ($patch->has('period')) {
            /** @var Period $period */
            $period = $patch->get('period');
            $lines[] = $this->change('Período', $period->label());
        }

        if ($patch->has('member_id')) {
            $lines[] = $this->change('Devedor', (string) $names->label(EntityKind::Member, (int) $patch->get('member_id')));
        }

        if ($patch->has('description')) {
            $lines[] = $this->change('Descrição', $this->descriptionOrNone($patch->get('description')));
        }

        return $lines === [] ? ['• Nada para alterar.'] : $lines;
    }

    // ------------------------------------------------------------------ entidades

    private function createEntity(CreateEntityProposal $proposal, PreviewNames $names): PreviewBody
    {
        $entity = $proposal->entity;
        $lines = [$this->line('Nome', $entity->name)];

        if ($entity->kind->hasAliases() && $entity->aliases !== []) {
            $lines[] = $this->line('Apelidos', implode(', ', $entity->aliases));
        }

        if ($entity->kind === EntityKind::Origin) {
            $lines[] = $this->line('Tipo', $entity->originKind->label());

            if ($entity->payday !== null) {
                $lines[] = $this->line('Vencimento', 'dia '.$entity->payday);
            }

            if ($entity->memberId !== null) {
                $names->load(EntityKind::Member, $entity->memberId);
                $lines[] = $this->line('Titular', (string) $names->label(EntityKind::Member, $entity->memberId));
            }
        }

        return new PreviewBody('➕ <b>Cadastrar '.$entity->kind->label().'</b>', $lines);
    }

    private function renameEntity(RenameEntityProposal $proposal, PreviewNames $names): PreviewBody
    {
        $names->load($proposal->kind, $proposal->id);

        return new PreviewBody(
            '✏️ <b>Renomear '.$proposal->kind->label().'</b>',
            [
                $this->line('De', (string) $names->label($proposal->kind, $proposal->id)),
                $this->line('Para', $proposal->name),
            ],
        );
    }

    private function archiveEntity(ArchiveEntityProposal $proposal, PreviewNames $names): PreviewBody
    {
        $names->load($proposal->kind, $proposal->id);

        return new PreviewBody(
            '📦 <b>Arquivar '.$proposal->kind->label().'</b>',
            [
                $this->line('Nome', (string) $names->label($proposal->kind, $proposal->id)),
                'Deixa de aparecer nas escolhas; o histórico continua.',
            ],
        );
    }

    private function unarchiveEntity(UnarchiveEntityProposal $proposal, PreviewNames $names): PreviewBody
    {
        $names->load($proposal->kind, $proposal->id);

        return new PreviewBody(
            '📤 <b>Desarquivar '.$proposal->kind->label().'</b>',
            [
                $this->line('Nome', (string) $names->label($proposal->kind, $proposal->id)),
                'Volta a aparecer nas escolhas.',
            ],
        );
    }

    // -------------------------------------------------------------------- desfazer

    /** Quantas linhas "Vai voltar" o preview lista antes do "… e mais N". */
    private const MAX_UNDO_CHANGES = 6;

    /**
     * O preview do `/desfazer` (F2-09): qual ação será desfeita e quando foi confirmada, e uma tabela
     * com o que acontece em cada linha. Tudo sai do plano do {@see UndoPlanner} (o mesmo que confere o
     * desfazer na hora de gravar), nunca do texto de ninguém. Plano recusado (ação já desfeita,
     * linha que mudou…) vem sem tabela: os motivos aparecem no bloco "⛔ Não dá para confirmar".
     */
    private function undo(UndoProposal $proposal, PreviewNames $names): PreviewBody
    {
        $plan = app(UndoPlanner::class)->plan($proposal);

        $title = '↩️ <b>Desfazer a última ação</b>';
        $details = $plan->target === null ? [] : [$this->line('Ação', $this->undoTarget($plan->target))];

        if ($plan->steps === []) {
            return new PreviewBody($title, $details);
        }

        $reverts = array_values(array_filter($plan->steps, fn (UndoStep $step): bool => $step->operation === UndoOperation::Revert));
        $this->loadUndoNames($names, $reverts);

        $rows = [];
        $values = [];

        foreach ($plan->steps as $step) {
            $rows[] = [
                'op' => $this->undoOperation($step->operation),
                'subject' => $this->undoSubject($step->subject),
                'id' => "#{$step->id}",
                'detail' => $this->undoDetail($step),
            ];

            if ($step->subject->usesSoftDeletes() && $step->operation !== UndoOperation::Revert) {
                $values[] = Money::of((string) ($this->undoShownState($step)['value'] ?? '0'));
            }
        }

        $table = PreviewTable::layout([
            new PreviewColumn('op', 'Fazer', hoist: true),
            new PreviewColumn('subject', 'Tipo', hoist: true),
            new PreviewColumn('id', 'ID'),
            new PreviewColumn('detail', 'Resumo', max: 34),
        ], $rows);

        $count = $this->plural(count($plan->steps), 'linha', 'linhas');
        $summary = [$values === [] ? "<b>Linhas:</b> {$count}" : '<b>Total:</b> '.$this->sum($values)->format()." · {$count}"];

        if ($reverts !== []) {
            $listed = array_slice($reverts, 0, self::MAX_UNDO_CHANGES);
            $summary = [...$summary, '', '<b>Vai voltar:</b>', ...array_map(fn (UndoStep $step): string => $this->undoChanges($step, $names), $listed)];

            if (count($reverts) > count($listed)) {
                $summary[] = '• … e mais '.(count($reverts) - count($listed));
            }
        }

        return new PreviewBody($title, [...$details, ...$this->hoisted($table)], $table, $summary);
    }

    /** "Lançamentos gravados · 10/12/2026 14:32": o que a ação alvo fez e quando foi confirmada. */
    private function undoTarget(PendingAction $target): string
    {
        $what = match ($target->type) {
            PendingType::CreateMovements => 'Lançamentos gravados',
            PendingType::UpdateMovements => 'Lançamentos alterados',
            PendingType::DeleteMovements => 'Lançamentos apagados',
            PendingType::CreateReceipts => 'Recebimentos registrados',
            PendingType::UpdateReceipts => 'Recebimentos alterados',
            PendingType::DeleteReceipts => 'Recebimentos apagados',
            PendingType::CreateEntity => 'Cadastro',
            PendingType::RenameEntity => 'Renomeação',
            PendingType::ArchiveEntity => 'Arquivamento',
            PendingType::UnarchiveEntity => 'Desarquivamento',
            PendingType::Undo => 'Desfazer',
        };

        $when = ($target->executed_at ?? $target->created_at)?->format('d/m/Y H:i');

        return $when === null ? $what : "{$what} · {$when}";
    }

    private function undoOperation(UndoOperation $operation): string
    {
        return match ($operation) {
            UndoOperation::Remove => 'Apagar',
            UndoOperation::Restore => 'Restaurar',
            UndoOperation::Revert => 'Voltar',
            UndoOperation::Archive => 'Arquivar',
            UndoOperation::Unarchive => 'Desarquivar',
            UndoOperation::Rename => 'Renomear',
        };
    }

    private function undoSubject(AuditSubject $subject): string
    {
        return match ($subject) {
            AuditSubject::Movement => 'Lançamento',
            AuditSubject::Receipt => 'Recebimento',
            AuditSubject::Member => 'Devedor',
            AuditSubject::Origin => 'Origem',
            AuditSubject::Category => 'Categoria',
            AuditSubject::User => 'Usuário',
        };
    }

    /**
     * O estado da linha que o usuário reconhece no resumo: o que será restaurado (`before`) ou o que
     * está lá agora (`after`: o que a ação criou ou deixou).
     *
     * @return array<string, mixed>
     */
    private function undoShownState(UndoStep $step): array
    {
        return ($step->operation === UndoOperation::Restore ? $step->before : $step->after) ?? [];
    }

    /** A célula "Resumo" (texto puro: o escape é de quem monta a mensagem). */
    private function undoDetail(UndoStep $step): string
    {
        if ($step->subject->usesSoftDeletes()) {
            $state = $this->undoShownState($step);
            $period = (string) ($state['period'] ?? '');
            $period = Period::tryParse($period)?->label() ?? ($period === '' ? '—' : $period);
            $value = isset($state['value']) ? Money::of((string) $state['value'])->format() : '—';

            return $step->subject === AuditSubject::Movement
                ? ($state['installment'] ?? '—').' · '.$period.' · '.$value
                : $period.' · '.$value;
        }

        $name = $this->clean((string) ($step->current?->name ?? $step->after['name'] ?? $step->before['name'] ?? '')) ?? "#{$step->id}";

        return $step->operation === UndoOperation::Rename
            ? $name.' → '.($this->clean((string) ($step->before['name'] ?? '')) ?? '—')
            : $name;
    }

    /** @param  list<UndoStep>  $reverts */
    private function loadUndoNames(PreviewNames $names, array $reverts): void
    {
        $ids = ['member_id' => [], 'origin_id' => [], 'category_id' => []];

        foreach ($reverts as $step) {
            foreach ([$step->before, $step->after] as $state) {
                foreach (array_keys($ids) as $field) {
                    $ids[$field][] = isset($state[$field]) ? (int) $state[$field] : null;
                }
            }
        }

        $names->load(EntityKind::Member, ...$ids['member_id']);
        $names->load(EntityKind::Origin, ...$ids['origin_id']);
        $names->load(EntityKind::Category, ...$ids['category_id']);
    }

    /** `• #12 · Valor R$ 80,00 → R$ 100,00 · Período 03/2027 → 02/2027`: o que muda ao voltar a linha. */
    private function undoChanges(UndoStep $step, PreviewNames $names): string
    {
        $labels = $step->subject === AuditSubject::Movement
            ? ['value' => 'Valor', 'date_buy' => 'Data da compra', 'period' => 'Período', 'member_id' => 'Devedor', 'origin_id' => 'Origem', 'category_id' => 'Categoria', 'description' => 'Descrição']
            : ['value' => 'Valor', 'date_receipt' => 'Recebido em', 'period' => 'Período', 'member_id' => 'Devedor', 'description' => 'Descrição'];

        $parts = ["#{$step->id}"];

        foreach ($labels as $field => $label) {
            $now = $step->after[$field] ?? null;
            $back = $step->before[$field] ?? null;

            if ($now === $back) {
                continue;
            }

            $parts[] = PreviewText::escape($label).' '
                .PreviewText::html($this->undoFieldValue($field, $now, $names), self::VALUE_LENGTH, self::VALUE_HTML).' → '
                .PreviewText::html($this->undoFieldValue($field, $back, $names), self::VALUE_LENGTH, self::VALUE_HTML);
        }

        return '• '.implode(' · ', $parts);
    }

    private function undoFieldValue(string $field, mixed $value, PreviewNames $names): string
    {
        if ($value === null) {
            return match ($field) {
                'origin_id', 'category_id' => '(nenhuma)',
                'description' => '(vazia)',
                default => '—',
            };
        }

        return match ($field) {
            'value' => Money::of((string) $value)->format(),
            'date_buy', 'date_receipt' => CarbonImmutable::parse((string) $value)->format('d/m/Y'),
            'period' => Period::tryParse((string) $value)?->label() ?? (string) $value,
            'member_id' => (string) $names->label(EntityKind::Member, (int) $value),
            'origin_id' => (string) $names->label(EntityKind::Origin, (int) $value),
            'category_id' => (string) $names->label(EntityKind::Category, (int) $value),
            default => '"'.(string) $this->clean((string) $value).'"',
        };
    }

    // ------------------------------------------------------------ erros e alertas

    /**
     * As linhas de erros e alertas. A mensagem mostra até {@see self::MAX_NOTES}; se houver mais, a
     * segunda posição traz a lista inteira (para o "ver todas"), senão é `null`.
     *
     * @return array{0: list<string>, 1: list<string>|null}
     */
    private function notes(ValidationResult $validation): array
    {
        $groups = [
            ['⛔ <b>Não dá para confirmar</b>', $validation->errorMessages()],
            ['⚠️ <b>Atenção</b>', $validation->warningMessages()],
        ];

        $short = [];
        $full = [];
        $room = self::MAX_NOTES;
        $hidden = 0;

        foreach ($groups as [$heading, $messages]) {
            if ($messages === []) {
                continue;
            }

            $bullets = array_map(
                fn (string $message): string => '• '.PreviewText::html($message, self::NOTE_LENGTH, self::NOTE_HTML),
                $messages,
            );
            $shown = array_slice($bullets, 0, $room);
            $room -= count($shown);
            $hidden += count($bullets) - count($shown);

            $full = [...$full, '', $heading, ...$bullets];

            if ($shown !== []) {
                $short = [...$short, '', $heading, ...$shown];
            }
        }

        if ($hidden === 0) {
            return [$short, null];
        }

        $short[] = "• … e mais {$hidden} (toque em 🔎 para ver tudo)";

        return [$short, $full];
    }

    // -------------------------------------------------------------------- apoio

    /** `<b>Rótulo:</b> valor`, com o valor limpo e escapado. */
    private function line(string $label, string $value): string
    {
        return '<b>'.PreviewText::escape($label).':</b> '.PreviewText::html($value, self::VALUE_LENGTH, self::VALUE_HTML);
    }

    /** `• Rótulo → novo valor`. */
    private function change(string $label, string $value): string
    {
        return '• '.PreviewText::escape($label).' → '.PreviewText::html($value, self::VALUE_LENGTH, self::VALUE_HTML);
    }

    /**
     * Os dados que valem para todas as linhas, como linhas do cabeçalho. "—" quando é "nenhum"; a
     * descrição, que é opcional, só aparece quando existe.
     *
     * @return list<string>
     */
    private function hoisted(PreviewTable $table): array
    {
        $lines = [];

        foreach ($table->hoisted as $item) {
            if ($item['value'] === null && $item['key'] === 'description') {
                continue;
            }

            $lines[] = $this->line($item['label'], $item['value'] ?? '—');
        }

        return $lines;
    }

    private function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $clean = PreviewText::clean($text, self::VALUE_LENGTH);

        return $clean === '' ? null : $clean;
    }

    /** A competência da parcela `$index` (0 = a primeira); "—" se o calendário estourar (ano 9999). */
    private function period(Period $first, int $index): string
    {
        try {
            return $first->addMonths($index)->label();
        } catch (ParseException) {
            return '—';
        }
    }

    private function entityOrNone(PreviewNames $names, EntityKind $kind, mixed $id): string
    {
        return $id === null ? '(nenhuma)' : (string) $names->label($kind, (int) $id);
    }

    private function descriptionOrNone(mixed $description): string
    {
        $text = $description === null ? null : $this->clean((string) $description);

        return $text === null ? '(apagar)' : '"'.$text.'"';
    }

    private function shift(int $months): string
    {
        if ($months === 0) {
            return 'sem mudança';
        }

        $count = abs($months);

        return $count.' '.($count === 1 ? 'mês' : 'meses').' '.($months > 0 ? 'para a frente' : 'para trás');
    }

    /**
     * "1 lançamento" / "3 lançamentos". Com `$withCount` falso, "compra" no singular e "2 compras"
     * no plural (o título "Lançar compra" não leva o número).
     */
    private function plural(int $count, string $one, string $many, bool $withCount = true): string
    {
        if ($count === 1) {
            return $withCount ? "1 {$one}" : $one;
        }

        return "{$count} {$many}";
    }

    /** @param  list<Money>  $values */
    private function sum(array $values): Money
    {
        return array_reduce($values, fn (Money $sum, Money $value): Money => $sum->add($value), Money::zero());
    }
}
