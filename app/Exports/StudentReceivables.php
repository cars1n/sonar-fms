<?php

namespace App\Exports;

use App\Models\Invoice;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class StudentReceivables
{
    public readonly CarbonImmutable $end;

    public function __construct(public readonly School $school, public readonly CarbonImmutable $start)
    {
        $this->end = $start->addMonth();
    }

    /** Keep amounts in integer minor units until the final Excel conversion. */
    public function rows(): array
    {
        $rows = [];
        $schoolId = $this->school->id;
        $cutoff = $this->end->toDateString();
        $start = $this->start->toDateString();
        $relations = [
            'student' => fn ($q) => $q->where('school_id', $schoolId),
            'invoicePaymentSchedule',
            'invoicePayments' => fn ($q) => $q->where('school_id', $schoolId)->where('paid_at', '<', $cutoff),
            'invoiceRefunds' => fn ($q) => $q->where('school_id', $schoolId)->where('refunded_at', '<', $cutoff),
        ];
        // The invoice date determines the charge month, as in the Infor journal.
        // A payment received before the invoice date is a credit until that month.
        $invoices = $this->school->invoices()->notAChild()
            ->where('published_at', '<=', now())
            ->where(fn ($query) => $query->where('invoice_date', '<', $cutoff)
                ->orWhereHas('invoicePayments', $relations['invoicePayments'])
                ->orWhereHas('invoiceRefunds', $relations['invoiceRefunds'])
                ->orWhereHas('children.invoicePayments', $relations['invoicePayments'])
                ->orWhereHas('children.invoiceRefunds', $relations['invoiceRefunds']))
            ->with($relations)
            ->with(['children' => fn ($q) => $q->where('school_id', $schoolId)
                ->where('published_at', '<=', now())->with($relations)])
            ->lazyById(200, 'uuid');

        foreach ($invoices as $invoice) {
            $date = $invoice->invoice_date->toDateString();
            $prior = $date < $start;
            $entries = $invoice->is_parent ? $invoice->children : collect([$invoice]);
            if ($invoice->is_parent && $this->activeAt($invoice, $this->end)) {
                $this->checkAllocations($invoice);
            }

            foreach ($entries as $entry) {
                $opened = $this->activeAt($invoice, $this->start) && $this->activeAt($entry, $this->start);
                $active = $this->activeAt($invoice, $this->end) && $this->activeAt($entry, $this->end);
                if (! $active && (! $opened || ! $prior)) {
                    continue;
                }
                if ($entry->invoice_payment_schedule_uuid && $entry->invoicePaymentSchedule?->invoice_uuid !== $entry->uuid) {
                    throw ValidationException::withMessages(['export' => __('Check the payment schedule on invoice :invoice.', ['invoice' => $entry->invoice_number])]);
                }
                $student = $entry->student;
                if (! $student || $student->merged_into_uuid) {
                    throw ValidationException::withMessages(['export' => __('Check the student assigned to invoice :invoice before downloading receivables.', ['invoice' => $entry->invoice_number])]);
                }

                $rows[$student->uuid] ??= [
                    'number' => (string) $student->student_number, 'name' => trim($student->full_name),
                    'opening' => 0, 'charges' => 0, 'discounts' => 0, 'adjustments' => 0,
                    'payments' => 0, 'refunds' => 0,
                ];
                $row = &$rows[$student->uuid];
                $due = $entry->invoicePaymentSchedule?->amount ?? $entry->amount_due;
                $opening = $prior ? $due : 0;
                if (! $prior && $date < $cutoff) {
                    $row['charges'] += $entry->amount_due + $entry->discount_total;
                    $row['discounts'] += $entry->discount_total;
                    $row['adjustments'] += $due - $entry->amount_due;
                }

                // Use recorded dates, never today's paid flag or cached remaining balance.
                foreach ($entry->invoicePayments as $payment) {
                    if ($payment->paid_at->toDateString() < $start) {
                        $opening -= $payment->amount;
                    } elseif ($active) {
                        $row['payments'] += $payment->amount;
                    }
                }
                foreach ($entry->invoiceRefunds as $refund) {
                    if ($refund->refunded_at->toDateString() < $start) {
                        $opening += $refund->amount;
                    } elseif ($active) {
                        $row['refunds'] += $refund->amount;
                    }
                }
                $row['opening'] += $opening;
                if (! $active) {
                    // Reverse the balance that was still open before a cancellation or void.
                    $row['adjustments'] -= $opening;
                }
                unset($row);
            }
        }

        return collect($rows)->filter(fn ($row) => array_filter(array_slice($row, 2)))
            ->sortBy([['name', 'asc'], ['number', 'asc']])->values()->all();
    }

    private function activeAt(Invoice $invoice, CarbonImmutable $boundary): bool
    {
        return (! $invoice->voided_at || $invoice->voided_at >= $boundary)
            && (! $invoice->canceled_at || $invoice->canceled_at >= $boundary);
    }

    private function checkAllocations(Invoice $invoice): void
    {
        $children = $invoice->children->filter(fn ($child) => $this->activeAt($child, $this->end));
        $allocations = $children->flatMap->invoicePayments->whereNotNull('parent_uuid')->groupBy('parent_uuid');
        $unallocated = $invoice->invoicePayments->contains(fn ($payment) => $payment->amount !== $allocations->get($payment->uuid, collect())->sum('amount'));
        if ($children->isEmpty() || $unallocated || $invoice->invoiceRefunds->isNotEmpty()
            || $allocations->keys()->diff($invoice->invoicePayments->pluck('uuid'))->isNotEmpty()
            || ($invoice->invoicePaymentSchedule?->amount ?? $invoice->amount_due) !== $children->sum(fn ($child) => $child->invoicePaymentSchedule?->amount ?? $child->amount_due)) {
            throw ValidationException::withMessages(['export' => __('Check the student allocations on combined invoice :invoice. Its charges, payments or refunds cannot be assigned to individual students.', ['invoice' => $invoice->invoice_number])]);
        }
    }
}
