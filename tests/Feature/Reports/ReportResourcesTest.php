<?php

namespace Tests\Feature\Reports;

use App\Domain\Enums\ReportType;
use App\Domain\Reports\ReportFilter;
use App\Domain\Reports\ReportResources;
use App\Domain\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A folga de memória e de tempo para gerar relatórios grandes (F6-09). Os limites do PHP voltam ao que eram depois. */
class ReportResourcesTest extends TestCase
{
    use RefreshDatabase;

    private string $memoria;

    private string $tempo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->memoria = (string) ini_get('memory_limit');
        $this->tempo = (string) ini_get('max_execution_time');
        config(['financeiro.reports.memory_limit' => '1536M', 'financeiro.reports.time_limit' => 600]);
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoria);
        set_time_limit((int) $this->tempo);

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function limitesDeMemoria(): iterable
    {
        yield 'abaixo: sobe' => ['1024M', '1536M'];
        yield 'acima: fica' => ['2048M', '2048M'];
        yield 'sem limite: fica' => ['-1', '-1'];
    }

    #[DataProvider('limitesDeMemoria')]
    public function test_a_memoria_so_aumenta(string $antes, string $depois): void
    {
        ini_set('memory_limit', $antes);

        ReportResources::reserve();

        $this->assertSame($depois, ini_get('memory_limit'));
    }

    /** @return iterable<string, array{int, string}> */
    public static function limitesDeTempo(): iterable
    {
        yield 'na linha de comando, sem limite, continua sem' => [0, '0'];
        yield 'na web, sobe' => [30, '600'];
        yield 'já maior, fica' => [900, '900'];
    }

    #[DataProvider('limitesDeTempo')]
    public function test_o_tempo_so_aumenta_e_nao_cria_limite(int $antes, string $depois): void
    {
        set_time_limit($antes);

        ReportResources::reserve();

        $this->assertSame($depois, ini_get('max_execution_time'));
    }

    public function test_o_relatorio_reserva_a_folga(): void
    {
        ini_set('memory_limit', '1024M');

        app(ReportService::class)->report(ReportType::Debts, new ReportFilter);

        $this->assertSame('1536M', ini_get('memory_limit'));
    }
}
