@extends('reports.layout')

{{-- Relatório por origem (a fatura) e por categoria: grupo → competência → compras. Só lançamentos. --}}
@section('content')
    @php
        $isOrigin = $report->type === \App\Domain\Enums\ReportType::Origin;
        $kind = $isOrigin ? 'Origem' : 'Categoria';
    @endphp

    @if(count($groups) > 1)
      <h3>Resumo por {{ $isOrigin ? 'origem' : 'categoria' }}</h3>
      <table>
        <thead>
          <tr>
            <th style="width: 52%">{{ $kind }}</th>
            <th class="r" style="width: 18%">Compras</th>
            <th class="r" style="width: 30%">Total</th>
          </tr>
        </thead>
        <tbody>
          @foreach($groups as $group)
            <tr>
              <td>@if($group->id === null)<span class="muted">{{ $group->name }}</span>@else{{ $breakable($group->name) }}@endif</td>
              <td class="r">{{ $group->count }}</td>
              <td class="r">{{ $group->total->format() }}</td>
            </tr>
          @endforeach
          <tr class="total">
            <td>Total</td>
            <td class="r">{{ $report->totals->movementCount }}</td>
            <td class="r">{{ $report->totals->movements->format() }}</td>
          </tr>
        </tbody>
      </table>
    @endif

    @foreach($groups as $group)
      <h2 class="member">{{ $kind }}: {{ $group->id === null ? $group->name : $breakable($group->name) }}@if($group->payday !== null) <span class="muted">· vence dia {{ $group->payday }}</span>@endif</h2>

      @foreach($group->periods as $period)
        <h3>{{ $isOrigin ? 'Fatura' : 'Competência' }} {{ $period->period->label() }}</h3>
        <table>
          <thead>
            <tr>
              <th style="width: 11%">Compra</th>
              <th style="width: 17%">Devedor</th>
              <th style="width: 28%">Descrição</th>
              <th style="width: 17%">{{ $isOrigin ? 'Categoria' : 'Origem' }}</th>
              <th class="c" style="width: 9%">Parcela</th>
              <th class="r" style="width: 18%">Valor</th>
            </tr>
          </thead>
          <tbody>
            @foreach($period->lines as $line)
              <tr>
                <td>{{ $line->dateBuy?->format('d/m/Y') }}</td>
                <td>{{ $breakable($line->memberName) }}</td>
                <td>{{ $breakable($line->description) }}</td>
                <td>
                  @if($isOrigin)
                    {{ $breakable($line->categoryName) }}
                  @elseif($line->originName === null)
                    <span class="muted">Sem origem</span>
                  @else
                    {{ $breakable($line->originName) }}
                  @endif
                </td>
                <td class="c">{{ $line->installment }}</td>
                <td class="r">{{ $line->value->format() }}</td>
              </tr>
            @endforeach
            <tr class="total">
              <td colspan="5">{{ $isOrigin ? 'Total da fatura' : 'Total' }} {{ $period->period->label() }} ({{ $period->count }})</td>
              <td class="r">{{ $period->total->format() }}</td>
            </tr>
          </tbody>
        </table>
      @endforeach

      @if(count($group->periods) > 1)
        <table>
          <tbody>
            <tr class="balance">
              <td style="width: 82%">Total de {{ $breakable($group->name) }} ({{ $group->count }} compras)</td>
              <td class="r" style="width: 18%">{{ $group->total->format() }}</td>
            </tr>
          </tbody>
        </table>
      @endif
    @endforeach

    <p class="legend">Só lançamentos (compras e parcelas): recebimentos não têm origem nem categoria e ficam de fora. Cada total é a soma das parcelas daquela competência.</p>
@endsection
