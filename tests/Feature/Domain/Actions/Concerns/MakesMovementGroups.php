<?php

namespace Tests\Feature\Domain\Actions\Concerns;

use App\Domain\Actions\MovementChange;
use App\Models\Member;
use App\Models\Movement;
use Illuminate\Support\Str;

/** Apoio dos testes das Actions de lançamento: monta grupos de parcelas e tira "fotos" do banco. */
trait MakesMovementGroups
{
    /**
     * Cria `$total` parcelas de um mesmo grupo, da última para a primeira: assim os IDs **não**
     * seguem a ordem das parcelas, e um teste que dependa da ordem pega quem ordena pelo ID ou
     * pelo texto `"10/12"`. Sem origem nem categoria (o que o teste precisar vem em `$attributes`).
     *
     * @param  array<string, mixed>  $attributes  aplicado a todas as parcelas
     * @return list<Movement> na ordem das parcelas (1, 2, … N)
     */
    protected function makeGroup(int $total, string $firstPeriod = '2027-01', ?Member $member = null, array $attributes = []): array
    {
        $groupId = (string) Str::uuid();
        $member ??= Member::factory()->create();
        $rows = [];

        foreach (range($total, 1) as $number) {
            $rows[$number] = Movement::factory()
                ->for($member)
                ->withoutOrigin()
                ->withoutCategory()
                ->installment($number, $total, $firstPeriod, $groupId)
                ->state($attributes)
                ->create();
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * Todas as linhas do banco, inclusive as apagadas, como `MovementChange::snapshot()` com o ID.
     * Para provar que uma operação recusada não mudou nada.
     *
     * @return list<array<string, mixed>>
     */
    protected function estadoDosLancamentos(): array
    {
        return Movement::query()
            ->withTrashed()
            ->orderBy('id')
            ->get()
            ->map(fn (Movement $m): array => ['id' => (int) $m->id] + MovementChange::snapshot($m))
            ->all();
    }

    /**
     * Quais campos diferem entre o antes e o depois de uma mudança, em ordem alfabética.
     *
     * @return list<string>
     */
    protected function camposAlterados(MovementChange $mudanca): array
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
