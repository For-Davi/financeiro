<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <title>{{ $report->title() }}</title>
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
      page-break-after: avoid;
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
    /* Sem isto, se a 1ª linha de dados não cabe no pé da página, o dompdf deixa o título e o cabeçalho da tabela sozinhos
       lá embaixo e as linhas começam na página seguinte, sem cabeçalho. Com isto ele recua e leva tudo junto. */
    thead tr { page-break-after: avoid; }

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
    .rec { color: #1b6b1b; }

    .empty { text-align: center; color: #888; font-size: 14px; margin: 0; padding: 60px 0; }
    .legend { color: #777; font-size: 9px; margin: 14px 0 0 0; }

    .footer { position: fixed; bottom: -34px; left: 0; right: 0; font-size: 9px; color: #888; text-align: center; }
    .footer .pagenum:after { content: "Página " counter(page); }
  </style>
</head>
<body>

  <div class="footer">{{ $report->title() }} · gerado em {{ $report->generatedAt->format('d/m/Y H:i') }} · <span class="pagenum"></span></div>

  <h1>{{ $report->title() }}</h1>
  <div class="meta">
    <div>@foreach($report->scope() as $label => $value){{ $label }}: <strong>{{ $breakable($value) }}</strong>@if(! $loop->last) &nbsp;·&nbsp; @endif @endforeach</div>
    <div>Gerado em {{ $report->generatedAt->format('d/m/Y H:i') }}</div>
  </div>

  @if($report->isEmpty())
    <p class="empty">Nenhum registro encontrado.</p>
  @else
    @yield('content')
  @endif

</body>
</html>
