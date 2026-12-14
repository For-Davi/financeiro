import type { Role } from '@/types/auth';

/** Uma linha da tela de usuários (`UserController::index`): só estes campos chegam ao navegador. */
export type PanelUser = {
    id: number;
    name: string;
    email: string;
    role: Role;
    /** Quando a conta foi desativada (ISO 8601), ou `null` se está ativa. */
    disabled_at: string | null;
    created_at: string | null;
    /** É a conta de quem está logado: não pode se desativar nem tirar o próprio papel de administrador. */
    is_me: boolean;
    /** É a única conta de administrador ativa: não pode ser desativada nem rebaixada. */
    is_last_admin: boolean;
};
