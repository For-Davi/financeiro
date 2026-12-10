<?php

namespace Tests\Feature\Domain\Actions\Concerns;

use App\Domain\Actions\EntityChange;
use App\Domain\Actions\NewEntity;
use App\Domain\Actions\ReceiptChange;
use App\Domain\Enums\EntityKind;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Model;

/**
 * Apoio dos testes das Actions de recebimento e de entidade: "fotos" do banco, para provar que uma
 * operação recusada não mudou nada, e a lista de campos que uma mudança alterou.
 */
trait SnapshotsDomainState
{
    /**
     * Todos os recebimentos, inclusive os apagados, como `ReceiptChange::snapshot()` com o ID.
     *
     * @return list<array<string, mixed>>
     */
    protected function estadoDosRecebimentos(): array
    {
        return Receipt::query()
            ->withTrashed()
            ->orderBy('id')
            ->get()
            ->map(fn (Receipt $r): array => ['id' => (int) $r->id] + ReceiptChange::snapshot($r))
            ->all();
    }

    /**
     * Devedores, origens e categorias (inclusive arquivados), por tipo, como
     * `EntityChange::snapshot()` com o ID.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    protected function estadoDasEntidades(): array
    {
        $estado = [];

        foreach (EntityKind::cases() as $kind) {
            $estado[$kind->value] = $kind->modelClass()::query()
                ->orderBy('id')
                ->get()
                ->map(fn (Model $e): array => ['id' => (int) $e->getKey()] + EntityChange::snapshot($e))
                ->all();
        }

        return $estado;
    }

    /**
     * Os três tipos de entidade, para `#[DataProvider('tipos')]`.
     *
     * @return array<string, array{EntityKind}>
     */
    public static function tipos(): array
    {
        return [
            'devedor' => [EntityKind::Member],
            'origem' => [EntityKind::Origin],
            'categoria' => [EntityKind::Category],
        ];
    }

    /** Cria no banco uma entidade do tipo (pela factory), com os atributos pedidos. */
    protected function criarEntidade(EntityKind $kind, array $atributos = []): Model
    {
        return $kind->modelClass()::factory()->create($atributos);
    }

    /** O pedido de criação do tipo, só com o nome (o resto no padrão). */
    protected function novaEntidade(EntityKind $kind, string $nome): NewEntity
    {
        return match ($kind) {
            EntityKind::Member => NewEntity::member($nome),
            EntityKind::Origin => NewEntity::origin($nome),
            EntityKind::Category => NewEntity::category($nome),
        };
    }

    /**
     * Quais campos diferem entre o antes e o depois de uma mudança, em ordem alfabética.
     *
     * @return list<string>
     */
    protected function camposAlterados(ReceiptChange|EntityChange $mudanca): array
    {
        $campos = [];

        foreach ($mudanca->after ?? [] as $campo => $valor) {
            if (($mudanca->before[$campo] ?? null) !== $valor) {
                $campos[] = $campo;
            }
        }

        sort($campos);

        return $campos;
    }
}
