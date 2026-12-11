@extends('reports.layout')

{{-- Extrato completo: lançamentos e recebimentos juntos, em ordem de data. --}}
@section('content')
    <table>
      <thead>
        <tr>
          <th style="width: 10%">Data</th>
          <th class="c" style="width: 10%">Compet.</th>
          <th style="width: 15%">Devedor</th>
          <th style="width: 26%">Descrição</th>
          <th style="width: 14%">Origem</th>
          <th class="c" style="width: 8%">Parcela</th>
          <th class="r" style="width: 17%">Valor</th>
        </tr>
      </thead>
      <tbody>
        @foreach($lines as $line)
          @php($isReceipt = $line->kind === \App\Domain\Enums\ReportLineKind::Receipt)
          <tr>
            <td>{{ $line->date?->format('d/m/Y') }}</td>
            <td class="c">{{ $line->period->label() }}</td>
            <td>{{ $breakable($line->memberName) }}</td>
            <td>{{ $breakable($line->description) }}</td>
            <td>
              @if($isReceipt)
                <span class="rec">Recebimento</span>
              @elseif($line->originName === null)
                <span class="muted">Sem origem</span>
              @else
                {{ $breakable($line->originName) }}
              @endif
            </td>
            <td class="c">{{ $line->installment }}</td>
            <td class="r @if($isReceipt) rec @endif">@if($isReceipt)-@endif{{ $line->value->format() }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>

    <table>
      <tbody>
        <tr class="total">
          <td style="width: 83%">Lançamentos ({{ $report->totals->movementCount }})</td>
          <td class="r" style="width: 17%">{{ $report->totals->movements->format() }}</td>
        </tr>
        <tr class="total">
          <td>Recebimentos ({{ $report->totals->receiptCount }})</td>
          <td class="r">{{ $report->totals->receipts->format() }}</td>
        </tr>
        <tr class="balance">
          <td>Saldo do período</td>
          <td class="r @if($report->totals->balance()->isNegative()) neg @endif">{{ $report->totals->balance()->format() }}</td>
        </tr>
      </tbody>
    </table>

    <p class="legend">Em ordem de data (a da compra ou a do recebimento). Recebimentos em verde, com sinal de menos: abatem o saldo. Saldo = lançamentos − recebimentos.</p>
@endsection
