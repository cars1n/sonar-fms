<template>
  <Authenticated>
    <CardWrapper>
      <CardPadding v-if="scholarship.description">
        <p class="whitespace-pre-line break-words">{{ scholarship.description }}</p>
      </CardPadding>
      <CardPadding>
        <dl class="grid gap-6 sm:grid-cols-3">
          <div>
            <dt class="text-sm text-gray-500 dark:text-gray-300">{{ __('Default amount') }}</dt>
            <dd class="mt-1 font-medium">{{ scholarship.amount == null ? '—' : displayCurrency(scholarship.amount) }}</dd>
          </div>
          <div>
            <dt class="text-sm text-gray-500 dark:text-gray-300">{{ __('Default percentage') }}</dt>
            <dd class="mt-1 font-medium">{{ scholarship.percentage_formatted }}</dd>
          </div>
          <div v-if="resolutionStrategy && scholarship.amount && scholarship.percentage">
            <dt class="text-sm text-gray-500 dark:text-gray-300">{{ __('Resolution strategy') }}</dt>
            <dd class="mt-1 font-medium">{{ resolutionStrategy }}</dd>
          </div>
        </dl>
      </CardPadding>
    </CardWrapper>
  </Authenticated>
</template>

<script setup>
import Authenticated from '@/layouts/Authenticated.vue'
import CardWrapper from '@/components/CardWrapper.vue'
import CardPadding from '@/components/CardPadding.vue'
import displaysCurrency from '@/composition/displaysCurrency.js'

defineProps({
  scholarship: { type: Object, required: true },
  resolutionStrategy: String,
})

const { displayCurrency } = displaysCurrency()
</script>
