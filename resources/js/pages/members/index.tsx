import EntityScreen from '@/components/entity-screen';
import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { archive, index, store, unarchive, update } from '@/routes/members';
import type { MemberRow } from '@/types/entities';

export default function MembersIndex({ members }: { members: MemberRow[] }) {
    return (
        <EntityScreen
            title="Devedores"
            description="Quem deve dinheiro. Os apelidos também são reconhecidos pelo bot."
            noun="devedor"
            items={members}
            columns={[
                {
                    header: 'Apelidos',
                    cell: (member) => member.aliases.join(', ') || '—',
                },
            ]}
            fields={(member, errors) => (
                <div className="grid gap-2">
                    <Label htmlFor="entity-aliases">Apelidos</Label>
                    <Textarea
                        id="entity-aliases"
                        name="aliases"
                        defaultValue={member?.aliases.join('\n')}
                        autoComplete="off"
                    />
                    <p className="text-sm text-muted-foreground">
                        Um por linha. Pode ficar em branco.
                    </p>
                    {/* O erro de um apelido específico vem como `aliases.0`, `aliases.1`… */}
                    <InputError
                        message={
                            errors.aliases ??
                            Object.entries(errors).find(([field]) =>
                                field.startsWith('aliases.'),
                            )?.[1]
                        }
                    />
                </div>
            )}
            routes={{
                store: store.form(),
                update: (id) => update.form(id),
                archive: (id) => archive.form(id),
                unarchive: (id) => unarchive.form(id),
            }}
        />
    );
}

MembersIndex.layout = {
    breadcrumbs: [{ title: 'Devedores', href: index() }],
};
