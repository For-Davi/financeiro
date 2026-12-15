import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { download } from '@/routes/reports';
import type { DashboardFilters, ReportTypeOption } from '@/types/dashboard';

const FORMATS = [
    { value: 'pdf', label: 'Baixar PDF' },
    { value: 'xlsx', label: 'Baixar XLSX' },
];

/**
 * Baixa o que está filtrado (F6-09). São links comuns, não visitas do Inertia, porque a resposta é um arquivo; se o
 * servidor recusar o pedido, ele volta para o painel com o erro. Sem o atributo `download`: com ele o navegador salvaria
 * essa volta como se fosse o arquivo. Quando o recorte não cabe num PDF, sobra o XLSX, já em destaque, com o motivo.
 */
export default function ExportCard({
    filters,
    types,
    pdfMaxRows,
}: {
    filters: DashboardFilters;
    /** Os que valem com o filtro atual; o primeiro é o sugerido. */
    types: ReportTypeOption[];
    pdfMaxRows: number;
}) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [chosen, setChosen] = useState<string | null>(null);
    const selected =
        types.find((option) => option.value === chosen) ?? types[0];
    const formats = selected.fits_pdf
        ? FORMATS
        : FORMATS.filter((format) => format.value !== 'pdf');

    return (
        <div className="grid gap-2 rounded-md border p-3" data-test="export-card">
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-2">
                    <Label htmlFor="export-type">
                        Relatório do que está filtrado
                    </Label>
                    <Select value={selected.value} onValueChange={setChosen}>
                        <SelectTrigger id="export-type" className="w-64">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {types.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {formats.map((format) => (
                    <Button
                        key={format.value}
                        variant={selected.fits_pdf ? 'outline' : 'default'}
                        asChild
                    >
                        <a
                            href={download.url({
                                query: {
                                    ...filters,
                                    tipo: selected.value,
                                    formato: format.value,
                                },
                            })}
                            data-test={`export-${format.value}-button`}
                        >
                            {format.label}
                        </a>
                    </Button>
                ))}
            </div>
            {!selected.fits_pdf && (
                <p
                    role="status"
                    className="text-sm text-muted-foreground"
                    data-test="pdf-limit-notice"
                >
                    O PDF vai até {pdfMaxRows.toLocaleString('pt-BR')} linhas e
                    este recorte passa disso: baixe em XLSX (planilha), que não
                    tem limite.
                </p>
            )}
            <InputError message={errors.tipo ?? errors.devedor} />
        </div>
    );
}
