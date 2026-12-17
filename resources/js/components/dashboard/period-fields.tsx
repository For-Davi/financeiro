import { useState } from 'react';
import InputError from '@/components/input-error';
import { MonthInput } from '@/components/ledger/br-date-input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { isoToMonth } from '@/lib/br-date';
import type { DashboardFilters } from '@/types/dashboard';

const MONTHS = [
    'Janeiro',
    'Fevereiro',
    'Março',
    'Abril',
    'Maio',
    'Junho',
    'Julho',
    'Agosto',
    'Setembro',
    'Outubro',
    'Novembro',
    'Dezembro',
];

/**
 * Ano e mês **ou** intervalo: mexer num lado limpa o outro, para a tela nunca mandar os dois (se chegarem, o servidor
 * fica com o intervalo).
 */
export default function PeriodFields({
    filters,
    years,
    errors,
}: {
    filters: DashboardFilters;
    years: number[];
    errors: Record<string, string | undefined>;
}) {
    const [year, setYear] = useState(String(filters.ano));
    const [month, setMonth] = useState(String(filters.mes ?? 'all'));
    // O texto como se digita (`mm/aaaa`); o campo manda `AAAA-MM` ao servidor.
    const [from, setFrom] = useState(isoToMonth(filters.de));
    const [to, setTo] = useState(isoToMonth(filters.ate));

    function clearRange() {
        setFrom('');
        setTo('');
    }

    function typeRange(value: string, set: (value: string) => void) {
        set(value);

        if (value !== '') {
            setYear('all');
            setMonth('all');
        }
    }

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="filter-year">Ano</Label>
                <Select
                    name="ano"
                    value={year}
                    onValueChange={(value) => {
                        setYear(value);

                        if (value !== 'all') {
                            clearRange();
                        }
                    }}
                >
                    <SelectTrigger id="filter-year" className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">Todos</SelectItem>
                        {years.map((option) => (
                            <SelectItem key={option} value={String(option)}>
                                {option}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={errors.ano} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="filter-month">Mês</Label>
                <Select
                    name="mes"
                    value={month}
                    onValueChange={setMonth}
                    disabled={year === 'all'}
                >
                    <SelectTrigger id="filter-month" className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">Todos</SelectItem>
                        {MONTHS.map((name, index) => (
                            <SelectItem key={name} value={String(index + 1)}>
                                {name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <InputError message={errors.mes} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="filter-from">Ou competência de</Label>
                <MonthInput
                    id="filter-from"
                    name="de"
                    value={from}
                    onValueChange={(text) => typeRange(text, setFrom)}
                />
                <InputError message={errors.de} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="filter-to">até</Label>
                <MonthInput
                    id="filter-to"
                    name="ate"
                    value={to}
                    onValueChange={(text) => typeRange(text, setTo)}
                />
                <InputError message={errors.ate} />
            </div>
        </>
    );
}
