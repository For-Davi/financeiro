@extends('reports.layout')

{{-- Saldo geral: só os totais, por devedor e por competência, sem as linhas. --}}
@section('content')
    @if(count($report->members) > 1)
      <h3>Saldo por devedor</h3>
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

    @foreach($report->members as $member)
      <h3>{{ $breakable($member->name) }}@if($member->archived) <span class="muted">(arquivado)</span>@endif · por competência</h3>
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
    @endforeach

    <p class="legend">Saldo = lançamentos − recebimentos. Positivo: ainda deve. Negativo: pagou a mais. Para ver cada compra, peça o relatório de dívidas ou o extrato.</p>
@endsection
