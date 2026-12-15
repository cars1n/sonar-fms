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
                <Input :id="field.name" v-model="form[field.name]" :maxlength="field.max" required />
              </InputWrap>
              <InputWrap :error="form.errors.fiscal_start_month">
                <Label for="fiscal_start_month" required>{{ __('First month of the fiscal year') }}</Label>
                <Select id="fiscal_start_month" v-model="form.fiscal_start_month" required>
                  <option value="" disabled>{{ __('Choose a month') }}</option>
                  <option v-for="(month, index) in months" :key="index" :value="index + 1">{{ month }}</option>
                </Select>
              </InputWrap>
              <InputWrap :error="form.errors.fiscal_year_basis">
                <Label for="fiscal_year_basis" required>{{ __('Fiscal year named for') }}</Label>
                <Select id="fiscal_year_basis" v-model="form.fiscal_year_basis" required>
                  <option value="ending">{{ __('Year it ends') }}</option>
                  <option value="starting">{{ __('Year it starts') }}</option>
                </Select>
              </InputWrap>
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

          <fieldset v-if="paymentMethods.length">
            <legend class="mb-3 text-lg font-medium">{{ __('Payment method accounts') }}</legend>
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
import { inject, onMounted } from 'vue'
import { useForm } from '@inertiajs/vue3'
import Alert from '@/components/Alert.vue'
import Authenticated from '@/layouts/Authenticated.vue'
import Button from '@/components/Button.vue'
import CardAction from '@/components/CardAction.vue'
import CardPadding from '@/components/CardPadding.vue'
import CardWrapper from '@/components/CardWrapper.vue'
import Checkbox from '@/components/forms/Checkbox.vue'
import CheckboxWrapper from '@/components/forms/CheckboxWrapper.vue'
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
  manual_fee_account: '',
  manual_payment_account: '',
  use_fee_codes: false,
  ...props.settings,
  scholarship_accounts: Object.fromEntries(props.scholarships.map(award => [award.id, props.settings.scholarship_accounts?.[award.id] ?? ''])),
  fee_accounts: Object.fromEntries(props.fees.map(fee => [fee.id, props.settings.fee_accounts?.[fee.id] ?? ''])),
  payment_accounts: Object.fromEntries(props.paymentMethods.map(method => [method.id, props.settings.payment_accounts?.[method.id] ?? ''])),
})

const journalFields = [
  { name: 'business_unit', label: __('Business unit'), max: 3 },
  { name: 'operator', label: __('Infor user ID'), max: 50 },
  { name: 'invoice_journal_type', label: __('Invoice journal type'), max: 5 },
  { name: 'payment_journal_type', label: __('Collection journal type'), max: 5 },
]
const accountFields = [
  {
    name: 'receivable_account',
    label: __('Shared student receivables account'),
    required: true,
    help: __('Enter one Infor account for the school. Sonar adds each student’s number to the XML automatically, even when siblings share a payment.'),
  },
  { name: 'control_account', label: __('Reporting and suspense account'), required: true, help: __('Infor uses this for reporting, suspense, and balancing. Use a separate account for student receivables.') },
  { name: 'tax_account', label: __('Tax') },
  { name: 'manual_fee_account', label: __('Manual invoice items'), help: __('Used for items without a Sonar fee.') },
  { name: 'manual_payment_account', label: __('Payments without a method'), help: __('Used when a payment has no recorded payment method.') },
]
const formatter = new Intl.DateTimeFormat(undefined, { month: 'long', timeZone: 'UTC' })
const months = Array.from({ length: 12 }, (_, index) => formatter.format(new Date(Date.UTC(2024, index, 1))))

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
