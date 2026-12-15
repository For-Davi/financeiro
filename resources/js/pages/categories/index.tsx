import EntityScreen from '@/components/entity-screen';
import { archive, index, store, unarchive, update } from '@/routes/categories';
import type { CategoryRow } from '@/types/entities';

export default function CategoriesIndex({
    categories,
}: {
    categories: CategoryRow[];
}) {
    return (
        <EntityScreen
            title="Categorias"
            description="Em que o dinheiro foi gasto: mercado, saúde, lazer…"
            noun="categoria"
            feminine
            items={categories}
            routes={{
                store: store.form(),
                update: (id) => update.form(id),
                archive: (id) => archive.form(id),
                unarchive: (id) => unarchive.form(id),
            }}
        />
    );
}

CategoriesIndex.layout = {
    breadcrumbs: [{ title: 'Categorias', href: index() }],
};
