<template>
  <button
    type="button"
    aria-haspopup="dialog"
    class="inline-flex min-h-8 items-center gap-1.5 rounded text-left text-sm font-medium text-primary-700 dark:text-primary-300 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
    @click="open = true"
  >
    <QuestionMarkCircleIcon class="h-5 w-5 shrink-0" aria-hidden="true" />
    {{ question }}
  </button>
  <Dialog :open="open" class="fixed inset-0 z-50" @close="open = false">
    <div class="fixed inset-0 bg-gray-900 bg-opacity-75" aria-hidden="true" />
    <div class="fixed inset-0 overflow-y-auto">
      <div class="flex min-h-full items-center justify-center p-4">
        <DialogPanel class="w-full max-w-lg rounded-2xl bg-white p-5 text-left shadow-xl dark:bg-gray-800 sm:p-6">
          <DialogTitle class="text-lg font-medium text-gray-900 dark:text-gray-100">
            {{ question }}
          </DialogTitle>
          <div class="mt-3 space-y-3 break-words text-sm leading-6 text-gray-700 dark:text-gray-200">
            <slot />
          </div>
          <div class="mt-5 flex justify-end">
            <Button type="button" @click="open = false">{{ __('Close') }}</Button>
          </div>
        </DialogPanel>
      </div>
    </div>
  </Dialog>
</template>

<script setup>
import { ref } from 'vue'
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/vue'
import { QuestionMarkCircleIcon } from '@heroicons/vue/outline'
import Button from '@/components/Button.vue'

defineProps({ question: { type: String, required: true } })
const open = ref(false)
</script>
