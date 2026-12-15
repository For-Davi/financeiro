<?php

namespace App\Http\Controllers;

use App\Domain\Services\ReportFiles;
use App\Domain\Services\ReportService;
use App\Http\Requests\ReportDownloadRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * O relatório do que está filtrado no painel (F6-09), em PDF ou XLSX, para os dois papéis. Os dados e os arquivos são
 * os mesmos do bot ({@see ReportService} e {@see ReportFiles}): PDF com linhas demais sai em XLSX.
 */
class ReportController extends Controller
{
    public function download(ReportDownloadRequest $request, ReportService $service, ReportFiles $files): StreamedResponse
    {
        $document = $files->make(
            $service->report($request->reportType(), $request->reportFilter()),
            $request->reportFormat(),
        );

        // 🔒 Dado financeiro: nem o navegador nem um proxy guardam o arquivo.
        return response()->streamDownload(
            static function () use ($document): void {
                echo $document->contents;
            },
            $document->filename,
            [
                'Content-Type' => $document->format->mime(),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
