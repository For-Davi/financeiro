<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Support\ToolArguments;
use App\Ai\Tools\Support\ToolPresenter;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\NameResolutionStatus;
use App\Domain\Services\NameCandidate;
use App\Domain\Services\NameResolver;
use App\Models\Origin;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * `find_entities` (seção 8.2): acha devedor, origem ou categoria pelo nome ou apelido. É o que o prompt manda
 * usar antes de dizer que um cadastro não existe (o catálogo do prompt só traz os **ativos**).
 *
 * Aproximação nunca resolve sozinha (seção 7, regra 5): só `exato` pode ser usado sem perguntar.
 */
final class FindEntitiesTool extends ReadTool
{
    /** Quantos candidatos mostrar. */
    private const LIMIT = 8;

    public function __construct(
        private readonly NameResolver $names,
        private readonly ToolArguments $args,
    ) {}

    public function name(): string
    {
        return 'find_entities';
    }

    public function description(): Stringable|string
    {
        return 'Procura devedor, origem (cartão, banco, lote) ou categoria pelo nome ou apelido, inclusive os arquivados. '
            .'Devolve id, nome e se a busca deu resultado exato, ambíguo, parecido ou nenhum. Use antes de dizer que um cadastro não existe.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(EntityKind::class)->description('Tipo de cadastro.')->required(),
            'query' => $schema->string()->description('Nome ou apelido a procurar.')->required(),
        ];
    }

    protected function run(Request $request): array
    {
        $kind = $this->args->enum($request, 'kind', EntityKind::class)
            ?? throw new ToolInputException('kind é obrigatório: member, origin ou category.');
        $query = $this->args->text($request, 'query', 80)
            ?? throw new ToolInputException('query é obrigatório: o nome a procurar.');

        $resolution = $this->names->resolve($kind, $query, includeArchived: true, limit: self::LIMIT);
        $ambiguous = $resolution->status === NameResolutionStatus::Candidates
            && array_filter($resolution->candidates, fn (NameCandidate $c): bool => $c->score < 100) === [];

        $origins = $kind === EntityKind::Origin && $resolution->candidates !== []
            ? Origin::query()->with('member:id,name')->whereIn('id', array_map(fn (NameCandidate $c): int => $c->id, $resolution->candidates))->get()->keyBy('id')
            : collect();

        return [
            'tipo' => $kind->label(),
            'busca' => $query,
            'resultado' => match (true) {
                $resolution->isExact() => 'exato',
                $ambiguous => 'ambiguo',
                $resolution->isNone() => 'nenhum',
                default => 'parecido',
            },
            'orientacao' => match (true) {
                $resolution->isExact() => 'Um só cadastro com esse nome: use o id.',
                $ambiguous => 'Mais de um cadastro com esse nome exato: pergunte ao usuário qual é e use o id.',
                $resolution->isNone() => 'Nada parecido: diga que não existe e ofereça criar o cadastro.',
                default => 'Nenhum nome igual, só parecidos: peça ao usuário para confirmar qual é antes de usar.',
            },
            'candidatos' => array_map(function (NameCandidate $candidate) use ($origins): array {
                $origin = $origins->get($candidate->id);

                return ToolPresenter::compact([
                    'id' => $candidate->id,
                    'nome' => ToolPresenter::text($candidate->name, 60),
                    'apelido_que_casou' => ToolPresenter::text($candidate->alias, 60),
                    'parecido_com_a_busca' => $candidate->score,
                    'arquivado' => $candidate->archived ? true : null,
                    'tipo_da_origem' => $origin?->kind->label(),
                    'vencimento_dia' => $origin?->payday,
                    'titular' => ToolPresenter::text($origin?->member?->name, 60),
                ]);
            }, $resolution->candidates),
        ];
    }
}
