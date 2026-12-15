import { Form } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { FormErrors, Warnings } from '@/components/ledger/form-feedback';
import LookupSelect from '@/components/ledger/lookup-select';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { dateLabel, moneyInput, periodLabel } from '@/lib/ledger';
import { destroy, store, update } from '@/routes/receipts';
import type { LedgerDefaults, Lookup, ReceiptRow } from '@/types/ledger';

/** Registrar um recebimento (`target === 'new'`) ou editar um (`target` é a linha). Fecha quando o servidor aceita. */
export function ReceiptFormDialog({
    target,
    members,
    defaults,
    onClose,
}: {
    target: ReceiptRow | 'new' | null;
    members: Lookup[];
    defaults: LedgerDefaults;
    onClose: () => void;
}) {
    const item = target !== null && target !== 'new' ? target : null;

    return (
        <Dialog
            open={target !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                {target !== null && (
                    <>
                        <DialogHeader>
                            <DialogTitle>
                                {item
                                    ? `Editar recebimento #${item.id}`
                                    : 'Novo recebimento'}
                            </DialogTitle>
                            <DialogDescription>
                                A competência é o mês que o pagamento quita; a
                                data é o dia em que o dinheiro entrou.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...(item ? update.form(item.id) : store.form())}
                            options={{ preserveScroll: true }}
                            onSuccess={onClose}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors message={errors.form} />
                                    <Warnings
                                        alertas={errors.alertas}
                                        assinatura={errors.assinatura}
                                    />

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="receipt-value">
                                                Valor
                                            </Label>
                                            <Input
                                                id="receipt-value"
                                                name="value"
                                                inputMode="decimal"
                                                placeholder="0,00"
                                                defaultValue={
                                                    item
                                                        ? moneyInput(item.value)
                                                        : ''
                                                }
                                                required
                                                maxLength={40}
                                                autoComplete="off"
                                                autoFocus
                                            />
                                            <InputError message={errors.value} />
                                        </div>

                                        <div className="grid gap-2">
                                            <Label htmlFor="receipt-period">
                                                Competência
                                            </Label>
                                            <Input
                                                id="receipt-period"
                                                name="period"
                                                placeholder="AAAA-MM"
                                                pattern="\d{4}-(0[1-9]|1[0-2])"
                                                title="Mês no formato AAAA-MM, como 2027-01"
                                                defaultValue={
                                                    item?.period ??
                                                    defaults.period
                                                }
                                                required
                                                maxLength={7}
                                                autoComplete="off"
                                            />
                                            <InputError
                                                message={errors.period}
                                            />
                                        </div>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="receipt-date">
                                            Data do recebimento
                                        </Label>
                                        <Input
                                            id="receipt-date"
                                            type="date"
                                            name="date_receipt"
                                            // Registro sem data abre em branco: hoje só é sugerido para um novo.
                                            defaultValue={
                                                item
                                                    ? (item.date_receipt ?? '')
                                                    : defaults.date
                                            }
                                            required
                                        />
                                        <InputError
                                            message={errors.date_receipt}
                                        />
                                    </div>

                                    <LookupSelect
                                        id="receipt-member"
                                        name="member_id"
                                        label="Devedor"
                                        options={members}
                                        current={item?.member}
                                        error={errors.member_id}
                                    />

                                    <div className="grid gap-2">
                                        <Label htmlFor="receipt-description">
                                            Descrição
                                        </Label>
                                        <Textarea
                                            id="receipt-description"
                                            name="description"
                                            rows={2}
                                            maxLength={255}
                                            defaultValue={
                                                item?.description ?? ''
                                            }
                                        />
                                        <InputError
                                            message={errors.description}
                                        />
                                    </div>

                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                type="button"
                                                variant="outline"
                                            >
                                                Cancelar
                                            </Button>
                                        </DialogClose>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            data-test="save-receipt-button"
                                        >
                                            {processing && <Spinner />}
                                            {errors.alertas
                                                ? 'Gravar assim mesmo'
                                                : item
                                                  ? 'Salvar'
                                                  : 'Registrar'}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

/** Apagar um recebimento (soft delete: continua no banco e no histórico). */
export function ReceiptDeleteDialog({
    item,
    onClose,
}: {
    item: ReceiptRow | null;
    onClose: () => void;
}) {
    return (
        <Dialog
            open={item !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent>
                {item !== null && (
                    <>
                        <DialogHeader>
                            <DialogTitle>
                                Apagar recebimento #{item.id}?
                            </DialogTitle>
                            <DialogDescription>
                                {item.value_label} · competência{' '}
                                {periodLabel(item.period)} · recebido em{' '}
                                {dateLabel(item.date_receipt)}. Ele some das
                                telas e do saldo, mas continua guardado no banco
                                e no histórico.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...destroy.form(item.id)}
                            options={{ preserveScroll: true }}
                            onSuccess={onClose}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <FormErrors message={errors.form} />

                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button
                                                type="button"
                                                variant="outline"
                                            >
                                                Cancelar
                                            </Button>
                                        </DialogClose>
                                        <Button
                                            type="submit"
                                            variant="destructive"
                                            disabled={processing}
                                            data-test="confirm-delete-receipt-button"
                                        >
                                            {processing && <Spinner />}
                                            Apagar
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
