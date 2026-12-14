<?php

namespace App\Http\Presenters;

use App\Domain\Enums\AuditAction;
use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\EntityKind;
use App\Domain\Enums\OriginKind;
use App\Domain\Enums\Role;
use App\Domain\Support\Money;
use App\Domain\Support\Period;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Transforma linhas de `audit_logs` no que a tela de histórico mostra (F6-05): quem, quando, o que fez, em qual item
 * e o que mudou, tudo já em português. O navegador recebe só este texto, nunca o `before`/`after` cru.
 *
 * Devedor, origem e categoria aparecem com o nome **de hoje** (a linha guarda o id). Numa renomeação, o nome antigo
 * e o novo vêm da própria linha.
 */
final class AuditLogPresenter
{
    /** Os campos que aparecem, na ordem em que aparecem. O que não está aqui (como `group_id`) é interno. */
    private const FIELDS = [
        'movement' => [
            'value' => 'Valor', 'installment' => 'Parcela', 'period' => 'Competência', 'date_buy' => 'Data da compra',
            'member_id' => 'Devedor', 'origin_id' => 'Origem', 'category_id' => 'Categoria', 'description' => 'Descrição',
        ],
        'receipt' => [
            'value' => 'Valor', 'period' => 'Competência', 'date_receipt' => 'Recebido em', 'member_id' => 'Devedor',
            'description' => 'Descrição',
        ],
        'member' => ['name' => 'Nome', 'aliases' => 'Apelidos'],
        'origin' => ['name' => 'Nome', 'kind' => 'Tipo', 'payday' => 'Dia de vencimento', 'member_id' => 'Titular'],
        'category' => ['name' => 'Nome'],
        'user' => ['name' => 'Nome', 'email' => 'E-mail', 'role' => 'Papel'],
    ];

    /** Por tipo de item: o campo que marca a situação, e como se chama estar sem e com ele. */
    private const STATUS = [
        'movement' => ['deleted_at', 'Ativo', 'Apagado'],
        'receipt' => ['deleted_at', 'Ativo', 'Apagado'],
        'member' => ['archived_at', 'Ativo', 'Arquivado'],
        'origin' => ['archived_at', 'Ativa', 'Arquivada'],
        'category' => ['archived_at', 'Ativa', 'Arquivada'],
        'user' => ['disabled_at', 'Ativa', 'Desativada'],
    ];

    /** @var array<string, array<int, string>> nomes de hoje, por tipo de entidade e id */
    private array $names = [];

    /**
     * Carrega de uma vez os nomes citados nas linhas da página, para não consultar linha por linha.
     *
     * @param  Collection<int, AuditLog>  $logs
     */
    public function prepare(Collection $logs): void
    {
        foreach (EntityKind::cases() as $kind) {
            $field = $kind->value.'_id';

            $ids = $logs
                ->flatMap(fn (AuditLog $log): array => [$log->before[$field] ?? null, $log->after[$field] ?? null])
                ->filter()
                ->unique()
                ->values();

            $this->names[$kind->value] = $ids->isEmpty()
                ? []
                : $kind->modelClass()::query()->whereKey($ids->all())->pluck('name', 'id')->all();
        }
    }

    /**
     * @return array{id: int, at: string, author: string, source: string, action: string, subject: string,
     *     summary: string|null, is_new: bool, changes: list<array{field: string, from: string|null, to: string|null}>}
     */
    public function row(AuditLog $log): array
    {
        $subject = AuditSubject::from($log->subject_type);
        $state = $log->after ?? $log->before ?? [];

        return [
            'id' => (int) $log->id,
            'at' => $log->created_at->format('d/m/Y H:i'),
            'author' => $this->author($log),
            'source' => $log->user_id !== null ? 'panel' : 'telegram',
            'action' => $this->action(AuditAction::from($log->action)),
            'subject' => $this->subject($subject).' #'.$log->subject_id,
            'summary' => $this->summary($subject, $state),
            'is_new' => $log->before === null,
            'changes' => $this->changes($subject, $log->before, $log->after ?? []),
        ];
    }

    private function author(AuditLog $log): string
    {
        if ($log->user_id !== null) {
            return $log->panelUser->name;
        }

        $person = $log->telegramUser;

        return $person->name
            ?: ($person->username !== null ? '@'.$person->username : 'Pessoa do Telegram #'.$person->id);
    }

    private function action(AuditAction $action): string
    {
        return match ($action) {
            AuditAction::Create => 'Criou',
            AuditAction::Update => 'Alterou',
            AuditAction::Delete => 'Apagou',
            AuditAction::Archive => 'Arquivou',
            AuditAction::Unarchive => 'Desarquivou',
            AuditAction::Undo => 'Desfez',
            AuditAction::Disable => 'Desativou',
            AuditAction::Enable => 'Reativou',
        };
    }

    private function subject(AuditSubject $subject): string
    {
        return match ($subject) {
            AuditSubject::Movement => 'Lançamento',
            AuditSubject::Receipt => 'Recebimento',
            AuditSubject::Member => 'Devedor',
            AuditSubject::Origin => 'Origem',
            AuditSubject::Category => 'Categoria',
            AuditSubject::User => 'Conta',
        };
    }

    /**
     * Como a pessoa reconhece o item: a parcela e o valor de um lançamento, o nome de um cadastro.
     *
     * @param  array<string, mixed>  $state
     */
    private function summary(AuditSubject $subject, array $state): ?string
    {
        $fields = match ($subject) {
            AuditSubject::Movement => ['installment', 'period', 'value', 'member_id'],
            AuditSubject::Receipt => ['period', 'value', 'member_id'],
            default => ['name'],
        };

        $parts = array_filter(array_map(fn (string $field): ?string => $this->format($field, $state[$field] ?? null), $fields));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Na criação, tudo o que veio preenchido; depois disso, só o que mudou.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     * @return list<array{field: string, from: string|null, to: string|null}>
     */
    private function changes(AuditSubject $subject, ?array $before, array $after): array
    {
        $changes = [];

        foreach (self::FIELDS[$subject->value] as $field => $label) {
            $from = $before[$field] ?? null;
            $to = $after[$field] ?? null;

            if ($from === $to) {
                continue;
            }

            $change = ['field' => $label, 'from' => $this->format($field, $from), 'to' => $this->format($field, $to)];

            // Vazio dos dois lados (nulo, texto em branco, lista sem nada) não é mudança.
            if ($change['from'] !== null || $change['to'] !== null) {
                $changes[] = $change;
            }
        }

        [$flag, $without, $with] = self::STATUS[$subject->value];

        if ((($before[$flag] ?? null) === null) !== (($after[$flag] ?? null) === null)) {
            $changes[] = [
                'field' => 'Situação',
                'from' => ($before[$flag] ?? null) === null ? $without : $with,
                'to' => ($after[$flag] ?? null) === null ? $without : $with,
            ];
        }

        if (($after['password_changed'] ?? false) === true) {
            $changes[] = ['field' => 'Senha', 'from' => null, 'to' => 'trocada'];
        }

        return $changes;
    }

    private function format(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return match ($field) {
            'value' => Money::of((string) $value)->format(),
            'date_buy', 'date_receipt' => CarbonImmutable::parse((string) $value)->format('d/m/Y'),
            'period' => Period::tryParse((string) $value)?->label() ?? (string) $value,
            'member_id' => $this->name(EntityKind::Member, (int) $value),
            'origin_id' => $this->name(EntityKind::Origin, (int) $value),
            'category_id' => $this->name(EntityKind::Category, (int) $value),
            'aliases' => implode(', ', (array) $value),
            'kind' => OriginKind::tryFrom((string) $value)?->label() ?? (string) $value,
            'role' => match (Role::tryFrom((string) $value)) {
                Role::Admin => 'Administrador',
                Role::Viewer => 'Visualizador',
                null => (string) $value,
            },
            default => (string) $value,
        };
    }

    private function name(EntityKind $kind, int $id): string
    {
        return $this->names[$kind->value][$id] ?? "#{$id}";
    }
}
