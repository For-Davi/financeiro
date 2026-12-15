<?php

namespace App\Domain\Legacy;

use App\Domain\Enums\AuditSubject;
use App\Domain\Enums\OriginKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Copia members → categories → origins → movements → receipts do banco legado para o novo,
 * PRESERVANDO os IDs e normalizando formatos (PROJETO.md, seção 10, passo 4).
 *
 * Regras:
 *  - O banco legado só é LIDO. Tudo que é gravado no novo roda em UMA transação: se algo
 *    não puder ser importado, nada fica gravado.
 *  - Dado estranho mas representável entra (como está ou como NULL) e vira um "suspeito"
 *    para revisão humana; o importador nunca corrige sozinho nem adivinha agrupamento.
 *  - Dado que não cabe no schema novo (período ilegível, nome > 120 caracteres, parcela com
 *    mais de 10 caracteres) bloqueia a importação inteira, listando todas as linhas de uma vez.
 *  - `--dry-run` executa o mesmo caminho e desfaz a transação no fim.
 *  - Usa o query builder (e não os models) para inserir `id`, `created_at` e `updated_at` do
 *    legado literalmente. O fuso desses timestamps é o do legado (copiados sem conversão).
 */
class LegacyImporter
{
    /** Na ordem das chaves estrangeiras. */
    public const TABLES = ['members', 'categories', 'origins', 'movements', 'receipts'];

    private const NAME_MAX = 120;

    private const INSTALLMENT_MAX = 10;

    private const TEXT_MAX_BYTES = 65535;

    private const YEAR_MIN = 2000;

    private const YEAR_MAX = 2100;

    private const CHUNK = 200;

    /** @var list<LegacySuspect> */
    private array $suspects = [];

    /** @var list<string> */
    private array $problems = [];

    /** @var array<string, array{read: int, imported: int}> */
    private array $stats = [];

    /** @var array<string, array<int, true>> IDs já importados, por tabela (para achar referências órfãs) */
    private array $ids = [];

    public function __construct(
        private readonly Connection $legacy,
        private readonly Connection $target,
    ) {}

    /**
     * @throws LegacyImportException trava de segurança ou linhas que não cabem no schema novo
     */
    public function import(bool $dryRun = false, bool $fresh = false): LegacyImportResult
    {
        $this->suspects = $this->problems = $this->stats = $this->ids = [];

        LegacyPreconditions::assertSeparate($this->legacy, $this->target);
        LegacyPreconditions::assertTablesExist($this->legacy);

        $this->target->beginTransaction();

        try {
            $fresh ? $this->wipeTarget() : $this->assertTargetIsEmpty();

            $this->importMembers();
            $this->importCategories();
            $this->importOrigins();
            $this->importMovements();
            $this->importReceipts();
            $this->assertTargetMatchesWhatWasImported();

            if ($this->problems !== []) {
                throw new LegacyImportException(
                    sprintf('Importação abortada: %d problema(s) impedem a cópia; nada foi gravado.', count($this->problems)),
                    $this->problems,
                );
            }

            $result = new LegacyImportResult($this->stats, $this->suspects, $dryRun);

            $dryRun ? $this->target->rollBack() : $this->target->commit();

            return $result;
        } catch (Throwable $e) {
            // Sem efeito se a transação já foi desfeita (rollBack ignora nível 0).
            $this->target->rollBack();

            throw $e;
        }
    }

    // ---------------------------------------------------------------------
    // Travas
    // ---------------------------------------------------------------------

    private function assertTargetIsEmpty(): void
    {
        foreach (self::TABLES as $table) {
            if ($this->target->table($table)->exists()) {
                throw new LegacyImportException(sprintf(
                    'A tabela %s do banco novo já tem linhas (inclusive apagadas). Use --fresh para recomeçar do zero.',
                    $table,
                ));
            }
        }
    }

    /**
     * 🔒 `--fresh` só vale enquanto nem o bot nem o painel gravaram nada: se já existe auditoria,
     * há dados novos que não vêm do legado e apagá-los seria perda de informação.
     */
    private function wipeTarget(): void
    {
        // Contas do painel não contam: não são dados que o legado teria, e o `--fresh` não as apaga.
        if ($this->target->table('audit_logs')->where('subject_type', '!=', AuditSubject::User->value)->exists()) {
            throw new LegacyImportException(
                '--fresh recusado: audit_logs já tem registros, ou seja, há dados gravados pelo bot ou pelo painel que não existem '
                .'no legado. Apagar as tabelas de domínio destruiria esse trabalho.'
            );
        }

        foreach (array_reverse(self::TABLES) as $table) {
            $this->target->table($table)->delete();
        }
    }

    // ---------------------------------------------------------------------
    // Tabelas
    // ---------------------------------------------------------------------

    private function importMembers(): void
    {
        $this->copy('members', function (array $r): ?array {
            $id = (int) $r['id'];
            $name = $this->name('members', $id, $r['name'] ?? null);

            if ($name === null) {
                return null;
            }

            $this->ids['members'][$id] = true;

            return [
                'id' => $id,
                'name' => $name,
                'aliases' => null,
                'archived_at' => null,
                'created_at' => $r['created_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ];
        });
    }

    private function importCategories(): void
    {
        $this->copy('categories', function (array $r): ?array {
            $id = (int) $r['id'];
            $name = $this->name('categories', $id, $r['name'] ?? null);

            if ($name === null) {
                return null;
            }

            $this->ids['categories'][$id] = true;

            return [
                'id' => $id,
                'name' => $name,
                'archived_at' => null,
                'created_at' => $r['created_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ];
        });
    }

    private function importOrigins(): void
    {
        $this->copy('origins', function (array $r): ?array {
            $id = (int) $r['id'];
            $name = $this->name('origins', $id, $r['name'] ?? null);

            if ($name === null) {
                return null;
            }

            $rawPayday = $r['payday'] ?? null;
            $payday = LegacyNormalizer::payday($rawPayday);

            // No legado `payday` é NOT NULL; no novo é opcional. Valor presente e fora de 1–31 vira NULL + suspeito.
            if ($rawPayday !== null && $payday === null) {
                $this->suspect('origins', $id, SuspectType::PaydayInvalid, "payday original: '{$this->excerpt($rawPayday)}'");
            }

            $this->ids['origins'][$id] = true;

            return [
                'id' => $id,
                'name' => $name,
                'kind' => OriginKind::Other->value,
                'payday' => $payday,
                'member_id' => $this->reference('origins', $id, 'member_id', $r['member_id'] ?? null, 'members'),
                'archived_at' => null,
                'created_at' => $r['created_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ];
        });
    }

    private function importMovements(): void
    {
        $this->copy('movements', function (array $r): ?array {
            $id = (int) $r['id'];
            $value = (string) $r['value'];
            $period = $this->period('movements', $id, $r['period'] ?? null);
            $description = $this->text('movements', $id, 'description', $r['description'] ?? null);
            $installment = $this->installment('movements', $id, $r['installment'] ?? null);

            if ($period === null || $installment === false || $description === false) {
                return null;
            }

            if (bccomp($value, '0', 2) <= 0) {
                $this->suspect('movements', $id, SuspectType::ValueNotPositive, "valor {$value}");
            }

            $dateBuy = $this->date('movements', $id, 'date_buy', $r['date_buy'] ?? null);

            if ($dateBuy !== null && $period < substr($dateBuy, 0, 7)) {
                $this->suspect('movements', $id, SuspectType::PeriodBeforePurchase, "período {$period}, compra em {$dateBuy}");
            }

            $groupId = $r['group_id'] ?? null;

            if ($groupId !== null && ! Str::isUuid((string) $groupId)) {
                $this->suspect('movements', $id, SuspectType::GroupIdInvalid, "group_id original: '{$this->excerpt($groupId)}'");
                $groupId = null;
            }

            // Só dá para saber se a parcela está "sem grupo" depois de limpar o group_id.
            if ($groupId === null && $installment !== null
                && preg_match('/^\d+\/(\d+)$/', $installment, $m) === 1 && (int) $m[1] > 1) {
                $this->suspect('movements', $id, SuspectType::InstallmentWithoutGroup, "parcela {$installment} sem group_id");
            }

            return [
                'id' => $id,
                'group_id' => $groupId,
                'value' => $value,
                'date_buy' => $dateBuy,
                'period' => $period,
                'member_id' => $this->reference('movements', $id, 'member_id', $r['member_id'] ?? null, 'members'),
                'origin_id' => $this->reference('movements', $id, 'origin_id', $r['origin_id'] ?? null, 'origins'),
                'category_id' => $this->reference('movements', $id, 'category_id', $r['category_id'] ?? null, 'categories'),
                'description' => $description,
                'installment' => $installment,
                'deleted_at' => null,
                'created_at' => $r['created_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ];
        });
    }

    private function importReceipts(): void
    {
        $this->copy('receipts', function (array $r): ?array {
            $id = (int) $r['id'];
            $value = (string) $r['value'];
            $period = $this->period('receipts', $id, $r['period'] ?? null);

            if ($period === null) {
                return null;
            }

            if (bccomp($value, '0', 2) <= 0) {
                $this->suspect('receipts', $id, SuspectType::ValueNotPositive, "valor {$value}");
            }

            return [
                'id' => $id,
                'value' => $value,
                'period' => $period,
                'date_receipt' => $this->date('receipts', $id, 'date_receipt', $r['date_receipt'] ?? null),
                'member_id' => $this->reference('receipts', $id, 'member_id', $r['member_id'] ?? null, 'members'),
                'description' => null,
                'deleted_at' => null,
                'created_at' => $r['created_at'] ?? null,
                'updated_at' => $r['updated_at'] ?? null,
            ];
        });
    }

    // ---------------------------------------------------------------------
    // Cópia e normalização
    // ---------------------------------------------------------------------

    /**
     * Lê a tabela do legado em lotes (por id) e grava as linhas mapeadas. `$map` devolve a linha
     * nova, ou `null` quando a linha não pode ser importada (o problema já foi registrado).
     *
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $map
     */
    private function copy(string $table, callable $map): void
    {
        $this->stats[$table] = ['read' => 0, 'imported' => 0];

        $this->legacy->table($table)->chunkById(self::CHUNK, function (Collection $rows) use ($table, $map): void {
            $batch = [];

            foreach ($rows as $row) {
                $this->stats[$table]['read']++;
                $mapped = $map((array) $row);

                if ($mapped !== null) {
                    $batch[] = $mapped;
                }
            }

            if ($batch !== []) {
                $this->target->table($table)->insert($batch);
                $this->stats[$table]['imported'] += count($batch);
            }
        });
    }

    private function name(string $table, int $id, mixed $raw): ?string
    {
        $name = (string) $raw;

        if (mb_strlen($name) > self::NAME_MAX) {
            $this->problem($table, $id, sprintf('nome com %d caracteres (máximo %d)', mb_strlen($name), self::NAME_MAX));

            return null;
        }

        return $name;
    }

    /** `YYYY-MM`, ou `null` (e um problema bloqueante) se o texto não for um mês válido. */
    private function period(string $table, int $id, mixed $raw): ?string
    {
        $period = LegacyNormalizer::period($raw);

        if ($period === null) {
            $this->problem($table, $id, "período ilegível: '{$this->excerpt($raw)}'");

            return null;
        }

        $year = (int) substr($period, 0, 4);

        if ($year < self::YEAR_MIN || $year > self::YEAR_MAX) {
            $this->suspect($table, $id, SuspectType::PeriodImplausible, "período {$period}");
        }

        return $period;
    }

    /** `Y-m-d` ou `null`; texto ilegível vira `null` + suspeito (a coluna aceita NULL). */
    private function date(string $table, int $id, string $column, mixed $raw): ?string
    {
        $date = LegacyNormalizer::date($raw);

        if ($date === false) {
            $this->suspect($table, $id, SuspectType::DateInvalid, "{$column} original: '{$this->excerpt($raw)}'");

            return null;
        }

        return $date;
    }

    /**
     * `null` se não há parcela (ou estava em branco: vira NULL + suspeito); a parcela aparada;
     * ou `false` se não cabe em varchar(10) (problema bloqueante).
     */
    private function installment(string $table, int $id, mixed $raw): string|false|null
    {
        if ($raw === null) {
            return null;
        }

        $installment = trim((string) $raw);

        if ($installment === '') {
            $this->suspect($table, $id, SuspectType::InstallmentEmpty, 'parcela em branco');

            return null;
        }

        if (strlen($installment) > self::INSTALLMENT_MAX) {
            $this->problem($table, $id, sprintf('parcela com %d caracteres (máximo %d)', strlen($installment), self::INSTALLMENT_MAX));

            return false;
        }

        $valid = preg_match('/^(\d+)\/(\d+)$/', $installment, $m) === 1
            && (int) $m[1] >= 1 && (int) $m[1] <= (int) $m[2];

        if (! $valid) {
            $this->suspect($table, $id, SuspectType::InstallmentInvalid, "parcela original: '{$this->excerpt($installment)}'");
        }

        return $installment;
    }

    /** Texto livre (descrição): `false` se não cabe em TEXT (problema bloqueante). */
    private function text(string $table, int $id, string $column, mixed $raw): string|false|null
    {
        if ($raw === null) {
            return null;
        }

        if (strlen((string) $raw) > self::TEXT_MAX_BYTES) {
            $this->problem($table, $id, "{$column} com mais de ".self::TEXT_MAX_BYTES.' bytes');

            return false;
        }

        return (string) $raw;
    }

    /** Chave estrangeira: mantém o ID se o registro foi importado; senão NULL + suspeito. */
    private function reference(string $table, int $id, string $column, mixed $raw, string $parent): ?int
    {
        if ($raw === null) {
            return null;
        }

        $parentId = (int) $raw;

        if (isset($this->ids[$parent][$parentId])) {
            return $parentId;
        }

        $this->suspect($table, $id, SuspectType::OrphanReference, "{$column} {$parentId} não existe em {$parent}");

        return null;
    }

    // ---------------------------------------------------------------------
    // Registro de achados
    // ---------------------------------------------------------------------

    private function suspect(string $table, int $id, SuspectType $type, string $detail): void
    {
        $this->suspects[] = new LegacySuspect($table, $id, $type, $detail);
    }

    private function problem(string $table, int $id, string $detail): void
    {
        $this->problems[] = "{$table} #{$id}: {$detail}";
    }

    /** Trecho curto do valor original, para o relatório (nunca despeja campos longos). */
    private function excerpt(mixed $value): string
    {
        return mb_substr((string) $value, 0, 40);
    }

    /** Rede de segurança: o que está no banco novo tem que ser exatamente o que se mandou gravar. */
    private function assertTargetMatchesWhatWasImported(): void
    {
        foreach ($this->stats as $table => $stat) {
            $inTarget = $this->target->table($table)->count();

            if ($inTarget !== $stat['imported']) {
                $this->problem($table, 0, "banco novo tem {$inTarget} linha(s), mas o importador gravou {$stat['imported']}");
            }
        }
    }
}
