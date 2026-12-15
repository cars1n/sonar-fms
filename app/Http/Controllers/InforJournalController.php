<?php

namespace App\Http\Controllers;

use App\Exports\InforJournal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\School;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InforJournalController extends Controller
{
    public function invoices(Request $request): StreamedResponse
    {
        $this->authorize('view', Invoice::class);

        return $this->download($request, 'invoices');
    }

    public function payments(Request $request): StreamedResponse
    {
        $this->authorize('view', InvoicePayment::class);

        return $this->download($request, 'collections');
    }

    private function download(Request $request, string $type): StreamedResponse
    {
        $school = $request->school();
        $settings = $school->infor_settings;

        if (! $settings) {
            throw ValidationException::withMessages(['export' => __('Set up the school’s Infor export settings before downloading.')]);
        }

        $data = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $data['month'] ?? now($school->timezone)->format('Y-m');
        $start = Carbon::createFromFormat('!Y-m', $month, $school->timezone);
        $end = $start->copy()->addMonth();
        $fiscalStart = (int) $settings['fiscal_start_month'];
        $periodNumber = ($start->month - $fiscalStart + 12) % 12 + 1;
        $fiscalYear = $start->year - (int) ($start->month < $fiscalStart);
        $fiscalYear += (int) ($fiscalStart !== 1 && $settings['fiscal_year_basis'] === 'ending');
        $period = sprintf('%03d%04d', $periodNumber, $fiscalYear);

        $isInvoice = $type === 'invoices';
        $journals = $isInvoice
            ? $this->invoiceJournals($school, $start, $end, $settings)
            : $this->paymentJournals($school, $start, $end, $settings);
        $journalType = $settings[$isInvoice ? 'invoice_journal_type' : 'payment_journal_type'];
        // A number must identify the same student even across different export months.
        $duplicateNumbers = $school->students()
            ->whereNull('merged_into_uuid')->whereNotNull('student_number')
            ->selectRaw('TRIM(student_number) AS number')
            ->groupByRaw('TRIM(student_number)')->havingRaw('COUNT(*) > 1')
            ->pluck('number')->flip()->all();
        $file = InforJournal::document($journals, $settings, $journalType, $period, $duplicateNumbers);

        return response()->streamDownload(
            function () use ($file) {
                try {
                    fpassthru($file);
                } finally {
                    fclose($file);
                }
            },
            "infor-{$settings['business_unit']}-{$type}-{$month}.xml",
            ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'private, no-store'],
        );
    }

    private function invoiceJournals(School $school, Carbon $start, Carbon $end, array $settings): iterable
    {
        $invoices = $school->invoices()->notAChild()->isNotVoid()
            ->whereNull('canceled_at')->where('published_at', '<=', now())
            ->where('invoice_date', '>=', $start->toDateString())
            ->where('invoice_date', '<', $end->toDateString())
            ->with([
                'student',
                'invoiceItems.fee',
                'invoiceScholarships',
                'children' => fn ($children) => $children->where('school_id', $school->id),
                'children.student',
                'children.invoiceItems.fee',
                'children.invoiceScholarships',
            ])->lazyById(200, 'uuid');

        foreach ($invoices as $invoice) {
            yield InforJournal::forInvoice($invoice, $invoice->invoice_date, $school->currency->code, $settings);
        }
    }

    private function paymentJournals(School $school, Carbon $start, Carbon $end, array $settings): iterable
    {
        // Use the recorded calendar date shown in Sonar, including date-only payments.
        $payments = $school->invoicePayments()->whereNull('parent_uuid')->where('amount', '>', 0)
            ->where('paid_at', '>=', $start->toDateString())
            ->where('paid_at', '<', $end->toDateString())
            ->whereHas('invoice', fn ($invoice) => $invoice->where('school_id', $school->id))
            ->with([
                'invoice.student',
                'paymentMethod',
                'allocations' => fn ($allocations) => $allocations->where('school_id', $school->id)->orderBy('uuid'),
                'allocations.invoice' => fn ($invoice) => $invoice->where('school_id', $school->id),
                'allocations.invoice.student',
            ])->lazyById(200, 'uuid');

        foreach ($payments as $payment) {
            yield InforJournal::forPayment($payment, $payment->paid_at, $school->currency->code, $settings);
        }
    }
}
