<?php

namespace App\Exports;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use Brick\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use XMLWriter;

class InforJournal
{
    private function __construct(
        private readonly string $date,
        private readonly string $currency,
        private readonly string $reference,
        private readonly string $invoiceNumber,
        private readonly array $lines,
    ) {}

    public static function forInvoice(Invoice $invoice, CarbonInterface $date, string $currency, array $settings): self
    {
        $entries = $invoice->is_parent ? $invoice->countableChildren() : collect([$invoice]);
        $lines = [];

        foreach ($entries->sortBy('invoice_number') as $entry) {
            if ($entry->canceled_at) {
                self::fail(__('Combined invoice :invoice includes a canceled invoice.', ['invoice' => $invoice->invoice_number]));
            }

            $entryLines = [
                self::receivableLine($entry->amount_due, $settings['receivable_account'], $entry),
            ];

            foreach ($entry->invoiceItems->sortBy('uuid') as $item) {
                $amount = $item->calculateTotal();
                if (! $amount) {
                    continue;
                }
                if (! $item->fee || $item->fee->school_id !== $entry->school_id) {
                    self::fail(__('Select a Sonar fee for :item on invoice :invoice before exporting to Infor.', [
                        'item' => $item->name, 'invoice' => $entry->invoice_number,
                    ]));
                }
                $account = $settings['fee_accounts'][$item->fee_id] ?? ($settings['use_fee_codes'] ? $item->fee->code : null);
                $entryLines[] = self::line($item->name, -$amount, $account);
            }

            array_push($entryLines, ...self::discountLines($entry, $settings));
            $entryLines[] = self::line($entry->tax_label ?: __('Tax'), -(int) $entry->tax_due, $settings['tax_account'] ?? null);

            if (array_sum(array_column($entryLines, 'amount')) !== 0) {
                self::fail(__('Charges, discounts, and tax do not reconcile with invoice :invoice.', ['invoice' => $entry->invoice_number]));
            }

            array_push($lines, ...$entryLines);
        }

        if ((int) $entries->sum('amount_due') !== $invoice->amount_due) {
            self::fail(__('Combined invoice :invoice differs from its individual invoices.', ['invoice' => $invoice->invoice_number]));
        }

        $number = $invoice->invoice_number;
        $reference = mb_strlen($number) <= 30 && $number !== '' ? $number : self::reference('SI', $invoice->uuid);

        return new self($date->format('dmY'), $currency, $reference, $number, $lines);
    }

    private static function discountLines(Invoice $invoice, array $settings): array
    {
        $total = (int) $invoice->discount_total;
        if ($total === 0) {
            return [];
        }

        $default = $settings['discount_account'] ?? null;
        $accounts = $settings['scholarship_accounts'] ?? [];
        $description = __('Scholarships and discounts');
        $awards = $invoice->invoiceScholarships;
        $manual = $awards->isEmpty() || $awards->contains(fn ($award) => ! $award->scholarship_id && $award->calculated_amount != 0);
        if ($manual && blank($default)) {
            throw ValidationException::withMessages(['scholarship_accounts' => __(
                'Invoice :invoice has a manual discount. Set the default account under Scholarship accounts in Infor export settings.',
                ['invoice' => $invoice->invoice_number],
            )]);
        }

        // Preserve the posted total for older invoices with no breakdown and schools using a single account.
        $hasOverride = $awards->contains(fn ($award) => filled($accounts[$award->scholarship_id] ?? null));
        if ($awards->isEmpty() || (filled($default) && ! $hasOverride)) {
            return [self::line($description, $total, $default)];
        }

        $amounts = [];
        foreach ($awards as $award) {
            if ($award->calculated_amount === 0) {
                continue;
            }
            $account = $accounts[$award->scholarship_id] ?? null;
            $account = filled($account) ? $account : $default;
            if (blank($account)) {
                throw ValidationException::withMessages(['scholarship_accounts' => __(
                    'Invoice :invoice needs an account for :name. Set its account or the default under Scholarship accounts in Infor export settings.',
                    ['invoice' => $invoice->invoice_number, 'name' => $award->name ?: __('a scholarship')],
                )]);
            }
            if ($award->calculated_amount === null) {
                self::fail(__('Invoice :invoice is missing a scholarship amount. Review the invoice before exporting.', ['invoice' => $invoice->invoice_number]));
            }
            $amounts[$account] = ($amounts[$account] ?? 0) + $award->calculated_amount;
        }

        // Never invent an allocation for a capped or inconsistent discount.
        if (array_sum($amounts) !== $total) {
            self::fail(__('Scholarship amounts do not match the discount on invoice :invoice. Review the invoice before exporting.', ['invoice' => $invoice->invoice_number]));
        }

        ksort($amounts, SORT_STRING);
        $lines = [];
        foreach ($amounts as $account => $amount) {
            $lines[] = self::line($description, $amount, (string) $account);
        }

        return $lines;
    }

    public static function forPayment(InvoicePayment $payment, CarbonInterface $date, string $currency, array $settings): self
    {
        $invoice = $payment->invoice;
        $allocations = $invoice->is_parent
            ? $payment->allocations->filter(fn (InvoicePayment $allocation) => $allocation->invoice?->parent_uuid === $invoice->uuid)
            : collect([$payment]);
        if (! $payment->paymentMethod || $payment->paymentMethod->school_id !== $payment->school_id) {
            self::fail(__('Select a payment method for the :date payment on invoice :invoice before exporting to Infor.', [
                'date' => $date->toDateString(), 'invoice' => $invoice->invoice_number,
            ]));
        }
        $account = $settings['payment_accounts'][$payment->payment_method_id] ?? null;
        $lines = [self::line($payment->paymentMethod->name, $payment->amount, $account)];

        foreach ($allocations as $allocation) {
            $lines[] = self::receivableLine(
                -$allocation->amount,
                $settings['receivable_account'],
                $allocation->invoice,
                collection: true,
            );
        }

        return new self($date->format('dmY'), $currency, self::reference('SP', $payment->uuid), $invoice->invoice_number, $lines);
    }

    public static function document(iterable $journals, array $settings, string $journalType, string $period, array $duplicateNumbers)
    {
        $receivableAccount = trim($settings['receivable_account']);
        if (strcasecmp($receivableAccount, trim($settings['control_account'])) === 0) {
            self::fail(__('Use a reporting and suspense account different from student receivables.'));
        }

        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not open a temporary file for the Infor export.');
        }

        try {
            $xml = new XMLWriter;
            if (! $xml->openUri(stream_get_meta_data($file)['uri'])) {
                throw new RuntimeException('Could not open the Infor XML writer.');
            }

            $xml->setIndent(true);
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElement('SSC');
            self::writeElements($xml, 'SunSystemsContext', [
                'BusinessUnit' => $settings['business_unit'],
                'BudgetCode' => 'A',
            ]);
            self::writeElements($xml, 'User', ['Name' => $settings['operator']]);
            $xml->startElement('MethodContext');
            self::writeElements($xml, 'LedgerPostingParameters', [
                'DefaultPeriod' => $period,
                'Description' => 'Sonar Ledger Import',
                'JournalType' => $journalType,
                'PostProvisional' => 'N',
                'PostToHold' => 'Y',
                'PostingType' => '2',
                'ReportingAccount' => $settings['control_account'],
                'SuspenseAccount' => $settings['control_account'],
                'TransactionAmountAccount' => $settings['control_account'],
                'CalculateDebitCreditMarker' => 'R',
                'ReportErrorsOnly' => 'Y',
                'SuppressSubstitutedMessages' => 'Y',
                'CreateMultipleJournals' => 'Y',
                'IgnoreZeroValueLines' => 'N',
            ]);
            $xml->endElement();
            $xml->startElement('Payload');
            $xml->startElement('Ledger');

            $number = 0;
            foreach ($journals as $journal) {
                if ($journal->writeLines($xml, $number + 1, $journalType, $period, $receivableAccount, $duplicateNumbers)) {
                    $number++;
                }
            }
            if ($number === 0) {
                self::fail(__('There are no journals to export for this school and month.'));
            }

            if (! $xml->endDocument() || $xml->flush() < 0 || ! rewind($file)) {
                throw new RuntimeException('Could not finish the Infor export.');
            }

            return $file;
        } catch (Throwable $exception) {
            fclose($file);

            throw $exception;
        }
    }

    private function writeLines(XMLWriter $xml, int $number, string $journalType, string $period, string $receivableAccount, array $duplicateNumbers): bool
    {
        $lines = array_filter($this->lines, fn (array $line) => $line['amount'] !== 0);
        if ($lines === []) {
            return false;
        }
        if (count($lines) < 2 || array_sum(array_column($lines, 'amount')) !== 0) {
            self::fail(__('The journal for invoice :invoice is out of balance.', ['invoice' => $this->invoiceNumber]));
        }

        foreach ($lines as $line) {
            $account = trim($line['account'] ?? '');
            if ($account === '' || mb_strlen($account) > 15 || preg_match('/[[:cntrl:]]/', $account)) {
                self::fail(__('Set a valid Infor account for :description on invoice :invoice.', [
                    'description' => $line['description'],
                    'invoice' => $this->invoiceNumber,
                ]));
            }

            if (! $line['isReceivable'] && strcasecmp($account, $receivableAccount) === 0) {
                self::fail(__('Choose an account other than receivables for :description on invoice :invoice.', [
                    'description' => $line['description'],
                    'invoice' => $this->invoiceNumber,
                ]));
            }

            $studentNumber = $line['analysis7'] ?? '';
            if ($line['isReceivable'] && ($studentNumber === '' || mb_strlen($studentNumber) > 15 || preg_match('/[[:cntrl:]]/', $studentNumber))) {
                self::fail(__('Invoice :invoice needs a valid student number for its Infor receivable line.', ['invoice' => $line['invoiceNumber']]));
            }
            if ($line['isReceivable'] && isset($duplicateNumbers[$studentNumber])) {
                self::fail(__('Multiple students at this school share the student number on invoice :invoice. Correct the duplicate before exporting.', [
                    'invoice' => $line['invoiceNumber'],
                ]));
            }

            $decimal = Money::ofMinor($line['amount'], $this->currency)->getAmount();
            $amount = (string) ($decimal->getScale() > 3 ? $decimal->stripTrailingZeros() : $decimal);
            if (! preg_match('/^-?[0-9]{1,15}(?:\.[0-9]{1,3})?$/D', $amount)) {
                self::fail(__('A journal amount on invoice :invoice exceeds the precision Infor supports.', ['invoice' => $this->invoiceNumber]));
            }

            self::writeElements($xml, 'Line', [
                'AccountCode' => $account,
                'AccountingPeriod' => $period,
                'TransactionDate' => $this->date,
                'JournalNumber' => (string) $number,
                'JournalLineNumber' => '0',
                'JournalType' => $journalType,
                'TransactionReference' => $this->reference,
                'Description' => mb_substr($line['description'], 0, 50),
                'BaseAmount' => $amount,
                'CurrencyCode' => $this->currency === 'CNY' ? 'RMB' : $this->currency,
                'TransactionAmount' => $amount,
                'TransactionAmountDecimalPlaces' => '0',
                'AnalysisCode2' => $line['analysis2'],
                'AnalysisCode7' => $line['analysis7'],
            ]);
        }

        return true;
    }

    private static function line(string $description, int $amount, ?string $account): array
    {
        return compact('description', 'amount', 'account') + [
            'isReceivable' => false,
            'analysis7' => null,
            'analysis2' => null,
        ];
    }

    private static function receivableLine(int $amount, string $account, Invoice $invoice, bool $collection = false): array
    {
        $student = $invoice->student;
        $studentNumber = $student && $student->school_id === $invoice->school_id && ! $student->merged_into_uuid
            ? trim($student->student_number ?? '', ' ')
            : '';

        return [
            'description' => __('Accounts receivable'),
            'invoiceNumber' => $invoice->invoice_number,
            'amount' => $amount,
            'account' => $account,
            'isReceivable' => true,
            'analysis7' => $studentNumber,
            'analysis2' => $collection ? $studentNumber : null,
        ];
    }

    private static function reference(string $prefix, string $uuid): string
    {
        return $prefix.strtoupper(substr(hash('sha256', $uuid), 0, 28));
    }

    private static function writeElements(XMLWriter $xml, string $section, array $elements): void
    {
        $xml->startElement($section);

        foreach ($elements as $name => $value) {
            if ($value !== null && $value !== '') {
                // Strip characters that XML 1.0 cannot represent in existing Sonar text.
                $xml->writeElement($name, preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value));
            }
        }

        $xml->endElement();
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['export' => $message]);
    }
}
