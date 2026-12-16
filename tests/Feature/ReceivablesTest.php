<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoicePaymentSchedule;
use App\Models\InvoicePaymentTerm;
use App\Models\InvoiceRefund;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class ReceivablesTest extends TestCase
{
    use RefreshDatabase;

    protected bool $signIn = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user->setRelation('school', $this->school);
        $this->school->update(['timezone' => 'Asia/Shanghai']);
    }

    public function test_requires_school_finance_access_and_a_valid_month_even_without_infor(): void
    {
        $url = route('invoices.receivables', ['month' => '2024-08']);
        $this->getJson($url)->assertForbidden();
        $this->assignPermission('view', Invoice::class);
        $this->getJson($url)->assertForbidden();
        $this->assignPermission('view', InvoicePayment::class);
        $this->getJson($url)->assertForbidden();
        $this->assignPermission('view', InvoiceRefund::class);
        $this->getJson(route('invoices.receivables', ['month' => '2024-13']))->assertUnprocessable()->assertJsonValidationErrors('month');
        $sheet = $this->download();
        $this->assertEquals(0, $sheet->getCell('I4')->getValue());
        $this->assertStringContainsString('No balances', $sheet->getCell('A6')->getValue());
    }

    public function test_excel_reconstructs_history_across_invoices_and_preserves_names_and_student_numbers_as_text(): void
    {
        $this->finance();
        $student = $this->createStudent(['student_number' => '00012345', 'first_name' => '=1+1', 'last_name' => 'Sample']);
        $old = $this->invoice($student, ['invoice_date' => '2024-07-05', 'remaining_balance' => 0, 'paid_at' => '2024-09-01']);
        $this->payment($old, 10000, '2024-07-31 23:59:59');
        $this->payment($old, 20000, '2024-08-01');
        $this->payment($old, 20000, '2024-09-01');
        $old->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => 500, 'refunded_at' => '2024-08-10']));
        $old->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => 800, 'refunded_at' => '2024-09-01']));
        $current = $this->invoice($student, ['amount_due' => 30001]);
        $current->forceFill(['discount_total' => 1000])->saveQuietly();
        $this->payment($current, 1, '2024-08-31 23:59:59');
        $this->invoice($student, ['invoice_date' => '2024-09-01']);
        $this->invoice($student, ['published_at' => null]);
        $this->invoice($student, ['voided_at' => '2024-08-15']);
        $this->invoice($student, ['canceled_at' => '2024-08-12']);
        $this->invoice($student, ['school_id' => $this->tenant->schools->firstWhere('id', '!=', $this->school->id)->id]);
        $sheet = $this->download();
        $this->assertSame('C6', $sheet->getFreezePane());
        $this->assertSame('A5:J6', $sheet->getAutoFilter()->getRange());
        $this->assertSame('00012345', $sheet->getCell('A6')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B6')->getDataType());
        $this->assertSame('=1+1 Sample', $sheet->getCell('B6')->getValue());
        $this->assertEquals([400, 310.01, 10, 0, 200.01, 5, 505, 'Outstanding'], $sheet->rangeToArray('C6:J6', null, true, false)[0]);
        $this->assertEquals(505, $sheet->getCell('I4')->getCalculatedValue());
        $this->assertEquals(505, $sheet->getCell('I6')->getOldCalculatedValue());
    }

    public function test_carries_forward_older_debt_and_tracks_reversals_credits_and_settled_students(): void
    {
        $this->finance();
        $a = $this->createStudent(['first_name' => 'Anna']);
        $b = $this->createStudent(['first_name' => 'Ben']);
        $c = $this->createStudent(['first_name' => 'Cleo']);
        $this->invoice($a, ['invoice_date' => '2024-02-01', 'voided_at' => '2024-09-01']);
        $this->invoice($b, ['invoice_date' => '2024-06-02', 'canceled_at' => '2024-08-01']);
        $this->payment($this->invoice($c), 51000, '2024-08-03');
        $sheet = $this->download();
        $this->assertEquals([500, 0, 0, 0, 0, 0, 500, 'Outstanding'], $sheet->rangeToArray('C6:J6', null, true, false)[0]);
        $this->assertEquals([500, 0, 0, -500, 0, 0, 0, 'Settled'], $sheet->rangeToArray('C7:J7', null, true, false)[0]);
        $this->assertEquals(-10, $sheet->getCell('I8')->getCalculatedValue());
        $this->assertSame('Credit', $sheet->getCell('J8')->getCalculatedValue());
        $this->assertEquals(490, $sheet->getCell('I4')->getCalculatedValue());
    }

    public function test_combined_charges_and_allocated_payments_count_once_per_student(): void
    {
        $this->finance();
        $students = [$this->createStudent(['first_name' => 'Anna']), $this->createStudent(['first_name' => 'Ben'])];
        $parent = $this->invoice(null, ['is_parent' => true, 'amount_due' => 100000]);
        $payment = $this->payment($parent, 70000, '2024-08-02');
        foreach ([50000, 20000] as $index => $amount) {
            $child = $this->invoice($students[$index], ['parent_uuid' => $parent->uuid]);
            $this->payment($child, $amount, '2024-08-02', $payment->uuid);
        }
        $sheet = $this->download();
        $this->assertEquals(1000, $sheet->getCell('D4')->getCalculatedValue());
        $this->assertEquals(700, $sheet->getCell('G4')->getCalculatedValue());
        $this->assertEquals(300, $sheet->getCell('I4')->getCalculatedValue());
        $this->assertSame('Settled', $sheet->getCell('J6')->getCalculatedValue());
        $this->assertEquals(300, $sheet->getCell('I7')->getCalculatedValue());
        $payment->forceFill(['amount' => 70001])->saveQuietly();
        $this->getJson(route('invoices.receivables', ['month' => '2024-08']))->assertUnprocessable()->assertJsonValidationErrors('export');
    }

    public function test_schedule_adjustments_and_advance_payments_reconcile_to_the_next_opening(): void
    {
        $this->finance();
        $student = $this->createStudent();
        $invoice = $this->invoice($student);
        $schedule = InvoicePaymentSchedule::factory()->create(['invoice_uuid' => $invoice->uuid, 'amount' => 47500]);
        $invoice->forceFill(['invoice_payment_schedule_uuid' => $schedule->uuid])->saveQuietly();
        $this->payment($this->invoice($student, ['invoice_date' => '2024-09-01']), 3000, '2024-08-31');
        $sheet = $this->download();
        $this->assertEquals([0, 500, 0, -25, 30, 0, 445], $sheet->rangeToArray('C6:I6', null, true, false)[0]);
        $september = $this->download('2024-09');
        $this->assertEquals(445, $september->getCell('C4')->getCalculatedValue());
        $this->assertEquals(945, $september->getCell('I4')->getCalculatedValue());
    }

    public function test_cancellation_preserves_the_months_cash_movements(): void
    {
        $this->finance();
        $invoice = $this->invoice($this->createStudent(), ['invoice_date' => '2024-07-01', 'canceled_at' => '2024-08-20']);
        $this->payment($invoice, 10000, '2024-08-10');
        $invoice->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => 500, 'refunded_at' => '2024-08-11']));
        $this->assertEquals([500, 0, 0, -405, 100, 5, 0], $this->download()->rangeToArray('C6:I6', null, true, false)[0]);
    }

    public function test_later_term_selection_does_not_restate_prior_months(): void
    {
        $this->finance();
        $invoice = $this->invoice($this->createStudent(), ['invoice_date' => '2024-07-01']);
        $schedule = InvoicePaymentSchedule::factory()->create(['invoice_uuid' => $invoice->uuid, 'amount' => 47500]);
        $term = InvoicePaymentTerm::factory()->create([
            'invoice_uuid' => $invoice->uuid, 'invoice_payment_schedule_uuid' => $schedule->uuid, 'due_at' => '2024-09-01',
        ]);
        $invoice->forceFill(['invoice_payment_schedule_uuid' => $schedule->uuid])->saveQuietly();
        $this->payment($invoice, 10000, '2024-09-01')->forceFill(['invoice_payment_term_uuid' => $term->uuid])->saveQuietly();
        $this->assertEquals(500, $this->download()->getCell('I4')->getCalculatedValue());
        $this->assertEquals([500, 0, 0, -25, 100, 0, 375], $this->download('2024-09')->rangeToArray('C6:I6', null, true, false)[0]);
    }

    public function test_later_void_of_one_combined_child_does_not_change_the_prior_close(): void
    {
        $this->finance();
        $a = $this->createStudent();
        $b = $this->createStudent();
        $parent = $this->invoice(null, ['is_parent' => true, 'amount_due' => 50000]);
        $this->invoice($a, ['parent_uuid' => $parent->uuid]);
        $this->invoice($b, ['parent_uuid' => $parent->uuid, 'voided_at' => '2024-09-05']);
        $this->assertEquals(1000, $this->download()->getCell('I4')->getCalculatedValue());
        $this->assertEquals(500, $this->download('2024-09')->getCell('I4')->getCalculatedValue());
    }

    public function test_combining_invoices_preserves_the_original_charge_dates(): void
    {
        $this->finance();
        $student = $this->createStudent();
        $parent = $this->invoice(null, ['is_parent' => true, 'invoice_date' => '2024-09-15']);
        $this->invoice($student, ['parent_uuid' => $parent->uuid, 'invoice_date' => '2024-08-01']);
        $this->assertEquals(500, $this->download()->getCell('I4')->getCalculatedValue());
        $this->assertEquals([500, 0], $this->download('2024-09')->rangeToArray('C6:D6', null, true, false)[0]);
    }

    public function test_refund_after_a_previous_cancellation_is_visible_without_reopening_the_debt(): void
    {
        $this->finance();
        $invoice = $this->invoice($this->createStudent(), ['invoice_date' => '2024-07-01', 'canceled_at' => '2024-07-25']);
        $this->payment($invoice, 10000, '2024-07-10');
        $invoice->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => 10000, 'refunded_at' => '2024-08-03']));
        $this->assertEquals([0, 0, 0, -100, 0, 100, 0], $this->download()->rangeToArray('C6:I6', null, true, false)[0]);
    }

    public function test_school_midnight_separates_refunds_from_the_previous_month(): void
    {
        $this->finance();
        $invoice = $this->invoice($this->createStudent(), ['invoice_date' => '2024-07-01']);
        $this->payment($invoice, 50000, '2024-07-01');
        foreach (['2024-07-31 16:00:00' => 1000, '2024-08-31 16:00:00' => 2000] as $utc => $amount) {
            $invoice->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => $amount, 'refunded_at' => $utc]));
        }
        $this->assertEquals([0, 0, 0, 0, 0, 10, 10], $this->download()->rangeToArray('C6:I6', null, true, false)[0]);
        $this->assertEquals([10, 0, 0, 0, 0, 20, 30], $this->download('2024-09')->rangeToArray('C6:I6', null, true, false)[0]);
    }

    public function test_unallocated_parent_refunds_block_a_partial_report_even_after_cancellation(): void
    {
        $this->finance();
        $student = $this->createStudent();
        $parent = $this->invoice(null, ['is_parent' => true, 'canceled_at' => '2024-08-30']);
        $this->invoice($student, ['parent_uuid' => $parent->uuid]);
        $parent->invoiceRefunds()->save(InvoiceRefund::factory()->make(['amount' => 1000, 'refunded_at' => '2024-08-29']));
        $this->getJson(route('invoices.receivables', ['month' => '2024-08']))->assertUnprocessable()->assertJsonValidationErrors('export');
        $this->assertEquals(0, $this->download('2024-09')->getCell('I4')->getCalculatedValue());
    }

    public function test_a_backdated_payment_can_select_a_new_schedule(): void
    {
        $this->finance();
        $invoice = $this->invoice($this->createStudent());
        foreach (['2024-08-20' => 50000, '2024-08-10' => 47500] as $date => $amount) {
            $schedule = InvoicePaymentSchedule::factory()->create(['invoice_uuid' => $invoice->uuid, 'amount' => $amount]);
            $term = InvoicePaymentTerm::factory()->create([
                'invoice_uuid' => $invoice->uuid, 'invoice_payment_schedule_uuid' => $schedule->uuid, 'due_at' => '2024-08-31',
            ]);
            $invoice->forceFill(['invoice_payment_schedule_uuid' => $schedule->uuid])->saveQuietly();
            $this->payment($invoice, 10000, $date)->forceFill([
                'invoice_payment_term_uuid' => $term->uuid,
                'created_at' => $amount === 50000 ? '2024-08-21' : '2024-08-22',
            ])->saveQuietly();
        }
        $this->assertEquals([0, 500, 0, -25, 200, 0, 275], $this->download()->rangeToArray('C6:I6', null, true, false)[0]);
    }

    public function test_combining_preserves_an_existing_student_schedule_discount(): void
    {
        $this->finance();
        $student = $this->createStudent(['first_name' => 'Anna']);
        $parent = $this->invoice(null, ['is_parent' => true, 'amount_due' => 100000]);
        $child = $this->invoice($student, ['parent_uuid' => $parent->uuid]);
        $this->invoice($this->createStudent(['first_name' => 'Ben']), ['parent_uuid' => $parent->uuid]);
        $schedule = InvoicePaymentSchedule::factory()->create(['invoice_uuid' => $child->uuid, 'amount' => 47500]);
        $child->forceFill(['invoice_payment_schedule_uuid' => $schedule->uuid])->saveQuietly();
        $sheet = $this->download();
        $this->assertEquals(975, $sheet->getCell('I4')->getCalculatedValue());
        $this->assertEquals(475, $sheet->getCell('I6')->getCalculatedValue());
        $this->assertEquals(500, $sheet->getCell('I7')->getCalculatedValue());
    }

    private function finance(): void
    {
        foreach ([Invoice::class, InvoicePayment::class, InvoiceRefund::class] as $model) {
            $this->assignPermission('view', $model);
        }
    }

    private function invoice(?Student $student, array $overrides = []): Invoice
    {
        return Invoice::factory()->create(array_replace([
            'student_uuid' => $student?->uuid,
            'user_uuid' => $this->user->uuid,
            'invoice_date' => '2024-08-01',
            'published_at' => '2024-08-01',
            'amount_due' => 50000,
        ], $overrides));
    }

    private function payment(Invoice $invoice, int $amount, string $date, ?string $parent = null): InvoicePayment
    {
        return $invoice->invoicePayments()->create([
            'school_id' => $invoice->school_id, 'tenant_id' => $invoice->tenant_id,
            'recorded_by' => $this->user->uuid, 'amount' => $amount, 'paid_at' => $date, 'parent_uuid' => $parent,
        ]);
    }

    private function download(string $month = '2024-08'): Worksheet
    {
        $response = $this->getJson(route('invoices.receivables', ['month' => $month, 's' => 'unmatched', 'page' => 9]));
        $response->assertOk()->assertDownload();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $file = tmpfile();
        try {
            fwrite($file, $response->streamedContent());

            return IOFactory::load(stream_get_meta_data($file)['uri'])->getActiveSheet();
        } finally {
            fclose($file);
        }
    }
}
