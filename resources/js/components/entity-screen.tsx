import { Form, Head, usePage } from '@inertiajs/react';
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import AlertError from '@/components/alert-error';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { EntityRow } from '@/types/entities';
import type { RouteFormDefinition } from '@/wayfinder';

type FormRoute = RouteFormDefinition<'post'>;

export type EntityColumn<T> = {
    header: string;
    cell: (item: T) => ReactNode;
};

type Props<T extends EntityRow> = {
    title: string;
    description: string;
    /** "devedor", "origem", "categoria". */
    noun: string;
    /** Concorda as palavras: "Nova origem", "Arquivada". */
    feminine?: boolean;
    items: T[];
    /** As colunas entre o nome e a situação. */
    columns?: EntityColumn<T>[];
    /** Os campos além do nome; `item` é `null` num cadastro novo. */
    fields?: (
        item: T | null,
        errors: Record<string, string | undefined>,
    ) => ReactNode;
    routes: {
        store: FormRoute;
        update: (id: number) => FormRoute;
        archive: (id: number) => FormRoute;
        unarchive: (id: number) => FormRoute;
    };
};

/**
 * Lista, cadastro, edição e arquivamento de um tipo de cadastro. Todos veem a lista; os botões de gravar só aparecem
 * para o administrador (o servidor barra os demais de qualquer jeito: `role:admin` nas rotas).
 */
export default function EntityScreen<T extends EntityRow>(props: Props<T>) {
    const { title, description, noun, feminine, items, columns = [] } = props;
    const { auth, errors } = usePage().props;
    const canWrite = auth.user.role === 'admin';

    // 'new' = criar; um item = editar; null = nenhum diálogo de formulário aberto.
    const [editing, setEditing] = useState<T | 'new' | null>(null);
    const [archiving, setArchiving] = useState<T | null>(null);

    const columnCount = columns.length + (canWrite ? 3 : 2);

    return (
        <>
            <Head title={title} />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">{title}</h1>
                        <p className="text-sm text-muted-foreground">
                            {description}
                        </p>
                    </div>
                    {canWrite && (
                        <Button
                            onClick={() => setEditing('new')}
                            data-test="new-entity-button"
                        >
                            <Plus />
                            {feminine ? 'Nova' : 'Novo'} {noun}
                        </Button>
                    )}
                </div>

                {errors.entity && (
                    <AlertError
                        title="Não foi possível concluir"
                        errors={[errors.entity]}
                    />
                )}

                <div className="rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nome</TableHead>
                                {columns.map((column) => (
                                    <TableHead key={column.header}>
                                        {column.header}
                                    </TableHead>
                                ))}
                                <TableHead>Situação</TableHead>
                                {canWrite && (
                                    <TableHead className="text-right">
                                        Ações
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {items.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={columnCount}
                                        className="text-center text-muted-foreground"
                                    >
                                        Nada cadastrado ainda.
                                    </TableCell>
                                </TableRow>
                            )}
                            {items.map((item) => (
                                <TableRow
                                    key={item.id}
                                    data-test={`entity-row-${item.id}`}
                                    className={
                                        item.archived_at
                                            ? 'text-muted-foreground'
                                            : undefined
                                    }
                                >
                                    <TableCell className="font-medium">
                                        {item.name}
                                    </TableCell>
                                    {columns.map((column) => (
                                        <TableCell key={column.header}>
                                            {column.cell(item)}
                                        </TableCell>
                                    ))}
                                    <TableCell>
                                        <Badge variant="outline">
                                            {item.archived_at
                                                ? feminine
                                                    ? 'Arquivada'
                                                    : 'Arquivado'
                                                : feminine
                                                  ? 'Ativa'
                                                  : 'Ativo'}
                                        </Badge>
                                    </TableCell>
                                    {canWrite && (
                                        <TableCell>
                                            <RowActions
                                                item={item}
                                                unarchive={props.routes.unarchive}
                                                onEdit={() => setEditing(item)}
                                                onArchive={() =>
                                                    setArchiving(item)
                                                }
                                            />
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>

            <EntityFormDialog
                target={editing}
                noun={noun}
                feminine={feminine}
                fields={props.fields}
                store={props.routes.store}
                update={props.routes.update}
                onClose={() => setEditing(null)}
            />
            <ArchiveDialog
                item={archiving}
                noun={noun}
                archive={props.routes.archive}
                onClose={() => setArchiving(null)}
            />
        </>
    );
}

/** Arquivado não se edita: só se desarquiva. */
function RowActions({
    item,
    unarchive,
    onEdit,
    onArchive,
}: {
    item: EntityRow;
    unarchive: (id: number) => FormRoute;
    onEdit: () => void;
    onArchive: () => void;
}) {
    if (item.archived_at) {
        return (
            <Form
                {...unarchive(item.id)}
                options={{ preserveScroll: true }}
                className="flex justify-end"
            >
                {({ processing }) => (
                    <Button
                        type="submit"
                        variant="outline"
                        size="sm"
                        disabled={processing}
                        data-test={`unarchive-entity-${item.id}`}
                    >
                        {processing ? <Spinner /> : <ArchiveRestore />}
                        Desarquivar
                    </Button>
                )}
            </Form>
        );
    }

    return (
        <div className="flex justify-end gap-2">
            <Button
                variant="outline"
                size="sm"
                onClick={onEdit}
                data-test={`edit-entity-${item.id}`}
            >
                <Pencil />
                Editar
            </Button>
            <Button
                variant="outline"
                size="sm"
                onClick={onArchive}
                data-test={`archive-entity-${item.id}`}
            >
                <Archive />
                Arquivar
            </Button>
        </div>
    );
}

/** Criar (`target === 'new'`) ou editar (`target` é o item). Fecha sozinho quando o servidor aceita. */
function EntityFormDialog<T extends EntityRow>({
    target,
    noun,
    feminine,
    fields,
    store,
    update,
    onClose,
}: {
    target: T | 'new' | null;
    noun: string;
    feminine?: boolean;
    fields: Props<T>['fields'];
    store: FormRoute;
    update: (id: number) => FormRoute;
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
            <DialogContent>
                {target !== null && (
                    <>
                        <DialogHeader>
                            <DialogTitle>
                                {item
                                    ? `Editar ${noun}`
                                    : `${feminine ? 'Nova' : 'Novo'} ${noun}`}
                            </DialogTitle>
                            <DialogDescription>
                                Nomes de cadastros ativos não se repetem.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...(item ? update(item.id) : store)}
                            options={{ preserveScroll: true }}
                            onSuccess={onClose}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    {errors.form && (
                                        <AlertError
                                            title="Não foi possível salvar"
                                            errors={[errors.form]}
                                        />
                                    )}

                                    <div className="grid gap-2">
                                        <Label htmlFor="entity-name">Nome</Label>
                                        <Input
                                            id="entity-name"
                                            name="name"
                                            defaultValue={item?.name}
                                            required
                                            maxLength={120}
                                            autoFocus
                                            autoComplete="off"
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    {fields?.(item, errors)}

                                    <DialogFooter>
                                        <DialogClose asChild>
                                            <Button type="button" variant="outline">
                                                Cancelar
                                            </Button>
                                        </DialogClose>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                            data-test="save-entity-button"
                                        >
                                            {processing && <Spinner />}
                                            {item ? 'Salvar' : 'Cadastrar'}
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

/** Confirmação antes de arquivar. Fecha ao terminar (com erro, o aviso fica na página). */
function ArchiveDialog({
    item,
    noun,
    archive,
    onClose,
}: {
    item: EntityRow | null;
    noun: string;
    archive: (id: number) => FormRoute;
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
                {item && (
                    <>
                        <DialogHeader>
                            <DialogTitle>Arquivar {item.name}?</DialogTitle>
                            <DialogDescription>
                                Arquivar não apaga nada: o histórico continua
                                nos relatórios. O cadastro ({noun}) só deixa de
                                aceitar lançamentos novos e pode ser
                                desarquivado depois.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...archive(item.id)}
                            options={{ preserveScroll: true }}
                            onFinish={onClose}
                        >
                            {({ processing }) => (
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
                                        data-test="confirm-archive-button"
                                    >
                                        {processing && <Spinner />}
                                        Arquivar
                                    </Button>
                                </DialogFooter>
                            )}
                        </Form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
