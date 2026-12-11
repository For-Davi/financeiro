<?php

namespace Tests\Unit\Backup;

use App\Domain\Backup\BackupFile;
use App\Domain\Backup\BackupRetention;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** F4-04: a regra de retenção (os N mais recentes + o último de cada um dos M meses mais novos). Pura: só decide. */
class BackupRetentionTest extends TestCase
{
    /** @param list<string> $datas `Y-m-d` (às 03:00) */
    private function arquivos(array $datas): array
    {
        return array_map(
            fn (string $data): BackupFile => new BackupFile('/b/financeiro-'.str_replace('-', '', $data).'-030000.sql.gz', 'financeiro', CarbonImmutable::parse($data.' 03:00:00')),
            $datas,
        );
    }

    /** @param list<BackupFile> $apagar @return list<string> `Y-m-d` */
    private function datas(array $apagar): array
    {
        return array_map(fn (BackupFile $f): string => $f->at->format('Y-m-d'), $apagar);
    }

    /** Um backup por dia, de `$de` a `$ate` (inclusive). */
    private function diarios(string $de, string $ate): array
    {
        $datas = [];

        for ($dia = CarbonImmutable::parse($de); $dia <= CarbonImmutable::parse($ate); $dia = $dia->addDay()) {
            $datas[] = $dia->toDateString();
        }

        return $this->arquivos($datas);
    }

    public function test_sem_backups_nao_ha_o_que_apagar(): void
    {
        $this->assertSame([], BackupRetention::toDelete([], 14, 6));
    }

    public function test_com_menos_que_o_limite_nada_e_apagado(): void
    {
        $this->assertSame([], BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-10'), 14, 0));
    }

    public function test_guarda_os_n_mais_recentes_e_apaga_o_resto_do_mais_novo_ao_mais_antigo(): void
    {
        $apagar = BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-20'), 14, 0);

        $this->assertSame(['2026-12-06', '2026-12-05', '2026-12-04', '2026-12-03', '2026-12-02', '2026-12-01'], $this->datas($apagar));
    }

    public function test_exatamente_no_limite_nada_e_apagado_e_um_a_mais_apaga_so_o_mais_antigo(): void
    {
        $this->assertSame([], BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-14'), 14, 0));
        $this->assertSame(['2026-12-01'], $this->datas(BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-15'), 14, 0)));
    }

    public function test_guarda_tambem_o_ultimo_backup_de_cada_um_dos_meses_mais_novos(): void
    {
        // Um por dia de 01/09 a 11/12. Os 3 mais recentes são 11, 10 e 09/12; os meses guardados: dezembro (o 11/12, que já
        // ficou), novembro (30/11) e outubro (31/10).
        $apagar = BackupRetention::toDelete($this->diarios('2026-09-01', '2026-12-11'), 3, 3);
        $guardados = array_diff(
            array_map(fn (BackupFile $f): string => $f->at->format('Y-m-d'), $this->diarios('2026-09-01', '2026-12-11')),
            $this->datas($apagar),
        );

        $this->assertEqualsCanonicalizing(['2026-12-11', '2026-12-10', '2026-12-09', '2026-11-30', '2026-10-31'], array_values($guardados));
    }

    public function test_mes_sem_nenhum_backup_nao_ocupa_vaga(): void
    {
        // Dezembro, outubro e agosto: sem novembro nem setembro. Com 2 meses guardam-se o último de dezembro (11/12) e o de
        // outubro (20/10); agosto sai, e os outros de dezembro e outubro também.
        $arquivos = $this->arquivos(['2026-12-11', '2026-12-01', '2026-10-20', '2026-10-05', '2026-08-15']);

        $this->assertSame(['2026-12-01', '2026-10-05', '2026-08-15'], $this->datas(BackupRetention::toDelete($arquivos, 1, 2)));
    }

    public function test_o_mais_recente_nunca_e_apagado_mesmo_com_limite_zero(): void
    {
        $apagar = BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-05'), 0, 0);

        $this->assertSame(['2026-12-04', '2026-12-03', '2026-12-02', '2026-12-01'], $this->datas($apagar));
    }

    public function test_limite_negativo_vale_como_um(): void
    {
        $this->assertSame(['2026-12-01'], $this->datas(BackupRetention::toDelete($this->diarios('2026-12-01', '2026-12-02'), -5, -5)));
    }

    public function test_a_ordem_da_lista_de_entrada_nao_muda_o_resultado(): void
    {
        $arquivos = $this->diarios('2026-12-01', '2026-12-20');
        $embaralhado = array_reverse($arquivos);
        shuffle($embaralhado);

        $this->assertSame(
            $this->datas(BackupRetention::toDelete($arquivos, 5, 0)),
            $this->datas(BackupRetention::toDelete($embaralhado, 5, 0)),
        );
    }

    public function test_dois_backups_no_mesmo_dia_contam_cada_um_e_o_ultimo_do_mes_e_o_mais_tarde(): void
    {
        $manha = new BackupFile('/b/a.sql.gz', 'financeiro', CarbonImmutable::parse('2026-11-30 03:00:00'));
        $noite = new BackupFile('/b/b.sql.gz', 'financeiro', CarbonImmutable::parse('2026-11-30 22:00:00'));
        $dezembro = new BackupFile('/b/c.sql.gz', 'financeiro', CarbonImmutable::parse('2026-12-01 03:00:00'));

        $apagar = BackupRetention::toDelete([$manha, $noite, $dezembro], 1, 2);

        $this->assertSame(['/b/a.sql.gz'], array_map(fn (BackupFile $f): string => $f->path, $apagar));
    }

    public function test_o_mesmo_mes_de_anos_diferentes_conta_como_meses_diferentes(): void
    {
        // Janeiro de 2026 e janeiro de 2025 são dois meses: com 2 guardas, os dois ficam.
        $arquivos = $this->arquivos(['2026-01-20', '2026-01-10', '2025-01-25', '2025-01-05']);

        $this->assertSame(['2026-01-10', '2025-01-05'], $this->datas(BackupRetention::toDelete($arquivos, 1, 2)));
    }

    public function test_sem_guarda_mensal_so_vale_a_janela_curta(): void
    {
        $apagar = BackupRetention::toDelete($this->arquivos(['2026-12-11', '2026-11-30', '2026-10-31']), 1, 0);

        $this->assertSame(['2026-11-30', '2026-10-31'], $this->datas($apagar));
    }
}
