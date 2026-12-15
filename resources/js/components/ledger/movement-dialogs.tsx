import { Form } from '@inertiajs/react';
import { useState } from 'react';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { dateLabel, moneyInput, periodLabel } from '@/lib/ledger';
import { destroy, store, update } from '@/routes/movements';
import type { LedgerDefaults, Lookup, MovementRow, Reach } from '@/types/ledger';

type Lookups = {
    members: Lookup[];
    origins: Lookup[];
    categories: Lookup[];
};

/** Só dá para escolher o alcance quando a compra tem outras parcelas e esta sabe qual número é. */
function canChooseReach(item: MovementRow | null): item is MovementRow {
    return item !== null && item.group_size > 1 && item.installment_no !== null;
}

/** "Só esta parcela", "Esta e as seguintes", "A compra inteira": o mesmo select na edição e na exclusão. */
function ReachSelect({
    item,
    value,
    onChange,
}: {
    item: MovementRow;
    value: Reach;
    onChange: (value: Reach) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor="movement-scope">Alcance</Label>
            <Select
                name="scope"
                value={value}
                onValueChange={(next) => onChange(next as Reach)}
            >
                <SelectTrigger id="movement-scope" className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="so_esta">
                        Só esta parcela ({item.installment})
                    </SelectItem>
                    <SelectItem value="daqui">Esta e as seguintes</SelectItem>
                    <SelectItem value="grupo">
                        A compra inteira ({item.group_size} parcelas)
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>
    );
}

/** Lançar uma compra (`target === 'new'`) ou editar uma parcela (`target` é a linha). Fecha quando o servidor aceita. */
export function MovementFormDialog({
    target,
    onClose,
    ...rest
}: Lookups & {
    target: MovementRow | 'new' | null;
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
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                {target !== null && (
                    <>
                        <DialogHeader>
                            <DialogTitle>
                                {item
                                    ? `Editar lançamento #${item.id}`
                                    : 'Novo lançamento'}
                            </DialogTitle>
                            <DialogDescription>
                                {item
                                    ? 'Só o que você mudar é gravado.'
                                    : 'Compra à vista ou em parcelas.'}
                            </DialogDescription>
                        </DialogHeader>
                        <MovementForm item={item} onClose={onClose} {...rest} />
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function MovementForm({
    item,
    members,
    origins,
    categories,
    defaults,
    onClose,
}: Lookups & {
    item: MovementRow | null;
    defaults: LedgerDefaults;
    onClose: () => void;
}) {
    // O estado nasce de novo a cada vez que o diálogo abre (o conteúdo só existe aberto).
    const [reach, setReach] = useState<Reach>('so_esta');
    const chooseReach = canChooseReach(item);

    return (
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

                    {item && chooseReach && (
                        <>
                            <ReachSelect
                                item={item}
                                value={reach}
                                onChange={setReach}
                            />
                            {reach !== 'so_esta' && (
                                <p className="text-sm text-muted-foreground">
                                    Só o que você mudar vale para as outras
                                    parcelas. Se mudar a competência, todas se
                                    deslocam pelo mesmo número de meses.
                                </p>
                            )}
                        </>
                    )}
                    {item && !chooseReach && (
                        <input type="hidden" name="scope" value="so_esta" />
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="movement-value">
                                {item ? 'Valor da parcela' : 'Valor'}
                            </Label>
                            <Input
                                id="movement-value"
                                name="value"
                                inputMode="decimal"
                                placeholder="0,00"
                                defaultValue={item ? moneyInput(item.value) : ''}
                                required
                                maxLength={40}
                                autoComplete="off"
                                autoFocus
                            />
                            <InputError message={errors.value} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="movement-period">Competência</Label>
                            <Input
                                id="movement-period"
                                name="period"
                                placeholder="AAAA-MM"
                                pattern="\d{4}-(0[1-9]|1[0-2])"
                                title="Mês no formato AAAA-MM, como 2027-01"
                                defaultValue={item?.period ?? defaults.period}
                                required
                                maxLength={7}
                                autoComplete="off"
                            />
                            <InputError message={errors.period} />
                        </div>
                    </div>

                    {!item && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="movement-mode">
                                    O valor é
                                </Label>
                                <Select
                                    name="mode"
                                    defaultValue="per_installment"
                                >
                                    <SelectTrigger
                                        id="movement-mode"
                                        className="w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="per_installment">
                                            Por parcela
                                        </SelectItem>
                                        <SelectItem value="total">
                                            O total da compra
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.mode} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="movement-quantity">
                                    Parcelas
                                </Label>
                                <Input
                                    id="movement-quantity"
                                    type="number"
                                    name="quantity"
                                    min={1}
                                    max={1000}
                                    defaultValue={1}
                                    required
                                />
                                <InputError message={errors.quantity} />
                            </div>
                            <p className="text-sm text-muted-foreground sm:col-span-2">
                                No total, a divisão arredonda para baixo e a
                                última parcela fica com a diferença de
                                centavos.
                            </p>
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor="movement-date">Data da compra</Label>
                        <Input
                            id="movement-date"
                            type="date"
                            name="date_buy"
                            // Registro sem data abre em branco: hoje só é sugerido para um lançamento novo.
                            defaultValue={
                                item ? (item.date_buy ?? '') : defaults.date
                            }
                            required
                        />
                        <InputError message={errors.date_buy} />
                    </div>

                    <LookupSelect
                        id="movement-member"
                        name="member_id"
                        label="Devedor"
                        options={members}
                        current={item?.member}
                        error={errors.member_id}
                    />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <LookupSelect
                            id="movement-origin"
                            name="origin_id"
                            label="Origem"
                            options={origins}
                            current={item?.origin}
                            none="Sem origem"
                            error={errors.origin_id}
                        />
                        <LookupSelect
                            id="movement-category"
                            name="category_id"
                            label="Categoria"
                            options={categories}
                            current={item?.category}
                            none="Sem categoria"
                            error={errors.category_id}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="movement-description">Descrição</Label>
                        <Textarea
                            id="movement-description"
                            name="description"
                            rows={2}
                            maxLength={255}
                            defaultValue={item?.description ?? ''}
                        />
                        <InputError message={errors.description} />
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={processing}
                            data-test="save-movement-button"
                        >
                            {processing && <Spinner />}
                            {errors.alertas
                                ? 'Gravar assim mesmo'
                                : item
                                  ? 'Salvar'
                                  : 'Lançar'}
                        </Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}

/** Apagar uma parcela, as seguintes ou a compra inteira (soft delete: continua no banco e no histórico). */
export function MovementDeleteDialog({
    item,
    onClose,
}: {
    item: MovementRow | null;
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
                                Apagar lançamento #{item.id}?
                            </DialogTitle>
                            <DialogDescription>
                                {item.value_label} · competência{' '}
                                {periodLabel(item.period)} · compra de{' '}
                                {dateLabel(item.date_buy)}. Ele some das telas e
                                do saldo, mas continua guardado no banco e no
                                histórico.
                            </DialogDescription>
                        </DialogHeader>
                        <DeleteForm item={item} onClose={onClose} />
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function DeleteForm({
    item,
    onClose,
}: {
    item: MovementRow;
    onClose: () => void;
}) {
    const [reach, setReach] = useState<Reach>('so_esta');

    return (
        <Form
            {...destroy.form(item.id)}
            options={{ preserveScroll: true }}
            onSuccess={onClose}
            className="grid gap-4"
        >
            {({ processing, errors }) => (
                <>
                    <FormErrors message={errors.form} />

                    {canChooseReach(item) ? (
                        <ReachSelect
                            item={item}
                            value={reach}
                            onChange={setReach}
                        />
                    ) : (
                        <input type="hidden" name="scope" value="so_esta" />
                    )}
                    <InputError message={errors.scope} />

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={processing}
                            data-test="confirm-delete-movement-button"
                        >
                            {processing && <Spinner />}
                            Apagar
                        </Button>
                    </DialogFooter>
                </>
            )}
        </Form>
    );
}
