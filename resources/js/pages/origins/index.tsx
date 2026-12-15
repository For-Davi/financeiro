import EntityScreen from '@/components/entity-screen';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { archive, index, store, unarchive, update } from '@/routes/origins';
import type { Holder, OriginKind, OriginRow } from '@/types/entities';

const kindLabels: Record<OriginKind, string> = {
    card: 'Cartão',
    bank: 'Banco',
    batch: 'Lote',
    other: 'Outro',
};

function holderLabel(holder: Holder): string {
    return holder.is_archived ? `${holder.name} (arquivado)` : holder.name;
}

export default function OriginsIndex({
    origins,
    holders,
}: {
    origins: OriginRow[];
    holders: Holder[];
}) {
    return (
        <EntityScreen
            title="Origens"
            description="De onde sai o dinheiro: cartões, bancos e lotes."
            noun="origem"
            feminine
            items={origins}
            columns={[
                { header: 'Tipo', cell: (origin) => kindLabels[origin.kind] },
                {
                    header: 'Vencimento',
                    cell: (origin) =>
                        origin.payday ? `dia ${origin.payday}` : '—',
                },
                {
                    header: 'Titular',
                    cell: (origin) =>
                        origin.holder ? holderLabel(origin.holder) : '—',
                },
            ]}
            fields={(origin, errors) => {
                const current = origin?.holder;
                // O titular arquivado continua na lista desta origem, para salvar não o tirar sem querer.
                const options = current?.is_archived
                    ? [...holders, current]
                    : holders;

                return (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="entity-kind">Tipo</Label>
                            <Select
                                name="kind"
                                defaultValue={origin?.kind ?? 'card'}
                            >
                                <SelectTrigger id="entity-kind">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(kindLabels).map(
                                        ([value, label]) => (
                                            <SelectItem key={value} value={value}>
                                                {label}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.kind} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="entity-payday">
                                Dia do vencimento
                            </Label>
                            <Input
                                id="entity-payday"
                                type="number"
                                name="payday"
                                min={1}
                                max={31}
                                defaultValue={origin?.payday ?? ''}
                            />
                            <p className="text-sm text-muted-foreground">
                                De 1 a 31. Pode ficar em branco.
                            </p>
                            <InputError message={errors.payday} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="entity-holder">Titular</Label>
                            <Select
                                name="member_id"
                                defaultValue={
                                    current ? String(current.id) : 'none'
                                }
                            >
                                <SelectTrigger id="entity-holder">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        Sem titular
                                    </SelectItem>
                                    {options.map((holder) => (
                                        <SelectItem
                                            key={holder.id}
                                            value={String(holder.id)}
                                        >
                                            {holderLabel(holder)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.member_id} />
                        </div>
                    </>
                );
            }}
            routes={{
                store: store.form(),
                update: (id) => update.form(id),
                archive: (id) => archive.form(id),
                unarchive: (id) => unarchive.form(id),
            }}
        />
    );
}

OriginsIndex.layout = {
    breadcrumbs: [{ title: 'Origens', href: index() }],
};
