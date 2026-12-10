<?php

namespace App\Domain\Actions;

use App\Domain\Enums\EntityKind;
use App\Models\Category;
use App\Models\Member;
use App\Models\Origin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Cria um devedor, uma origem ou uma categoria (PROJETO.md, seção 7, regra 5). Numa transação;
 * devolve uma {@see EntityChange} com `before = null`.
 *
 * Recusa ({@see ActionException}, nada gravado): nome ou apelido vazio, sem letras/números ou com
 * mais de 120 caracteres; nome ou apelido que **já pertence** a outro do mesmo tipo (ativo; ver
 * {@see EntityNameGuard}); vencimento fora de 1–31; titular inexistente ou arquivado.
 *
 * Duas criações simultâneas do mesmo nome podem passar juntas (não há o que travar antes de a linha
 * existir, e o banco não tem unicidade); no uso deste sistema, um bot com poucos usuários, o risco é
 * aceito: o pior caso é um nome repetido, que o resolvedor trata como ambíguo.
 */
final class CreateEntity
{
    public const MIN_PAYDAY = 1;

    public const MAX_PAYDAY = 31;

    public function __construct(
        private readonly ActiveEntityGuard $guard,
        private readonly EntityNameGuard $names,
    ) {}

    /** @throws ActionException */
    public function handle(NewEntity $new): EntityChange
    {
        $this->names->assertValid($new->name);

        foreach ($new->aliases as $alias) {
            $this->names->assertValid($alias, 'apelido');
        }

        if ($new->payday !== null && ($new->payday < self::MIN_PAYDAY || $new->payday > self::MAX_PAYDAY)) {
            throw new ActionException(sprintf('O dia de vencimento deve ficar entre %d e %d.', self::MIN_PAYDAY, self::MAX_PAYDAY));
        }

        return DB::transaction(function () use ($new): EntityChange {
            if ($new->kind === EntityKind::Origin) {
                $this->guard->assertActive(EntityKind::Member, [$new->memberId]);
            }

            foreach ([$new->name, ...$new->aliases] as $text) {
                $this->names->assertFree($new->kind, $text);
            }

            return EntityChange::created($this->persist($new));
        });
    }

    private function persist(NewEntity $new): Model
    {
        return match ($new->kind) {
            EntityKind::Member => Member::create([
                'name' => $new->name,
                'aliases' => $new->aliases === [] ? null : $new->aliases,
            ]),
            EntityKind::Origin => Origin::create([
                'name' => $new->name,
                'kind' => $new->originKind,
                'payday' => $new->payday,
                'member_id' => $new->memberId,
            ]),
            EntityKind::Category => Category::create(['name' => $new->name]),
        };
    }
}
