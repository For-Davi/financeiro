export type Role = 'admin' | 'viewer';

/** O que o servidor compartilha do usuário logado (HandleInertiaRequests): só estes quatro campos. */
export type User = {
    id: number;
    name: string;
    email: string;
    role: Role;
};

export type Auth = {
    user: User;
};
