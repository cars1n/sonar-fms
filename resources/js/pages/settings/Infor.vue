<template>
  <Authenticated>
    <form class="max-w-5xl space-y-6" @submit.prevent="save">
      <CardWrapper>
        <CardPadding class="space-y-6">
          <fieldset>
            <legend class="mb-4 text-lg font-medium">{{ __('Journal defaults') }}</legend>
            <div class="grid gap-4 md:grid-cols-3">
              <InputWrap v-for="field in journalFields" :key="field.name" :error="form.errors[field.name]">
                <Label :for="field.name" required>{{ field.label }}</Label>
                <Input
                  :id="field.name"
                  v-model="form[field.name]"
                  :maxlength="field.max"
                  :aria-describedby="field.help ? field.name + '-help' : undefined"
                  required
                />
                <HelpText v-if="field.help" :id="field.name + '-help'">{{ field.help }}</HelpText>
              </InputWrap>
              <InputWrap :error="form.errors.fiscal_start_month">
                <Label for="fiscal_start_month" required>{{ __('First month of the fiscal year') }}</Label>
                <Select id="fiscal_start_month" v-model="form.fiscal_start_month" aria-describedby="fiscal-year-example" required>
                  <option value="" disabled>{{ __('Choose a month') }}</option>
                  <option v-for="(month, index) in months" :key="index" :value="index + 1">{{ month }}</option>
                </Select>
              </InputWrap>
              <InputWrap :error="form.errors.fiscal_year_basis">
                <Label for="fiscal_year_basis" required>{{ __('Fiscal year label in Infor') }}</Label>
                <Select id="fiscal_year_basis" v-model="form.fiscal_year_basis" aria-describedby="fiscal-year-example" required>
                  <option value="ending">{{ __('Ending year') }}</option>
                  <option value="starting">{{ __('Starting year') }}</option>
                </Select>
              </InputWrap>
              <div class="flex flex-wrap items-center justify-between gap-x-3 rounded-md bg-gray-50 px-3 py-2 dark:bg-gray-700 md:col-span-3">
                <p id="fiscal-year-example" class="text-sm text-gray-700 dark:text-gray-100" aria-live="polite">
                  {{ fiscalExample
                    ? __('For example, :range becomes FY :year.', fiscalExample)
                    : __('Choose a first month to see an example.') }}
                </p>
                <FieldHelp :question="__('Which year do I choose?')">
                  <p>{{ __('Match your school’s fiscal calendar in Infor. The first month is period 1. Choose whether Infor labels the whole year by the calendar year it starts or ends.') }}</p>
                  <template v-if="fiscalExample">
                    <div class="rounded-lg bg-gray-100 p-4 dark:bg-gray-700">
                      <p class="font-medium">{{ fiscalExample.range }}</p>
                      <p v-if="fiscalExample.start === fiscalExample.end">
                        {{ __('A January start means both choices give FY :year.', { year: fiscalExample.start }) }}
                      </p>
                      <template v-else>
                        <p>{{ __('Starting year gives FY :year.', { year: fiscalExample.start }) }}</p>
                        <p>{{ __('Ending year gives FY :year.', { year: fiscalExample.end }) }}</p>
                      </template>
                    </div>
                    <p>{{ __('With your selection, December :start is period :period of FY :year. Sonar writes :code in the XML.', fiscalExample) }}</p>
                  </template>
                  <p v-else>{{ __('For example, if August 2026 through July 2027 is FY 2026 in Infor, choose Starting year. If it is FY 2027, choose Ending year.') }}</p>
                  <p>{{ __('This setting leaves the invoice and payment dates unchanged.') }}</p>
                </FieldHelp>
              </div>
            </div>
          </fieldset>

          <fieldset>
            <legend class="mb-4 text-lg font-medium">{{ __('Ledger accounts') }}</legend>
            <div class="grid gap-4 md:grid-cols-3">
              <InputWrap v-for="field in accountFields" :key="field.name" :error="form.errors[field.name]">
                <Label :for="field.name" :required="field.required">{{ field.label }}</Label>
                <Input
                  :id="field.name"
                  v-model="form[field.name]"
                  maxlength="15"
                  :required="field.required"
                  :aria-describedby="field.help ? field.name + '-help' : undefined"
                />
                <HelpText v-if="field.help" :id="field.name + '-help'">{{ field.help }}</HelpText>
                <FieldHelp v-if="field.name === 'receivable_account'" :question="__('Why one account?')">
                  <p>{{ __('The business unit identifies your school. The receivables account records what students owe. Ask Finance for that account number and enter it once for the whole school.') }}</p>
                  <p>{{ __('Sonar adds each student’s number on a separate line, even when siblings share a payment.') }}</p>
                  <table class="w-full text-left">
                    <caption class="mb-2 text-left font-medium">{{ __('Example of two students sharing one account') }}</caption>
                    <thead>
                      <tr>
                        <th scope="col" class="py-1">{{ __('Account number') }}</th>
                        <th scope="col" class="py-1">{{ __('Student number') }}</th>
                      </tr>
                    </thead>
                    <tbody class="font-mono">
                      <tr v-for="number in ['00001234', '00005678']" :key="number" class="border-t border-gray-200 dark:border-gray-600">
                        <td class="py-1">1116</td>
                        <td class="py-1">{{ number }}</td>
                      </tr>
                    </tbody>
                  </table>
                  <p>{{ __('In the XML, AccountCode holds the account number. AnalysisCode7 identifies the student.') }}</p>
                </FieldHelp>
                <FieldHelp v-else-if="field.name === 'control_account'" :question="__('What is suspense?')">
                  <p>{{ __('A suspense account temporarily holds amounts that Finance needs to investigate before assigning them to the correct account.') }}</p>
                  <p>{{ __('Ask Finance which account your school uses for reporting, suspense and balancing in Infor. It must be different from the student receivables account.') }}</p>
                  <div class="rounded-lg bg-gray-100 p-4 dark:bg-gray-700">
                    <p class="font-medium">{{ __('Where this code goes') }}</p>
                    <p>{{ __('Sonar puts this code in the XML header as ReportingAccount, SuspenseAccount and TransactionAmountAccount. Student balances stay on the receivables lines.') }}</p>
                  </div>
                  <p>{{ __('Sonar still stops the export if a journal is out of balance.') }}</p>
                </FieldHelp>
              </InputWrap>
            </div>
          </fieldset>
        </CardPadding>
      </CardWrapper>

      <CardWrapper>
        <CardPadding class="space-y-6">
          <fieldset id="scholarship-accounts" class="scroll-mt-6">
            <legend class="mb-2 text-lg font-medium">{{ __('Scholarship accounts') }}</legend>
            <HelpText>
              {{ __('The default account covers manual discounts and scholarships without their own account. Enter a separate code below only when a scholarship uses a different account.') }}
            </HelpText>
            <Alert v-if="form.errors.scholarship_accounts" role="alert" level="error" class="mt-3">{{ form.errors.scholarship_accounts }}</Alert>
            <div class="mt-3 divide-y divide-gray-200 dark:divide-gray-700">
              <div class="grid items-start gap-2 py-2 sm:grid-cols-2 sm:items-center">
                <Label for="discount_account">{{ __('Default scholarship and discount account') }}</Label>
                <InputWrap :error="form.errors.discount_account">
                  <Input id="discount_account" v-model="form.discount_account" maxlength="15" :placeholder="__('Infor account code')" />
                </InputWrap>
              </div>
              <div v-for="award in scholarships" :key="award.id" class="grid items-start gap-2 py-2 sm:grid-cols-2 sm:items-center">
                <Label :for="`scholarship-account-${award.id}`">{{ award.name }}</Label>
                <InputWrap :error="form.errors[`scholarship_accounts.${award.id}`]">
                  <Input
                    :id="`scholarship-account-${award.id}`"
                    v-model="form.scholarship_accounts[award.id]"
                    :placeholder="form.discount_account || __('Use default account')"
                    maxlength="15"
                  />
                </InputWrap>
              </div>
            </div>
          </fieldset>

          <fieldset v-if="fees.length">
            <legend class="mb-3 text-lg font-medium">{{ __('Fee accounts') }}</legend>
            <HelpText class="mb-3">{{ __('Link each charge to a Sonar fee on the invoice before exporting to Infor.') }}</HelpText>
            <CheckboxWrapper class="mb-3">
              <Checkbox id="use_fee_codes" v-model:checked="form.use_fee_codes" />
              <Label for="use_fee_codes">{{ __('Use existing Sonar fee codes where an Infor account is blank') }}</Label>
            </CheckboxWrapper>
            <Alert v-if="form.errors.fee_accounts" role="alert" level="error" class="mb-3">{{ form.errors.fee_accounts }}</Alert>
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
              <div v-for="fee in fees" :key="fee.id" class="grid items-start gap-2 py-2 sm:grid-cols-2 sm:items-center">
                <Label :for="`fee-account-${fee.id}`">
                  {{ fee.name }} <span v-if="fee.code" class="text-gray-600 dark:text-gray-400">({{ fee.code }})</span>
                </Label>
                <InputWrap :error="form.errors[`fee_accounts.${fee.id}`]">
                  <Input
                    :id="`fee-account-${fee.id}`"
                    v-model="form.fee_accounts[fee.id]"
                    :placeholder="form.use_fee_codes && fee.code ? fee.code : __('Infor account code')"
                    maxlength="15"
                  />
                </InputWrap>
              </div>
            </div>
          </fieldset>

          <fieldset>
            <legend class="mb-3 text-lg font-medium">{{ __('Payment method accounts') }}</legend>
            <HelpText class="mb-3">
              {{ paymentMethods.length
                ? __('Each payment needs a payment method with an Infor account before you can export collections.')
                : __('Add a payment method in School settings, then enter its Infor account here. Assign a method to each payment before exporting collections.') }}
            </HelpText>
            <Alert v-if="form.errors.payment_accounts" role="alert" level="error" class="mb-3">{{ form.errors.payment_accounts }}</Alert>
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
              <div v-for="method in paymentMethods" :key="method.id" class="grid items-start gap-2 py-2 sm:grid-cols-2 sm:items-center">
                <Label :for="`payment-account-${method.id}`">{{ method.name }}</Label>
                <InputWrap :error="form.errors[`payment_accounts.${method.id}`]">
                  <Input :id="`payment-account-${method.id}`" v-model="form.payment_accounts[method.id]" :placeholder="__('Infor account code')" maxlength="15" />
                </InputWrap>
              </div>
            </div>
          </fieldset>
        </CardPadding>
        <CardAction>
          <Button type="submit" :loading="form.processing">{{ __('Save Infor settings') }}</Button>
        </CardAction>
      </CardWrapper>
    </form>
  </Authenticated>
</template>

<script setup>
import { computed, inject, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import Alert from '@/components/Alert.vue'
import Authenticated from '@/layouts/Authenticated.vue'
import Button from '@/components/Button.vue'
import CardAction from '@/components/CardAction.vue'
import CardPadding from '@/components/CardPadding.vue'
import CardWrapper from '@/components/CardWrapper.vue'
import Checkbox from '@/components/forms/Checkbox.vue'
import CheckboxWrapper from '@/components/forms/CheckboxWrapper.vue'
import FieldHelp from '@/components/forms/FieldHelp.vue'
import HelpText from '@/components/HelpText.vue'
import Input from '@/components/forms/Input.vue'
import InputWrap from '@/components/forms/InputWrap.vue'
import Label from '@/components/forms/Label.vue'
import Select from '@/components/forms/Select.vue'

const props = defineProps({ settings: Object, fees: Array, scholarships: Array, paymentMethods: Array })
const __ = inject('$translate')
const route = inject('$route')
const form = useForm({
  business_unit: '',
  operator: '',
  fiscal_start_month: '',
  fiscal_year_basis: 'ending',
  invoice_journal_type: 'GJ',
  payment_journal_type: 'TUINT',
  control_account: '9999',
  receivable_account: '',
  discount_account: '',
  tax_account: '',
  use_fee_codes: false,
  ...props.settings,
  scholarship_accounts: Object.fromEntries(props.scholarships.map(award => [award.id, props.settings.scholarship_accounts?.[award.id] ?? ''])),
  fee_accounts: Object.fromEntries(props.fees.map(fee => [fee.id, props.settings.fee_accounts?.[fee.id] ?? ''])),
  payment_accounts: Object.fromEntries(props.paymentMethods.map(method => [method.id, props.settings.payment_accounts?.[method.id] ?? ''])),
})

const journalFields = [
  { name: 'business_unit', label: __('Business unit code'), max: 3, help: __('This code identifies your school in Infor, such as CIS for Chengdu.') },
  { name: 'operator', label: __('Infor user ID'), max: 50 },
  { name: 'invoice_journal_type', label: __('Invoice journal type'), max: 5 },
  { name: 'payment_journal_type', label: __('Collection journal type'), max: 5 },
]
const accountFields = [
  {
    name: 'receivable_account',
    label: __('Student receivables account number'),
    required: true,
    help: __('Enter the Infor account number for what students owe. Sonar adds each student’s own number automatically.'),
  },
  {
    name: 'control_account',
    label: __('Reporting and suspense account number'),
    required: true,
    help: __('Enter the separate account number Infor uses for reporting and balancing imports.'),
  },
  { name: 'tax_account', label: __('Tax') },
]
const formatter = new Intl.DateTimeFormat(undefined, { month: 'long', timeZone: 'UTC' })
const months = Array.from({ length: 12 }, (_, index) => formatter.format(new Date(Date.UTC(2024, index, 1))))

// December always falls in the first calendar year of the example, whatever the start month.
const fiscalExample = computed(() => {
  const month = Number(form.fiscal_start_month)
  if (!month) return null

  const start = 2026
  const end = month === 1 ? start : start + 1
  const year = form.fiscal_year_basis === 'ending' ? end : start
  const period = 13 - month
  const range = `${months[month - 1]} ${start} – ${months.at(month - 2)} ${end}`
  return { start, end, range, year, period, code: String(period).padStart(3, '0') + year }
})

onMounted(() => {
  if (window.location.hash === '#scholarship-accounts') {
    document.getElementById('discount_account')?.focus({ preventScroll: true })
    document.getElementById('scholarship-accounts')?.scrollIntoView()
  }
})

function save () {
  form.put(route('settings.school.infor.update'), { preserveScroll: true })
}
</script>
