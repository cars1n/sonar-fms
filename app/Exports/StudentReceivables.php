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
        $scheduled = ['invoicePayments as has_schedule_payments' => fn ($q) => $q->where('school_id', $schoolId)->whereNotNull('invoice_payment_term_uuid')];
        $relations = [
            'student' => fn ($q) => $q->where('school_id', $schoolId),
            'invoicePaymentSchedule',
            'invoicePayments' => fn ($q) => $q->where('school_id', $schoolId)->where('paid_at', '<', $cutoff)
                ->with('invoicePaymentSchedule')->orderByDesc('created_at')->orderByDesc('uuid'),
            'invoiceRefunds' => fn ($q) => $q->where('school_id', $schoolId)->where('refunded_at', '<', $cutoff),
        ];
        // The invoice date determines the charge month, as in the Infor journal.
        // A payment received before the invoice date is a credit until that month.
        $invoices = $this->school->invoices()->notAChild()
            ->where('published_at', '<=', now())
            ->where(fn ($query) => $query->where('invoice_date', '<', $cutoff)
                ->orWhereHas('children', fn ($child) => $child->where('school_id', $schoolId)->where('invoice_date', '<', $cutoff))
                ->orWhereHas('invoicePayments', $relations['invoicePayments'])
                ->orWhereHas('invoiceRefunds', $relations['invoiceRefunds'])
                ->orWhereHas('children.invoicePayments', $relations['invoicePayments'])
                ->orWhereHas('children.invoiceRefunds', $relations['invoiceRefunds']))
            ->withExists($scheduled)->with($relations)
            ->with(['children' => fn ($q) => $q->where('school_id', $schoolId)
                ->where('published_at', '<=', now())->withExists($scheduled)->with($relations)])
            ->lazyById(200, 'uuid');

        foreach ($invoices as $invoice) {
            $entries = $invoice->is_parent ? $invoice->children : collect([$invoice]);
            if ($invoice->is_parent && $this->activeAt($invoice, $this->end)) {
                $this->checkAllocations($invoice);
            }

            foreach ($entries as $entry) {
                // Combining statements does not move an existing charge into the parent month.
                $date = ($entry->invoice_date ?? $invoice->invoice_date)->toDateString();
                $prior = $date < $start;
                $opened = $this->activeAt($invoice, $this->start) && $this->activeAt($entry, $this->start);
                $active = $this->activeAt($invoice, $this->end) && $this->activeAt($entry, $this->end);
                if ((! $active || $date >= $cutoff) && (! $opened || ! $prior)
                    && $entry->invoicePayments->isEmpty() && $entry->invoiceRefunds->isEmpty()) {
                    continue;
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
                $openingDue = $opened && $prior ? $this->dueAt($entry, $start) : 0;
                $closingDue = $active && $date < $cutoff ? $this->dueAt($entry, $cutoff) : 0;
                $opening = $openingDue;
                $payments = $refunds = 0;
                $newCharges = 0;
                if ($opened && ! $prior && $date < $cutoff) {
                    $newCharges = $entry->amount_due;
                    $row['charges'] += $entry->amount_due + $entry->discount_total;
                    $row['discounts'] += $entry->discount_total;
                }

                // Use recorded dates, never today's paid flag or cached remaining balance.
                foreach ($entry->invoicePayments as $payment) {
                    if ($payment->paid_at->toDateString() < $start) {
                        $opening -= $payment->amount;
                    } else {
                        $payments += $payment->amount;
                    }
                }
                foreach ($entry->invoiceRefunds as $refund) {
                    if ($refund->refunded_at->toDateString() < $start) {
                        $opening += $refund->amount;
                    } else {
                        $refunds += $refund->amount;
                    }
                }
                // A prior cancellation already cleared the balance. Later cash
                // movements remain visible with an offsetting adjustment.
                if (! $opened) {
                    $opening = 0;
                }
                $row['opening'] += $opening;
                $row['payments'] += $payments;
                $row['refunds'] += $refunds;
                // Preserve cash activity and reverse only the unpaid portion on cancellation.
                $row['adjustments'] += $active
                    ? $closingDue - $openingDue - $newCharges
                    : -($opening + $newCharges - $payments + $refunds);
                unset($row);
            }
        }

        return collect($rows)->filter(fn ($row) => array_filter(array_slice($row, 2)))
            ->sortBy([['name', 'asc'], ['number', 'asc']])->values()->all();
    }

    private function dueAt(Invoice $invoice, string $boundary): int
    {
        // A term-linked payment selects its schedule. A later choice must not
        // rewrite the opening balance. Payments are ordered newest first.
        if ($invoice->has_schedule_payments) {
            $payment = $invoice->invoicePayments->first(fn ($p) => $p->invoice_payment_term_uuid && $p->paid_at->toDateString() < $boundary);
            if (! $payment) {
                return $invoice->amount_due;
            }
            $schedule = $payment->invoicePaymentSchedule;
        } elseif ($invoice->invoice_payment_schedule_uuid) {
            $schedule = $invoice->invoicePaymentSchedule;
        } else {
            return $invoice->amount_due;
        }

        if ($schedule?->invoice_uuid !== $invoice->uuid) {
            throw ValidationException::withMessages(['export' => __('Check the payment schedule on invoice :invoice.', ['invoice' => $invoice->invoice_number])]);
        }

        return $schedule->amount;
    }

    private function activeAt(Invoice $invoice, CarbonImmutable $boundary): bool
    {
        return (! $invoice->voided_at || $invoice->voided_at >= $boundary)
            && (! $invoice->canceled_at || $invoice->canceled_at >= $boundary);
    }

    private function checkAllocations(Invoice $invoice): void
    {
        $children = $invoice->children->filter(fn ($child) => $this->activeAt($child, $this->end));
        $allocations = $invoice->children->flatMap->invoicePayments->whereNotNull('parent_uuid')->groupBy('parent_uuid');
        $unallocated = $invoice->invoicePayments->contains(fn ($payment) => $payment->amount !== $allocations->get($payment->uuid, collect())->sum('amount'));
        // The stored parent total is recalculated after a child is voided.
        // Check the cache against today's children and use dated child amounts for the report.
        $currentTotal = $invoice->countableChildren()->sum('amount_due');
        $cutoff = $this->end->toDateString();
        $scheduleDelta = $this->dueAt($invoice, $cutoff) - $invoice->amount_due;
        $childDelta = $children->sum(fn ($child) => $this->dueAt($child, $cutoff) - $child->amount_due);
        if ($invoice->amount_due !== $currentTotal || $unallocated || $invoice->invoiceRefunds->isNotEmpty()
            || $allocations->keys()->diff($invoice->invoicePayments->pluck('uuid'))->isNotEmpty()
            || $scheduleDelta !== $childDelta) {
            throw ValidationException::withMessages(['export' => __('Check the student allocations on combined invoice :invoice. Its charges, payments or refunds cannot be assigned to individual students.', ['invoice' => $invoice->invoice_number])]);
        }
    }
}
