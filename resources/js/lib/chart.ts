// Só geometria das barras: nenhum valor mostrado na tela sai destas contas (os textos vêm prontos do servidor).

/** O próximo número "redondo" (1, 2 ou 5 vezes uma potência de 10) que cabe o maior valor: o topo do eixo. */
export function niceMax(values: number[]): number {
    const max = Math.max(0, ...values);

    if (max === 0) {
        return 1;
    }

    const power = 10 ** Math.floor(Math.log10(max));
    const step = [1, 2, 5, 10].find((s) => s * power >= max) ?? 10;

    return step * power;
}

/** Tamanho da barra em % do topo. Valor muito pequeno ainda aparece; zero e negativo não desenham nada. */
export function barPercent(value: string | null, max: number): number {
    const number = Number(value ?? 0);

    return number > 0 ? Math.max((number / max) * 100, 1) : 0;
}

/** "R$ 12 mil": o rótulo curto do eixo. */
export function axisLabel(value: number): string {
    return new Intl.NumberFormat('pt-BR', {
        style: 'currency',
        currency: 'BRL',
        notation: 'compact',
        maximumFractionDigits: 1,
    }).format(value);
}
