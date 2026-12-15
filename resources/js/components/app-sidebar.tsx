import { Link, usePage } from '@inertiajs/react';
import {
    CreditCard,
    History,
    LayoutGrid,
    Tags,
    UserRound,
    Users,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as categoriesIndex } from '@/routes/categories';
import { index as historyIndex } from '@/routes/history';
import { index as membersIndex } from '@/routes/members';
import { index as originsIndex } from '@/routes/origins';
import { index as usersIndex } from '@/routes/users';
import type { NavItem } from '@/types';

// Cada tarefa da Fase 6 acrescenta o seu item aqui (devedores, lançamentos…).
const mainNavItems: NavItem[] = [
    {
        title: 'Painel',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Devedores',
        href: membersIndex(),
        icon: UserRound,
    },
    {
        title: 'Origens',
        href: originsIndex(),
        icon: CreditCard,
    },
    {
        title: 'Categorias',
        href: categoriesIndex(),
        icon: Tags,
    },
    {
        title: 'Histórico',
        href: historyIndex(),
        icon: History,
    },
];

// Só o administrador vê (o servidor barra com 403 de qualquer jeito: `role:admin` em `routes/web.php`).
const adminNavItems: NavItem[] = [
    {
        title: 'Usuários',
        href: usersIndex(),
        icon: Users,
    },
];

export function AppSidebar() {
    const { auth } = usePage().props;
    const navItems =
        auth.user.role === 'admin'
            ? [...mainNavItems, ...adminNavItems]
            : mainNavItems;

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={navItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
