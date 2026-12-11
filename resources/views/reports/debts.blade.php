<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <title>{{ $report::TITLE }}</title>
  <style>
    /* Sem o seletor universal (* { margin: 0 }): no dompdf ele anula a margem do @page. */
    @page { margin: 36pt 36pt 52pt 36pt; }

    body {
      margin: 0;
      font-family: "DejaVu Sans", sans-serif;
      font-size: 11px;
      color: #222;
    }

    h1 { font-size: 22px; color: #333; text-align: center; margin: 0 0 5px 0; }

    .meta { text-align: center; color: #666; font-size: 10px; margin: 0 0 18px 0; }
    .meta div { margin: 0 0 2px 0; }

    h2.member {
      font-size: 15px;
      color: #006400;
      border-bottom: 2px solid #006400;
      padding-bottom: 3px;
      margin: 18px 0 10px 0;
    }

    h3 {
      font-size: 12px;
      color: #444;
      border-left: 4px solid #006400;
      padding-left: 6px;
      margin: 14px 0 5px 0;
      page-break-after: avoid;
    }

    .new-page { page-break-before: always; }
    .muted { color: #888; font-weight: normal; }

    table { width: 100%; border-collapse: collapse; margin: 0 0 6px 0; table-layout: fixed; }
    tr { page-break-inside: avoid; }

    th {
      background-color: #eeeeee;
      color: #333;
      font-size: 9px;
      text-transform: uppercase;
      text-align: left;
      padding: 5px 5px;
      border-bottom: 1px solid #bbb;
    }

    td { padding: 4px 5px; border-bottom: 1px solid #e6e6e6; vertical-align: top; }

    .r { text-align: right; }
    .c { text-align: center; }
    .total td { background-color: #e8f5e8; font-weight: bold; border-bottom: 1px solid #bbb; }
    .balance td { background-color: #f3f3f3; font-weight: bold; }
    .neg { color: #b00020; }

    .empty { text-align: center; color: #888; font-size: 14px; margin: 0; padding: 60px 0; }
    .legend { color: #777; font-size: 9px; margin: 14px 0 0 0; }

    .footer { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 9px; color: #888; text-align: center; }
    .footer .pagenum:after { content: "Página " counter(page); }
  </style>
</head>
<body>

  <div class="footer">{{ $report::TITLE }} · gerado em {{ $report->generatedAt->format('d/m/Y H:i') }} · <span class="pagenum"></span></div>

  <h1>{{ $report::TITLE }}</h1>
  <div class="meta">
    <div>Devedor: <strong>{{ $breakable($report->memberName ?? 'todos') }}</strong> &nbsp;·&nbsp; Competências: <strong>{{ $report->periodLabel() }}</strong></div>
    <div>Gerado em {{ $report->generatedAt->format('d/m/Y H:i') }}</div>
  </div>

  @if($report->isEmpty())
    <p class="empty">Nenhum registro encontrado.</p>
  @else

    @if(count($report->members) > 1)
      <h3>Resumo geral</h3>
      <table>
        <thead>
          <tr><th style="width: 40%">Devedor</th><th class="r" style="width: 20%">Lançamentos</th><th class="r" style="width: 20%">Recebimentos</th><th class="r" style="width: 20%">Saldo</th></tr>
        </thead>
        <tbody>
          @foreach($report->members as $member)
            <tr>
              <td>{{ $breakable($member->name) }}@if($member->archived) <span class="muted">(arquivado)</span>@endif</td>
              <td class="r">{{ $member->totals->movements->format() }}</td>
              <td class="r">{{ $member->totals->receipts->format() }}</td>
              <td class="r @if($member->totals->balance()->isNegative()) neg @endif">{{ $member->totals->balance()->format() }}</td>
            </tr>
          @endforeach
          <tr class="total">
            <td>Total</td>
            <td class="r">{{ $report->totals->movements->format() }}</td>
            <td class="r">{{ $report->totals->receipts->format() }}</td>
            <td class="r @if($report->totals->balance()->isNegative()) neg @endif">{{ $report->totals->balance()->format() }}</td>
          </tr>
        </tbody>
      </table>
    @endif

    @foreach($report->members as $index => $member)
      <div @if($index > 0) class="new-page" @endif>
        <h2 class="member">Devedor: {{ $breakable($member->name) }}@if($member->archived) <span class="muted">(arquivado)</span>@endif</h2>

        <h3>Resumo por competência</h3>
        <table>
          <thead>
            <tr><th style="width: 25%">Competência</th><th class="r" style="width: 25%">Lançamentos</th><th class="r" style="width: 25%">Recebimentos</th><th class="r" style="width: 25%">Saldo</th></tr>
          </thead>
          <tbody>
            @foreach($member->periods as $period)
              <tr>
                <td>{{ $period->period->label() }}</td>
                <td class="r">{{ $period->totals->movements->format() }}</td>
                <td class="r">{{ $period->totals->receipts->format() }}</td>
                <td class="r @if($period->totals->balance()->isNegative()) neg @endif">{{ $period->totals->balance()->format() }}</td>
              </tr>
            @endforeach
            <tr class="total">
              <td>Total</td>
              <td class="r">{{ $member->totals->movements->format() }}</td>
              <td class="r">{{ $member->totals->receipts->format() }}</td>
              <td class="r @if($member->totals->balance()->isNegative()) neg @endif">{{ $member->totals->balance()->format() }}</td>
            </tr>
          </tbody>
        </table>

        @foreach($member->periods as $period)
          <h3>Competência: {{ $period->period->label() }}</h3>

          @if($period->movements !== [])
            <table>
              <thead>
                <tr>
                  <th style="width: 11%">Compra</th>
                  <th style="width: 31%">Descrição</th>
                  <th style="width: 22%">Origem</th>
                  <th class="c" style="width: 8%">Venc.</th>
                  <th class="c" style="width: 9%">Parcela</th>
                  <th class="r" style="width: 19%">Valor</th>
                </tr>
              </thead>
              <tbody>
                @foreach($period->movements as $line)
                  <tr>
                    <td>{{ $line->dateBuy?->format('d/m/Y') }}</td>
                    <td>{{ $breakable($line->description) }}</td>
                    <td>@if($line->originName === null)<span class="muted">Sem origem</span>@else{{ $breakable($line->originName) }}@endif</td>
                    <td class="c">{{ $line->originPayday }}</td>
                    <td class="c">{{ $line->installment }}</td>
                    <td class="r">{{ $line->value->format() }}</td>
                  </tr>
                @endforeach
                <tr class="total">
                  <td colspan="5">Lançamentos ({{ $period->totals->movementCount }})</td>
                  <td class="r">{{ $period->totals->movements->format() }}</td>
                </tr>
              </tbody>
            </table>
          @endif

          @if($period->receipts !== [])
            <table>
              <thead>
                <tr>
                  <th style="width: 15%">Recebido em</th>
                  <th style="width: 66%">Descrição</th>
                  <th class="r" style="width: 19%">Valor</th>
                </tr>
              </thead>
              <tbody>
                @foreach($period->receipts as $line)
                  <tr>
                    <td>{{ $line->dateReceipt?->format('d/m/Y') }}</td>
                    <td>{{ $breakable($line->description) }}</td>
                    <td class="r">{{ $line->value->format() }}</td>
                  </tr>
                @endforeach
                <tr class="total">
                  <td colspan="2">Recebimentos ({{ $period->totals->receiptCount }})</td>
                  <td class="r">{{ $period->totals->receipts->format() }}</td>
                </tr>
              </tbody>
            </table>
          @endif

          <table>
            <tbody>
              <tr class="balance">
                <td style="width: 81%">Saldo da competência {{ $period->period->label() }}</td>
                <td class="r @if($period->totals->balance()->isNegative()) neg @endif" style="width: 19%">{{ $period->totals->balance()->format() }}</td>
              </tr>
            </tbody>
          </table>
        @endforeach
      </div>
    @endforeach

    <p class="legend">Saldo = lançamentos − recebimentos, por competência. Positivo: ainda deve. Negativo: pagou a mais.</p>
  @endif

</body>
</html>
