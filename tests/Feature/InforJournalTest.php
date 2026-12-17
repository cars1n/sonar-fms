<?php

namespace Tests\Feature;

use App\Models\Fee;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\InvoiceScholarship;
use App\Models\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use SimpleXMLElement;
use Tests\TestCase;

class InforJournalTest extends TestCase
{
    use RefreshDatabase;

    protected bool $signIn = true;

    private Fee $tuition;

    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user->setRelation('school', $this->school);
        $this->tuition = $this->fee('2102');
        $this->method = PaymentMethod::factory()->create();
    }

    public function test_prorated_quarters_keep_the_school_fee_mapping_and_individual_charges(): void
    {
        Queue::fake();
        $this->assignPermission('create', Invoice::class);
        $this->assignPermission('view', Invoice::class);
        $student = $this->createStudent(['student_number' => 'DEMO123']);
        $fee = $this->fee('TUI', ['name' => 'Tuition', 'amount' => 2000000]);
        $this->school->update(['infor_settings' => $this->settings(['fee_accounts' => [$fee->id => '2102']])]);
        $items = [];
        foreach ([1, 2, 3, 4] as $quarter) {
            $items[] = [
                'id' => $this->uuid(),
                'fee_id' => $fee->id,
                'name' => "Q{$quarter} tuition",
                'amount_per_unit' => $quarter === 1 ? 1000000 : 2000000,
                'quantity' => 1,
            ];
        }

        $this->post(route('students.invoices.store', $student), [
            'students' => [$student->id],
            'title' => 'Quarterly tuition',
            'invoice_date' => '2024-08-09',
            'available_at' => null,
            'due_at' => null,
            'term_id' => null,
            'notify' => false,
            'items' => $items,
            'scholarships' => [],
            'payment_schedules' => [],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $invoice = $student->invoices()->sole();
        $this->assertSame(7000000, $invoice->amount_due);
        $this->assertSame(2000000, $fee->fresh()->amount);
        $invoice->forceFill(['published_at' => '2024-08-09'])->saveQuietly();
        $response = $this->getJson(route('invoices.infor', ['month' => '2024-08']))->assertOk();
        $lines = $this->journals(simplexml_load_string($response->streamedContent()))[$invoice->invoice_number];
        $this->assertSame(['1116', '2102', '2102', '2102', '2102'], $this->values($lines, 'AccountCode'));
        $this->assertSame('70000.00', (string) $lines[0]->BaseAmount);
        $this->assertSame('DEMO123', (string) $lines[0]->AnalysisCode7);
        $charges = collect(array_slice($lines, 1))->mapWithKeys(fn ($line) => [(string) $line->Description => (string) $line->BaseAmount]);
        $this->assertSame([
            'Q1 tuition' => '-10000.00',
            'Q2 tuition' => '-20000.00',
            'Q3 tuition' => '-20000.00',
            'Q4 tuition' => '-20000.00',
        ], $charges->sortKeys()->all());
    }

    public function test_downloads_all_eligible_school_invoices_for_the_month_with_saved_accounts(): void
    {
        $this->assignPermission('view', Invoice::class);
        $mappedFee = $this->fee('TUI');
        $existingCode = $this->fee('2100');
        $this->school->update(['infor_settings' => $this->settings(['fee_accounts' => [$mappedFee->id => '2102']])]);

        $this->invoice('001', $mappedFee);
        $this->invoice('002', $existingCode, ['invoice_date' => '2024-08-12']);
        $this->invoice('003', $mappedFee, ['invoice_date' => '2024-09-01']);
        $this->invoice('004', $mappedFee, ['published_at' => null]);
        $this->invoice('005', $mappedFee, ['voided_at' => '2024-08-20']);
        $this->invoice('006', $mappedFee, ['canceled_at' => '2024-08-20']);
        $this->invoice('007', $mappedFee, ['school_id' => $this->otherSchoolId()]);

        $url = route('invoices.infor', ['month' => '2024-08', 's' => 'DEMO-001', 'page' => 2]);
        $response = $this->getJson($url)->assertOk()->assertDownload('infor-ABC-invoices-2024-08.xml');
        $payload = $response->streamedContent();
        $xml = simplexml_load_string($payload);
        $this->assertSame('ABC', (string) $xml->SunSystemsContext->BusinessUnit);
        $this->assertSame('FIN', (string) $xml->User->Name);
        $this->assertSame('Y', (string) $xml->MethodContext->LedgerPostingParameters->PostToHold);
        $this->assertSame('0022025', (string) $xml->MethodContext->LedgerPostingParameters->DefaultPeriod);
        $groups = $this->journals($xml);
        $this->assertCount(2, $groups);
        $this->assertSame(['1116', '2102', '2103', '2200'], $this->values($groups['DEMO-001'], 'AccountCode'));
        $this->assertSame(['1116', '2100', '2103', '2200'], $this->values($groups['DEMO-002'], 'AccountCode'));
        $this->assertSame(['925.01', '-1000.01', '100.00', '-25.00'], $this->values($groups['DEMO-001'], 'BaseAmount'));
        $this->assertSame('Tuition & activities', (string) $groups['DEMO-001'][1]->Description);
        $this->assertSame('RMB', (string) $groups['DEMO-001'][0]->CurrencyCode);
        $this->assertSame('12082024', (string) $groups['DEMO-002'][0]->TransactionDate);
        $this->assertSame('DEMO002', (string) $groups['DEMO-002'][0]->AnalysisCode7);
        $this->assertNotSame((string) $groups['DEMO-001'][0]->JournalNumber, (string) $groups['DEMO-002'][0]->JournalNumber);
        $this->assertSame($payload, $this->getJson($url)->assertOk()->streamedContent());
    }

    public function test_school_wide_export_keeps_student_numbers_distinct_across_batches(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->school->update(['infor_settings' => $this->settings(['receivable_account' => 'AR01'])]);
        $expected = [];
        for ($i = 1; $i <= 201; $i++) {
            $number = sprintf('%08d', $i);
            $invoice = $this->invoice((string) $i);
            $invoice->student()->update(['student_number' => $number]);
            $expected[$invoice->invoice_number] = $number;
        }

        $response = $this->getJson(route('invoices.infor', ['month' => '2024-08']))->assertOk();
        $journals = $this->journals(simplexml_load_string($response->streamedContent()));
        $this->assertCount(201, $journals);
        foreach ($expected as $reference => $number) {
            $this->assertSame('AR01', (string) $journals[$reference][0]->AccountCode);
            $this->assertSame([$number, '', '', ''], $this->values($journals[$reference], 'AnalysisCode7'));
        }
    }

    public function test_scholarship_accounts_are_school_scoped_and_distinct_from_receivables(): void
    {
        $this->user->allow('edit school settings');
        \Bouncer::refreshFor($this->user);
        $award = $this->school->scholarships()->create(['tenant_id' => $this->tenant->id, 'name' => 'Aid']);
        $other = $this->tenant->schools->firstWhere('id', $this->otherSchoolId())
            ->scholarships()->create(['tenant_id' => $this->tenant->id, 'name' => 'Other']);
        $this->get(route('settings.school.infor'))->assertInertia(fn (Assert $page) => $page
            ->has('scholarships', 1)->where('scholarships.0.id', $award->id));

        $url = route('settings.school.infor.update');
        $this->putJson($url, $this->settings(['scholarship_accounts' => [$other->id => '3100']]))
            ->assertUnprocessable()->assertJsonValidationErrors('scholarship_accounts');
        $this->putJson($url, $this->settings(['scholarship_accounts' => [$award->id => '1116']]))
            ->assertUnprocessable()->assertJsonValidationErrors("scholarship_accounts.{$award->id}");
        $this->put($url, $this->settings(['scholarship_accounts' => [$award->id => '0301']]))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('0301', $this->school->fresh()->infor_settings['scholarship_accounts'][$award->id]);
    }

    public function test_named_and_manual_awards_use_their_saved_accounts_and_require_a_default_for_manual_discounts(): void
    {
        $this->assignPermission('view', Invoice::class);
        $award = $this->school->scholarships()->create(['tenant_id' => $this->tenant->id, 'name' => 'Aid']);
        $invoice = $this->invoice('001');
        foreach ([[6000, $award->id], [3000, null], [1000, null]] as [$amount, $id]) {
            $invoice->invoiceScholarships()->save(InvoiceScholarship::factory()->make([
                'scholarship_id' => $id,
                'calculated_amount' => $amount,
            ]));
        }

        $url = route('invoices.infor', ['month' => '2024-08']);
        $settings = $this->settings(['scholarship_accounts' => [$award->id => '0301']]);
        $this->school->update(['infor_settings' => array_replace($settings, ['discount_account' => null])]);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('scholarship_accounts')
            ->assertJsonPath('errors.scholarship_accounts.0', 'Invoice DEMO-001 has a manual discount. Set the default account under Scholarship accounts in Infor export settings.');
        $this->school->update(['infor_settings' => $settings]);
        $xml = simplexml_load_string($this->getJson($url)->assertOk()->streamedContent());
        $lines = $this->journals($xml)['DEMO-001'];
        $this->assertSame(['1116', '2102', '0301', '2103', '2200'], $this->values($lines, 'AccountCode'));
        $this->assertSame(['925.01', '-1000.01', '60.00', '40.00', '-25.00'], $this->values($lines, 'BaseAmount'));

        $invoice->invoiceScholarships()->whereNull('scholarship_id')->update(['calculated_amount' => 3000]);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('export');
    }

    public function test_combined_invoice_can_use_a_specific_scholarship_without_a_default(): void
    {
        $this->assignPermission('view', Invoice::class);
        $award = $this->school->scholarships()->create(['tenant_id' => $this->tenant->id, 'name' => 'Aid']);
        $parent = $this->invoice('001', null, ['is_parent' => true, 'student_uuid' => null]);
        $child = $this->invoice('002', null, ['parent_uuid' => $parent->uuid]);
        $child->invoiceScholarships()->save(InvoiceScholarship::factory()->make([
            'scholarship_id' => $award->id, 'calculated_amount' => 10000,
        ]));
        $this->school->update(['infor_settings' => $this->settings(['discount_account' => null])]);
        $url = route('invoices.infor', ['month' => '2024-08']);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('scholarship_accounts');
        $this->school->update(['infor_settings' => $this->settings([
            'discount_account' => null, 'scholarship_accounts' => [$award->id => '0301'],
        ])]);
        $xml = simplexml_load_string($this->getJson($url)->assertOk()->streamedContent());
        $this->assertSame(['1116', '2102', '0301', '2200'], $this->values($this->journals($xml)['DEMO-001'], 'AccountCode'));
    }

    public function test_downloads_collections_by_recorded_payment_date_with_combined_allocations(): void
    {
        $this->assignPermission('view', InvoicePayment::class);
        $method = PaymentMethod::factory()->create();
        $this->school->update([
            'timezone' => 'America/New_York',
            'infor_settings' => $this->settings(['payment_accounts' => [$method->id => '1013', $this->method->id => '1010']]),
        ]);

        $invoice = $this->invoice('001');
        $parent = $this->invoice('002', null, ['is_parent' => true, 'student_uuid' => null]);
        $child = $this->invoice('003', null, ['parent_uuid' => $parent->uuid]);
        $lastInvoice = $this->invoice('004');
        $this->payment($invoice, 10050, '2024-08-01', ['payment_method_id' => $method->id]);
        $payment = $this->payment($parent, 25050, '2024-08-15 00:00:00');
        $this->payment($child, 25050, '2024-08-15 00:00:00', ['parent_uuid' => $payment->uuid]);
        $this->payment($lastInvoice, 100, '2024-08-31 23:59:59');
        $this->payment($invoice, 200, '2024-07-31 23:59:59');
        $this->payment($invoice, 400, '2024-09-01');
        $this->payment($invoice, 300, '2024-08-15 00:00:00', ['school_id' => $this->otherSchoolId()]);

        $response = $this->getJson(route('payments.infor', ['month' => '2024-08']))
            ->assertOk()->assertDownload('infor-ABC-collections-2024-08.xml');
        $xml = simplexml_load_string($response->streamedContent());
        $groups = $this->journals($xml);
        $this->assertCount(3, $groups);
        $byStudent = collect($groups)->keyBy(fn (array $lines) => (string) $lines[1]->AnalysisCode7);
        $first = $byStudent['DEMO001'];
        $combined = $byStudent['DEMO003'];
        $this->assertSame(['1013', '1116'], $this->values($first, 'AccountCode'));
        $this->assertSame(['1010', '1116'], $this->values($combined, 'AccountCode'));
        $this->assertSame(['250.50', '-250.50'], $this->values($combined, 'TransactionAmount'));
        $this->assertSame('01082024', (string) $first[0]->TransactionDate);
        $this->assertSame('31082024', (string) $byStudent['DEMO004'][0]->TransactionDate);
        $this->assertSame('TUINT', (string) $first[0]->JournalType);
        $this->assertSame('DEMO003', (string) $combined[1]->AnalysisCode2);
    }

    public function test_one_payment_split_between_siblings_identifies_each_receivable_by_student_number(): void
    {
        $this->assignPermission('view', InvoicePayment::class);
        $this->school->update(['infor_settings' => $this->settings()]);
        $parent = $this->invoice('001', null, ['is_parent' => true, 'student_uuid' => null, 'amount_due' => 185002]);
        $payment = $this->payment($parent, 35000, '2024-08-15');
        foreach (['00001234' => 15000, '00005678' => 20000] as $number => $amount) {
            $child = $this->invoice($number, null, ['parent_uuid' => $parent->uuid]);
            $child->student()->update(['student_number' => $number]);
            $this->payment($child, $amount, '2024-08-15', ['parent_uuid' => $payment->uuid]);
        }

        $response = $this->getJson(route('payments.infor', ['month' => '2024-08']))->assertOk();
        $groups = $this->journals(simplexml_load_string($response->streamedContent()));
        $this->assertCount(1, $groups);
        $lines = reset($groups);
        $this->assertSame(['1010', '1116', '1116'], $this->values($lines, 'AccountCode'));
        $this->assertSame($this->values($lines, 'AnalysisCode7'), $this->values($lines, 'AnalysisCode2'));
        $amounts = array_combine($this->values($lines, 'AnalysisCode7'), $this->values($lines, 'BaseAmount'));
        ksort($amounts);
        $this->assertSame(['' => '350.00', '00001234' => '-150.00', '00005678' => '-200.00'], $amounts);

        $this->createStudent(['student_number' => '00001234']);
        $this->getJson(route('payments.infor', ['month' => '2024-08']))->assertUnprocessable()
            ->assertJsonPath('errors.export.0', 'Multiple students at this school share the student number on invoice DEMO-00001234. Correct the duplicate before exporting.');
    }

    public function test_combined_invoice_journal_uses_each_student_and_counts_the_parent_once(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->school->update(['infor_settings' => $this->settings()]);
        $parent = $this->invoice('001', null, ['is_parent' => true, 'student_uuid' => null, 'amount_due' => 185002]);
        $this->invoice('002', null, ['parent_uuid' => $parent->uuid]);
        $this->invoice('003', null, ['parent_uuid' => $parent->uuid]);

        $xml = simplexml_load_string($this->getJson(route('invoices.infor', ['month' => '2024-08']))->assertOk()->streamedContent());
        $groups = $this->journals($xml);
        $this->assertCount(1, $groups);
        $this->assertCount(8, $groups['DEMO-001']);
        $this->assertSame('DEMO002', (string) $groups['DEMO-001'][0]->AnalysisCode7);
        $this->assertSame('DEMO003', (string) $groups['DEMO-001'][4]->AnalysisCode7);
    }

    public function test_a_missing_mapping_or_unbalanced_source_prevents_a_partial_download(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->school->update(['infor_settings' => $this->settings(['use_fee_codes' => false, 'fee_accounts' => [$this->tuition->id => '2102']])]);
        $this->invoice('001');
        $invoice = $this->invoice('002', $this->fee('2102'));
        $url = route('invoices.infor', ['month' => '2024-08']);

        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('export')
            ->assertJsonPath('errors.export.0', 'Set a valid Infor account for Tuition & activities on invoice DEMO-002.');

        $this->school->update(['infor_settings' => $this->settings()]);
        $invoice->forceFill(['amount_due' => 1])->saveQuietly();
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('export');
    }

    public function test_receivable_lines_require_a_student_analysis_id(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->assignPermission('view', InvoicePayment::class);
        $this->school->update(['infor_settings' => $this->settings()]);
        $invoice = $this->invoice('001', null, ['student_uuid' => null]);
        $this->payment($invoice, 10000, '2024-08-15 00:00:00');

        foreach (['invoices.infor', 'payments.infor'] as $route) {
            $this->getJson(route($route, ['month' => '2024-08']))
                ->assertUnprocessable()
                ->assertJsonPath('errors.export.0', 'Invoice DEMO-001 needs a valid student number for its Infor receivable line.');
        }
    }

    public function test_only_a_unique_student_number_at_the_exporting_school_identifies_a_balance(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->assignPermission('view', InvoicePayment::class);
        $this->school->update(['infor_settings' => $this->settings()]);
        $invoice = $this->invoice('001');
        $this->payment($invoice, 10000, '2024-08-15');
        $duplicate = $this->createStudent(['student_number' => ' DEMO001 ']);
        $routes = ['invoices.infor', 'payments.infor'];
        foreach ($routes as $route) {
            $this->getJson(route($route, ['month' => '2024-08']))->assertUnprocessable()
                ->assertJsonPath('errors.export.0', 'Multiple students at this school share the student number on invoice DEMO-001. Correct the duplicate before exporting.');
        }

        $duplicate->update(['merged_into_uuid' => $invoice->student_uuid]);
        $this->createStudent(['student_number' => 'DEMO001'])->update(['school_id' => $this->otherSchoolId()]);
        $this->invoice('002', null, ['student_uuid' => $invoice->student_uuid]);
        foreach ($routes as $route) {
            $this->getJson(route($route, ['month' => '2024-08']))->assertOk();
        }

        $invoice->student()->update(['school_id' => $this->otherSchoolId()]);
        foreach ($routes as $route) {
            $this->getJson(route($route, ['month' => '2024-08']))->assertUnprocessable()->assertJsonValidationErrors('export');
        }
    }

    public function test_rejects_receivables_as_the_offset_account_even_when_the_amounts_balance(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->assignPermission('view', InvoicePayment::class);
        $this->school->update(['infor_settings' => $this->settings([
            'fee_accounts' => [$this->tuition->id => '1116'],
            'payment_accounts' => [$this->method->id => '1116'],
        ])]);
        $invoice = $this->invoice('001');
        $this->payment($invoice, 10000, '2024-08-15 00:00:00');

        $this->getJson(route('invoices.infor', ['month' => '2024-08']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.export.0', 'Choose an account other than receivables for Tuition & activities on invoice DEMO-001.');

        $this->getJson(route('payments.infor', ['month' => '2024-08']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.export.0', 'Choose an account other than receivables for Cash/check on invoice DEMO-001.');
    }

    public function test_legacy_fallback_accounts_cannot_hide_missing_fees_and_payment_methods(): void
    {
        $this->assignPermission('view', Invoice::class);
        $this->assignPermission('view', InvoicePayment::class);
        $settings = $this->settings(['manual_fee_account' => '2102', 'manual_payment_account' => '1010']);
        $this->school->update(['infor_settings' => $settings]);
        $invoice = $this->invoice('001');
        $invoice->invoiceItems()->update(['fee_id' => null]);
        $this->payment($invoice, 10000, '2024-08-15', ['payment_method_id' => null]);
        $this->getJson(route('invoices.infor', ['month' => '2024-08']))->assertUnprocessable()
            ->assertJsonPath('errors.export.0', 'Select a Sonar fee for Tuition & activities on invoice DEMO-001 before exporting to Infor.');
        $this->getJson(route('payments.infor', ['month' => '2024-08']))->assertUnprocessable()
            ->assertJsonPath('errors.export.0', 'Select a payment method for the 2024-08-15 payment on invoice DEMO-001 before exporting to Infor.');
        $this->user->allow('edit school settings');
        \Bouncer::refreshFor($this->user);
        $this->put(route('settings.school.infor.update'), $settings)->assertSessionHas('success');
        $this->assertArrayNotHasKey('manual_fee_account', $this->school->fresh()->infor_settings);
        $this->assertArrayNotHasKey('manual_payment_account', $this->school->fresh()->infor_settings);
    }

    public function test_download_uses_the_current_month_and_handles_unconfigured_and_empty_schools(): void
    {
        $this->travelTo(now()->setDate(2024, 8, 20));
        $this->assignPermission('view', Invoice::class);
        $url = route('invoices.infor');
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('export');

        $this->school->update(['infor_settings' => $this->settings(['fiscal_year_basis' => 'starting'])]);
        $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('export');
        $this->getJson(route('invoices.infor', ['month' => '2024-99']))->assertUnprocessable()->assertJsonValidationErrors('month');

        $this->invoice('001');
        $xml = simplexml_load_string($this->getJson($url)->assertOk()->assertDownload('infor-ABC-invoices-2024-08.xml')->streamedContent());
        $this->assertSame('0022024', (string) $xml->MethodContext->LedgerPostingParameters->DefaultPeriod);
    }

    public function test_settings_and_downloads_require_their_respective_permissions(): void
    {
        $this->getJson(route('invoices.infor'))->assertForbidden();
        $this->getJson(route('payments.infor'))->assertForbidden();
        $this->get(route('settings.school.infor'))->assertForbidden();
        $this->putJson(route('settings.school.infor.update'), $this->settings())->assertForbidden();

        $this->user->allow('edit school settings');
        \Bouncer::refreshFor($this->user);
        $this->get(route('settings.school.infor'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('settings/Infor'));
        $fee = $this->fee('2102');
        $otherFee = $this->fee('2100', ['school_id' => $this->otherSchoolId()]);
        $url = route('settings.school.infor.update');
        $this->putJson($url, $this->settings(['fee_accounts' => [$otherFee->id => '2100']]))
            ->assertUnprocessable()->assertJsonValidationErrors('fee_accounts');
        $this->putJson($url, $this->settings(['fee_accounts' => [$fee->id => '1116']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fee_accounts.'.$fee->id => 'Choose an account different from the student receivables account.']);
        $this->put($url, $this->settings(['fee_accounts' => [$fee->id => '2102']]))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('2102', $this->school->fresh()->infor_settings['fee_accounts'][$fee->id]);
        $this->assertArrayNotHasKey('infor_settings', $this->school->fresh()->toArray());
    }

    private function settings(array $overrides = []): array
    {
        return array_replace([
            'business_unit' => 'ABC',
            'operator' => 'FIN',
            'fiscal_start_month' => 7,
            'fiscal_year_basis' => 'ending',
            'invoice_journal_type' => 'GJ',
            'payment_journal_type' => 'TUINT',
            'control_account' => '9999',
            'receivable_account' => '1116',
            'discount_account' => '2103',
            'tax_account' => '2200',
            'use_fee_codes' => true,
            'fee_accounts' => [],
            'payment_accounts' => [$this->method->id => '1010'],
        ], $overrides);
    }

    private function invoice(string $suffix, ?Fee $fee = null, array $overrides = []): Invoice
    {
        $invoice = Invoice::factory()->create(array_replace([
            'user_uuid' => $this->user->uuid,
            'student_uuid' => $this->createStudent(['student_number' => 'DEMO'.$suffix])->uuid,
            'invoice_number' => 'DEMO-'.$suffix,
            'invoice_date' => '2024-08-09',
            'published_at' => '2024-08-09',
            'amount_due' => 92501,
        ], $overrides));
        $invoice->forceFill(['discount_total' => 10000, 'tax_due' => 2500, 'tax_label' => 'VAT'])->saveQuietly();
        $invoice->invoiceItems()->save(InvoiceItem::factory()->make([
            'name' => 'Tuition & activities',
            'quantity' => 1,
            'amount_per_unit' => 100001,
            'fee_id' => ($fee ?? $this->tuition)->id,
        ]));

        return $invoice;
    }

    private function payment(Invoice $invoice, int $amount, string $date, array $overrides = []): InvoicePayment
    {
        return $invoice->invoicePayments()->create(array_replace([
            'school_id' => $invoice->school_id,
            'tenant_id' => $invoice->tenant_id,
            'recorded_by' => $this->user->uuid,
            'payment_method_id' => $this->method->id,
            'amount' => $amount,
            'paid_at' => $date,
        ], $overrides));
    }

    private function fee(string $code, array $overrides = []): Fee
    {
        return Fee::factory()->create(array_replace([
            'tenant_id' => $this->tenant->id,
            'school_id' => $this->school->id,
            'code' => $code,
        ], $overrides));
    }

    private function otherSchoolId(): int
    {
        return $this->tenant->schools()->whereKeyNot($this->school->id)->firstOrFail()->id;
    }

    private function journals(SimpleXMLElement $xml): array
    {
        $journals = [];
        foreach ($xml->Payload->Ledger->Line as $line) {
            $journals[(string) $line->TransactionReference][] = $line;
        }

        return $journals;
    }

    private function values(array $lines, string $tag): array
    {
        return array_map(fn (SimpleXMLElement $line) => (string) $line->{$tag}, $lines);
    }
}
