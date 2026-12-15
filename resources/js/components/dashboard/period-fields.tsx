import { useState } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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
    const [from, setFrom] = useState(filters.de ?? '');
    const [to, setTo] = useState(filters.ate ?? '');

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
                <Input
                    id="filter-from"
                    name="de"
                    value={from}
                    onChange={(event) => typeRange(event.target.value, setFrom)}
                    placeholder="AAAA-MM"
                    maxLength={7}
                    pattern="\d{4}-(0[1-9]|1[0-2])"
                    autoComplete="off"
                />
                <InputError message={errors.de} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="filter-to">até</Label>
                <Input
                    id="filter-to"
                    name="ate"
                    value={to}
                    onChange={(event) => typeRange(event.target.value, setTo)}
                    placeholder="AAAA-MM"
                    maxLength={7}
                    pattern="\d{4}-(0[1-9]|1[0-2])"
                    autoComplete="off"
                />
                <InputError message={errors.ate} />
            </div>
        </>
    );
}
