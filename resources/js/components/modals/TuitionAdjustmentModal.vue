<template>
  <Modal
    :headline="__('Add tuition adjustment')"
    :action-text="__('Add to invoice')"
    :initial-focus="feeSelect"
    :auto-close="false"
    @action="add"
    @close="$emit('close')"
  >
    <template v-if="!fees.length" #actions>
      <Button type="button" @click="emit('close')">{{ __('Close') }}</Button>
    </template>
    <p v-if="!fees.length" class="mt-3 text-sm">
      {{ __('Create a tuition fee under Fees before adding an adjustment.') }}
    </p>
    <div v-else class="mt-4 space-y-4 text-left" aria-live="polite">
      <p class="text-sm">
        {{ __('Add a separate charge for one period using the selected fee’s Infor account. This leaves the standard fee unchanged.') }}
      </p>
      <InputWrap :error="errors.fee">
        <Label for="tuition-fee" required>{{ __('Tuition fee') }}</Label>
        <Select ref="feeSelect" id="tuition-fee" v-model="feeId">
          <option disabled :value="null">{{ __('Select a tuition fee') }}</option>
          <option v-for="fee in fees" :key="fee.id" :value="fee.id">
            {{ fee.name }}{{ fee.code ? ' (' + fee.code + ')' : '' }}
          </option>
        </Select>
        <HelpText v-if="selectedFee">
          {{ __('Standard fee · :amount', { amount: displayCurrency(selectedFee.amount) }) }}
        </HelpText>
      </InputWrap>
      <InputWrap :error="errors.name">
        <Label for="tuition-name" required>{{ __('Description on invoice') }}</Label>
        <Input id="tuition-name" v-model="name" :placeholder="__('Q1 tuition (half quarter)')" maxlength="255" />
      </InputWrap>
      <InputWrap :error="errors.amount">
        <Label for="tuition-amount" required>{{ __('Amount to charge') }}</Label>
        <CurrencyInput id="tuition-amount" v-model="amount" />
      </InputWrap>
    </div>
  </Modal>
</template>

<script setup>
import { computed, inject, ref } from 'vue'
import Button from '@/components/Button.vue'
import Modal from '@/components/Modal.vue'
import HelpText from '@/components/HelpText.vue'
import InputWrap from '@/components/forms/InputWrap.vue'
import Label from '@/components/forms/Label.vue'
import Select from '@/components/forms/Select.vue'
import Input from '@/components/forms/Input.vue'
import CurrencyInput from '@/components/forms/CurrencyInput.vue'
import displaysCurrency from '@/composition/displaysCurrency'

const props = defineProps({ fees: { type: Array, required: true } })
const emit = defineEmits(['add', 'close'])
const { displayCurrency } = displaysCurrency()
const translate = inject('$translate')
const feeSelect = ref(null)
const feeId = ref(null)
const name = ref('')
const amount = ref(null)
const selectedFee = computed(() => props.fees.find(fee => fee.id === feeId.value))
const attempted = ref(false)
const errors = computed(() => {
  const messages = {}
  if (!attempted.value) return messages
  if (!selectedFee.value) messages.fee = translate('Select a tuition fee.')
  if (!name.value.trim()) messages.name = translate('Enter a description for this charge.')
  if (!Number.isSafeInteger(amount.value) || amount.value <= 0) {
    messages.amount = translate('Enter an amount greater than zero.')
  }
  return messages
})

function add () {
  attempted.value = true
  if (Object.keys(errors.value).length) return

  emit('add', { fee_id: feeId.value, name: name.value.trim(), amount_per_unit: amount.value })
  emit('close')
}
</script>
