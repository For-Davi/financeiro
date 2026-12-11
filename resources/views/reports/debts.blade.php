@extends('reports.layout')

@section('content')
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
@endsection
