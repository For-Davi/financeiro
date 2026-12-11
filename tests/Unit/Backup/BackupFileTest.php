<?php

namespace Tests\Unit\Backup;

use App\Domain\Backup\BackupFile;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** F4-04: o nome do arquivo de backup é a fonte da data (e do banco). Puro: sem banco nem aplicação. */
class BackupFileTest extends TestCase
{
    public function test_o_nome_leva_o_banco_a_data_e_a_hora(): void
    {
        $nome = BackupFile::nameFor('financeiro', CarbonImmutable::parse('2026-12-11 03:07:09'));

        $this->assertSame('financeiro-20261211-030709.sql.gz', $nome);
    }

    public function test_le_de_volta_o_banco_e_o_momento_do_nome(): void
    {
        $arquivo = BackupFile::fromPath('/qualquer/pasta/financeiro-20261211-030709.sql.gz');

        $this->assertNotNull($arquivo);
        $this->assertSame('financeiro', $arquivo->database);
        $this->assertSame('2026-12-11 03:07:09', $arquivo->at->format('Y-m-d H:i:s'));
        $this->assertSame('financeiro-20261211-030709.sql.gz', $arquivo->name());
        $this->assertSame(0, $arquivo->size, 'arquivo que não existe tem tamanho 0');
    }

    public function test_nome_de_banco_com_hifen_e_numeros_nao_confunde_a_data(): void
    {
        $arquivo = BackupFile::fromPath('meu-banco-2026-20261211-030709.sql.gz');

        $this->assertSame('meu-banco-2026', $arquivo?->database);
        $this->assertSame('2026-12-11', $arquivo?->at->format('Y-m-d'));
    }

    public function test_o_tamanho_vem_do_arquivo_real(): void
    {
        $caminho = tempnam(sys_get_temp_dir(), 'bkp');
        $nome = dirname($caminho).'/financeiro-20261211-030709.sql.gz';
        rename($caminho, $nome);
        file_put_contents($nome, str_repeat('x', 1234));

        try {
            $this->assertSame(1234, BackupFile::fromPath($nome)?->size);
        } finally {
            unlink($nome);
        }
    }

    /** @return array<string, array{string}> */
    public static function naoSaoBackup(): array
    {
        return [
            'sem data' => ['financeiro.sql.gz'],
            'sem compressão' => ['financeiro-20261211-030709.sql'],
            'outra extensão' => ['financeiro-20261211-030709.zip'],
            'mês 13' => ['financeiro-20261313-030709.sql.gz'],
            'dia 32' => ['financeiro-20261232-030709.sql.gz'],
            'hora 25' => ['financeiro-20261211-250709.sql.gz'],
            'minuto 61' => ['financeiro-20261211-036109.sql.gz'],
            '30 de fevereiro' => ['financeiro-20260230-030709.sql.gz'],
            'temporário' => ['.tmp-ab12cd34.sql.gz'],
            'sem banco' => ['-20261211-030709.sql.gz'],
            'data curta' => ['financeiro-2026121-030709.sql.gz'],
            'cópia com .bak' => ['financeiro-20261211-030709.sql.gz.bak'],
            'cópia com til' => ['financeiro-20261211-030709.sql.gz~'],
            'extensão com letra a mais' => ['financeiro-20261211-030709.sql.gzz'],
            'texto qualquer' => ['notas.txt'],
        ];
    }

    #[DataProvider('naoSaoBackup')]
    public function test_o_que_nao_segue_o_padrao_nao_e_um_backup(string $nome): void
    {
        $this->assertNull(BackupFile::fromPath('/pasta/'.$nome));
    }
}
