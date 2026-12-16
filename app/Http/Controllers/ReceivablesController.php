<?php

namespace App\Http\Controllers;

use App\Exports\ReceivablesWorkbook;
use App\Exports\StudentReceivables;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceivablesController extends Controller
{
    public function __invoke(Request $request, ReceivablesWorkbook $workbook): StreamedResponse
    {
        $this->authorize('download receivables');
        $school = $request->school();
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $school->timezone);
        $book = $workbook->build(new StudentReceivables($school, $start));
        $name = Str::slug($school->name) ?: 'school';

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, "$name-receivables-$month.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
