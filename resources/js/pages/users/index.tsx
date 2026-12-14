import { Form, Head, usePage } from '@inertiajs/react';
import { Pencil, Plus, UserCheck, UserX } from 'lucide-react';
import { useState } from 'react';
import AlertError from '@/components/alert-error';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { disable, enable, index, store, update } from '@/routes/users';
import type { Role } from '@/types/auth';
import type { PanelUser } from '@/types/users';

type Props = {
    users: PanelUser[];
};

const roleLabels: Record<Role, string> = {
    admin: 'Administrador',
    viewer: 'Visualizador',
};

const roleHelp: Record<Role, string> = {
    admin: 'Vê tudo, cadastra, altera e gerencia usuários.',
    viewer: 'Só vê os dados e exporta. Não altera nada.',
};

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleDateString('pt-BR') : '—';
}

export default function UsersIndex({ users }: Props) {
    const { errors } = usePage().props;
    // 'new' = criar; um usuário = editar; null = nenhum diálogo de formulário aberto.
    const [editing, setEditing] = useState<PanelUser | 'new' | null>(null);
    const [disabling, setDisabling] = useState<PanelUser | null>(null);

    return (
        <>
            <Head title="Usuários" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-semibold">Usuários</h1>
                        <p className="text-sm text-muted-foreground">
                            Quem pode entrar no painel. Não há cadastro aberto:
                            só um administrador cria contas.
                        </p>
                    </div>
                    <Button
                        onClick={() => setEditing('new')}
                        data-test="new-user-button"
                    >
                        <Plus />
                        Novo usuário
                    </Button>
                </div>

                {errors.user && (
                    <AlertError
                        title="Não foi possível concluir"
                        errors={[errors.user]}
                    />
                )}

                <div className="rounded-md border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Nome</TableHead>
                                <TableHead>E-mail</TableHead>
                                <TableHead>Papel</TableHead>
                                <TableHead>Situação</TableHead>
                                <TableHead className="hidden md:table-cell">
                                    Criada em
                                </TableHead>
                                <TableHead className="text-right">
                                    Ações
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {users.map((user) => (
                                <UserRow
                                    key={user.id}
                                    user={user}
                                    onEdit={() => setEditing(user)}
                                    onDisable={() => setDisabling(user)}
                                />
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>

            <UserFormDialog
                target={editing}
                onClose={() => setEditing(null)}
            />
            <DisableDialog
                user={disabling}
                onClose={() => setDisabling(null)}
            />
        </>
    );
}

UsersIndex.layout = {
    breadcrumbs: [
        {
            title: 'Usuários',
            href: index(),
        },
    ],
};

function UserRow({
    user,
    onEdit,
    onDisable,
}: {
    user: PanelUser;
    onEdit: () => void;
    onDisable: () => void;
}) {
    const isDisabled = user.disabled_at !== null;
    const cannotDisable = user.is_me || user.is_last_admin;

    return (
        <TableRow
            data-test={`user-row-${user.id}`}
            className={isDisabled ? 'text-muted-foreground' : undefined}
        >
            <TableCell className="font-medium">
                {user.name}
                {user.is_me && (
                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                        (você)
                    </span>
                )}
            </TableCell>
            <TableCell>{user.email}</TableCell>
            <TableCell>
                <Badge variant={user.role === 'admin' ? 'default' : 'secondary'}>
                    {roleLabels[user.role]}
                </Badge>
            </TableCell>
            <TableCell>
                {isDisabled ? (
                    <Badge variant="outline">
                        Desativada em {formatDate(user.disabled_at)}
                    </Badge>
                ) : (
                    <Badge variant="outline">Ativa</Badge>
                )}
            </TableCell>
            <TableCell className="hidden md:table-cell">
                {formatDate(user.created_at)}
            </TableCell>
            <TableCell>
                <div className="flex justify-end gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={onEdit}
                        data-test={`edit-user-${user.id}`}
                    >
                        <Pencil />
                        Editar
                    </Button>

                    {isDisabled ? (
                        <Form {...enable.form(user.id)} options={{ preserveScroll: true }}>
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="sm"
                                    disabled={processing}
                                    data-test={`enable-user-${user.id}`}
                                >
                                    {processing ? <Spinner /> : <UserCheck />}
                                    Reativar
                                </Button>
                            )}
                        </Form>
                    ) : (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={onDisable}
                            disabled={cannotDisable}
                            title={
                                user.is_me
                                    ? 'Você não pode desativar a sua própria conta.'
                                    : user.is_last_admin
                                      ? 'É a última conta de administrador ativa.'
                                      : undefined
                            }
                            data-test={`disable-user-${user.id}`}
                        >
                            <UserX />
                            Desativar
                        </Button>
                    )}
                </div>
            </TableCell>
        </TableRow>
    );
}

/** Criar (`target === 'new'`) ou editar (`target` é o usuário). Fecha sozinho quando o servidor aceita. */
function UserFormDialog({
    target,
    onClose,
}: {
    target: PanelUser | 'new' | null;
    onClose: () => void;
}) {
    const user = target !== null && target !== 'new' ? target : null;
    const roleLocked = user !== null && (user.is_me || user.is_last_admin);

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
                                {user ? 'Editar usuário' : 'Novo usuário'}
                            </DialogTitle>
                            <DialogDescription>
                                {user
                                    ? 'Deixe a senha em branco para manter a atual.'
                                    : 'A pessoa entra com este e-mail e esta senha.'}
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...(user ? update.form(user.id) : store.form())}
                            onSuccess={onClose}
                            className="grid gap-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="user-name">Nome</Label>
                                        <Input
                                            id="user-name"
                                            name="name"
                                            defaultValue={user?.name}
                                            required
                                            autoFocus
                                            autoComplete="off"
                                        />
                                        <InputError message={errors.name} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="user-email">E-mail</Label>
                                        <Input
                                            id="user-email"
                                            type="email"
                                            name="email"
                                            defaultValue={user?.email}
                                            required
                                            autoComplete="off"
                                        />
                                        <InputError message={errors.email} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="user-role">Papel</Label>
                                        {roleLocked ? (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="role"
                                                    value={user.role}
                                                />
                                                <Select value={user.role} disabled>
                                                    <SelectTrigger id="user-role">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="admin">
                                                            {roleLabels.admin}
                                                        </SelectItem>
                                                        <SelectItem value="viewer">
                                                            {roleLabels.viewer}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-sm text-muted-foreground">
                                                    {user.is_me
                                                        ? 'Você não pode tirar o seu próprio papel de administrador.'
                                                        : 'É a última conta de administrador ativa: o papel não pode mudar.'}
                                                </p>
                                            </>
                                        ) : (
                                            <>
                                                <Select
                                                    name="role"
                                                    defaultValue={user?.role ?? 'viewer'}
                                                >
                                                    <SelectTrigger id="user-role">
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="admin">
                                                            {roleLabels.admin}
                                                        </SelectItem>
                                                        <SelectItem value="viewer">
                                                            {roleLabels.viewer}
                                                        </SelectItem>
                                                    </SelectContent>
                                                </Select>
                                                <p className="text-sm text-muted-foreground">
                                                    Administrador: {roleHelp.admin}{' '}
                                                    Visualizador: {roleHelp.viewer}
                                                </p>
                                            </>
                                        )}
                                        <InputError message={errors.role} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="user-password">
                                            {user ? 'Nova senha' : 'Senha'}
                                        </Label>
                                        <PasswordInput
                                            id="user-password"
                                            name="password"
                                            required={!user}
                                            autoComplete="new-password"
                                        />
                                        <p className="text-sm text-muted-foreground">
                                            12 caracteres ou mais, com letras e
                                            números.
                                        </p>
                                        <InputError message={errors.password} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="user-password-confirmation">
                                            Confirmar a senha
                                        </Label>
                                        <PasswordInput
                                            id="user-password-confirmation"
                                            name="password_confirmation"
                                            required={!user}
                                            autoComplete="new-password"
                                        />
                                        <InputError
                                            message={errors.password_confirmation}
                                        />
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
                                            data-test="save-user-button"
                                        >
                                            {processing && <Spinner />}
                                            {user ? 'Salvar' : 'Criar usuário'}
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

/** Confirmação antes de desativar: a pessoa perde o acesso na hora. Fecha ao terminar (com erro, o aviso fica na página). */
function DisableDialog({
    user,
    onClose,
}: {
    user: PanelUser | null;
    onClose: () => void;
}) {
    return (
        <Dialog
            open={user !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent>
                {user && (
                    <>
                        <DialogHeader>
                            <DialogTitle>Desativar {user.name}?</DialogTitle>
                            <DialogDescription>
                                A pessoa perde o acesso na hora e é desconectada
                                de todos os aparelhos. Os dados dela continuam
                                guardados e você pode reativar a conta depois.
                            </DialogDescription>
                        </DialogHeader>

                        <Form
                            {...disable.form(user.id)}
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
                                        data-test="confirm-disable-button"
                                    >
                                        {processing && <Spinner />}
                                        Desativar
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
