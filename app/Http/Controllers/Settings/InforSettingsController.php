<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Response;

class InforSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $school = $request->school();
        $title = __('Infor export settings');

        return inertia('settings/Infor', [
            'title' => $title,
            'breadcrumbs' => [$this->makeBreadcrumb(__('School settings'), route('settings.school'))],
            'settings' => $school->infor_settings ?? (object) [],
            'fees' => $school->fees()->orderBy('name')->get(['id', 'name', 'code']),
            'scholarships' => $school->scholarships()->orderBy('name')->get(['id', 'name']),
            'paymentMethods' => $school->paymentMethods()->get()->map(fn ($method) => [
                'id' => $method->id,
                'name' => $method->name,
            ]),
        ])->withViewData(compact('title'));
    }

    public function update(Request $request): RedirectResponse
    {
        $school = $request->school();
        $account = ['nullable', 'string', 'max:15', 'not_regex:/[[:cntrl:]]/'];
        $offset = [...$account, 'different:receivable_account'];
        $journalType = ['required', 'string', 'max:5', 'not_regex:/[[:cntrl:]]/'];
        $settings = $request->validate([
            'business_unit' => ['required', 'alpha_num:ascii', 'size:3'],
            'operator' => ['required', 'string', 'max:50', 'not_regex:/[[:cntrl:]]/'],
            'fiscal_start_month' => ['required', 'integer', 'between:1,12'],
            'fiscal_year_basis' => ['required', Rule::in(['starting', 'ending'])],
            'invoice_journal_type' => $journalType,
            'payment_journal_type' => $journalType,
            'control_account' => array_replace($offset, ['required']),
            'receivable_account' => array_replace($account, ['required']),
            'discount_account' => $offset,
            'scholarship_accounts' => ['sometimes', 'array'],
            'scholarship_accounts.*' => $offset,
            'tax_account' => $offset,
            'manual_fee_account' => $offset,
            'manual_payment_account' => $offset,
            'use_fee_codes' => ['required', 'boolean'],
            'fee_accounts' => ['present', 'array'],
            'fee_accounts.*' => $offset,
            'payment_accounts' => ['present', 'array'],
            'payment_accounts.*' => $offset,
        ], [
            'different' => __('Choose an account different from the student receivables account.'),
        ]);

        if (array_diff(array_keys($settings['scholarship_accounts'] ?? []), $school->scholarships()->pluck('id')->all())) {
            throw ValidationException::withMessages(['scholarship_accounts' => __('Choose scholarships from the current school.')]);
        }

        // Keep mappings when a previously opened settings form omits this section.
        $settings['scholarship_accounts'] ??= $school->infor_settings['scholarship_accounts'] ?? [];

        if (array_diff(array_keys($settings['fee_accounts']), $school->fees()->pluck('id')->all())) {
            throw ValidationException::withMessages(['fee_accounts' => __('Choose fees from the current school.')]);
        }

        if (array_diff(array_keys($settings['payment_accounts']), $school->paymentMethods()->pluck('id')->all())) {
            throw ValidationException::withMessages(['payment_accounts' => __('Choose payment methods from the current school.')]);
        }

        $school->update(['infor_settings' => $settings]);

        return back()->with('success', __('Infor export settings saved.'));
    }
}
