<?php

namespace App\Telegram\Formatters;

/**
 * Monta a mensagem do preview e a faz caber no limite do Telegram (PROJETO.md, F2-06): título e
 * detalhes, **uma** tabela em `<pre>`, resumo e alertas.
 *
 * Só a tabela encolhe: quando o texto passa de {@see self::LIMIT}, ficam as primeiras e as últimas
 * linhas (metade e metade) com uma linha "… N linhas omitidas …" no meio, na maior quantidade que
 * ainda cabe. O resto (título, resumo, alertas) nunca é cortado aqui; quem o limita é o
 * {@see PreviewFormatter}, que também diz, em `$fullTail`, o que a versão curta escondeu.
 *
 * {@see self::build()} devolve ainda as **páginas completas** para o "ver todas": o texto inteiro
 * repartido em mensagens que cabem no limite, sempre cortando entre duas linhas da tabela (o
 * cabeçalho se repete na página seguinte e cada `<pre>` fecha dentro da própria página).
 */
final readonly class PreviewDocument
{
    /** O máximo de caracteres de uma mensagem do Telegram. */
    public const LIMIT = 4096;

    /**
     * @param  list<string>  $head  linhas HTML antes da tabela
     * @param  string  $tableHeader  o cabeçalho da tabela, em texto puro (`''` = sem tabela)
     * @param  list<string>  $tableRows  as linhas de dados, em texto puro
     * @param  list<string>  $tail  linhas HTML depois da tabela, como vão na mensagem
     * @param  list<string>|null  $fullTail  as mesmas linhas sem o que a mensagem escondeu; `null` = nada escondido
     */
    public function __construct(
        private array $head,
        private string $tableHeader = '',
        private array $tableRows = [],
        private array $tail = [],
        private ?array $fullTail = null,
    ) {}

    public function build(bool $canConfirm = true): Preview
    {
        $total = count($this->tableRows);
        $visible = $this->visibleRows($total);

        $text = $this->render($visible, $this->tail);
        $truncated = $visible < $total || ($this->fullTail !== null && $this->fullTail !== $this->tail);

        return new Preview($text, $truncated ? $this->paginate() : [$text], $truncated, $canConfirm);
    }

    /** A maior quantidade de linhas de dados que deixa o texto dentro do limite. */
    private function visibleRows(int $total): int
    {
        if ($this->fits($total)) {
            return $total;
        }

        $low = 0;
        $high = $total - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if ($this->fits($middle)) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    private function fits(int $visible): bool
    {
        return PreviewText::length($this->render($visible, $this->tail)) <= self::LIMIT;
    }

    /**
     * @param  list<string>  $tail
     */
    private function render(int $visible, array $tail): string
    {
        $lines = $this->head;

        if ($this->tableHeader !== '') {
            $total = count($this->tableRows);
            $rows = $this->tableRows;

            if ($visible < $total) {
                $first = intdiv($visible + 1, 2);
                $last = intdiv($visible, 2);
                $hidden = $total - $visible;

                $rows = [
                    ...array_slice($this->tableRows, 0, $first),
                    $hidden === 1 ? '… 1 linha omitida …' : "… {$hidden} linhas omitidas …",
                    ...($last > 0 ? array_slice($this->tableRows, -$last) : []),
                ];
            }

            $lines[] = self::pre([$this->tableHeader, ...$rows]);
        }

        return implode("\n", [...$lines, ...$tail]);
    }

    /**
     * Todo o conteúdo, em mensagens que cabem no limite.
     *
     * @return list<string>
     */
    private function paginate(): array
    {
        $pages = [];
        $page = self::emptyPage();

        // Põe uma linha na página; se não couber, fecha a página e abre a próxima com ela.
        $push = function (string $part, string $line, bool $repeatHeader = false) use (&$pages, &$page): void {
            if ($line === '' && self::isEmpty($page)) {
                return;
            }

            $candidate = $page;
            $candidate[$part][] = $line;

            if (self::isEmpty($page) || PreviewText::length(self::renderPage($candidate)) <= self::LIMIT) {
                $page = $candidate;

                return;
            }

            // Cabeçalho sozinho no fim da página não serve de nada: vai junto com as linhas.
            if ($repeatHeader && count($page['pre']) === 1) {
                $page['pre'] = [];
            }

            if (! self::isEmpty($page)) {
                $pages[] = self::renderPage($page);
            }

            $page = self::emptyPage();

            if ($repeatHeader) {
                $page['pre'] = [$this->tableHeader];
            }

            $page[$part][] = $line;
        };

        foreach ($this->head as $line) {
            $push('head', $line);
        }

        if ($this->tableHeader !== '') {
            foreach ([$this->tableHeader, ...$this->tableRows] as $i => $line) {
                $push('pre', $line, repeatHeader: $i > 0);
            }
        }

        foreach ($this->fullTail ?? $this->tail as $line) {
            $push('tail', $line);
        }

        if (! self::isEmpty($page)) {
            $pages[] = self::renderPage($page);
        }

        return $pages;
    }

    /** @return array{head: list<string>, pre: list<string>, tail: list<string>} */
    private static function emptyPage(): array
    {
        return ['head' => [], 'pre' => [], 'tail' => []];
    }

    /** @param  array{head: list<string>, pre: list<string>, tail: list<string>}  $page */
    private static function isEmpty(array $page): bool
    {
        return $page['head'] === [] && $page['pre'] === [] && $page['tail'] === [];
    }

    /** @param  array{head: list<string>, pre: list<string>, tail: list<string>}  $page */
    private static function renderPage(array $page): string
    {
        $lines = $page['head'];

        if ($page['pre'] !== []) {
            $lines[] = self::pre($page['pre']);
        }

        return trim(implode("\n", [...$lines, ...$page['tail']]));
    }

    /** @param  list<string>  $lines */
    private static function pre(array $lines): string
    {
        return '<pre>'.implode("\n", array_map(PreviewText::escape(...), $lines)).'</pre>';
    }
}
