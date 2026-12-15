<?php

namespace App\Http\Requests;

use App\Domain\Enums\ReportFormat;
use App\Domain\Enums\ReportType;
use App\Domain\Reports\ReportFilter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Baixar o que está filtrado no painel (F6-09): os filtros do dashboard mais `formato` (`pdf` ou `xlsx`) e, se quiser,
 * `tipo` (um {@see ReportType}; sem ele vale o primeiro de {@see DashboardRequest::reportTypes()}).
 */
class ReportDownloadRequest extends DashboardRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();

        return [
            ...$rules,
            // Aqui o id tem de existir: relatório de quem não existe não é um arquivo vazio.
            'devedor' => [...$rules['devedor'], 'exists:members,id'],
            'origem' => [...$rules['origem'], 'exists:origins,id'],
            'categoria' => [...$rules['categoria'], 'exists:categories,id'],
            'formato' => ['required', Rule::enum(ReportFormat::class)],
            'tipo' => ['nullable', Rule::enum(ReportType::class)],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                $type = $this->input('tipo');
                $filtered = $this->input('origem') !== null || $this->input('categoria') !== null;

                if ($filtered && is_string($type) && ReportType::tryFrom($type)?->acceptsMovementFilters() === false) {
                    $validator->errors()->add('tipo', 'Com filtro de origem ou categoria só valem os relatórios por origem e por categoria.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...parent::attributes(), 'formato' => 'formato', 'tipo' => 'tipo de relatório'];
    }

    public function reportType(): ReportType
    {
        $type = $this->validated('tipo');

        return $type === null ? $this->reportTypes()[0] : ReportType::from((string) $type);
    }

    public function reportFormat(): ReportFormat
    {
        return ReportFormat::from((string) $this->validated('formato'));
    }

    public function reportFilter(): ReportFilter
    {
        [$from, $to] = $this->range();

        return new ReportFilter(
            memberId: $this->selected('devedor'),
            from: $from,
            to: $to,
            originId: $this->selected('origem'),
            categoryId: $this->selected('categoria'),
        );
    }
}
