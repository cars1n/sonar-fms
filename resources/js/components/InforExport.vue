<template>
  <section aria-labelledby="infor-export-title" class="mb-5 rounded-md border border-gray-300 px-4 py-3 dark:border-gray-600">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 id="infor-export-title" class="text-sm font-medium">{{ __('School-wide Infor export') }}</h2>
        <HelpText v-if="options.configured">
          {{ kind === 'invoices' ? __('Published invoices dated in the selected month.') : __('Collections recorded for the selected month.') }}
        </HelpText>
        <HelpText v-else>{{ __('Set up the school’s Infor accounts and fiscal calendar to enable downloads.') }}</HelpText>
      </div>
      <form v-if="options.configured" class="flex flex-wrap items-end gap-3" @submit.prevent="download">
        <div>
          <Label for="infor-export-month">{{ __('Month') }}</Label>
          <Input id="infor-export-month" v-model="month" type="month" required />
        </div>
        <Button type="submit" :loading="downloading">{{ __('Export Infor XML') }}</Button>
      </form>
      <Button
        v-else-if="options.settingsUrl"
        component="inertia-link"
        color="white"
        size="sm"
        :href="options.settingsUrl"
      >{{ __('Set up Infor export') }}</Button>
    </div>
    <Alert v-if="error" role="alert" level="error" class="mt-3">
      {{ error }}
      <template v-if="scholarshipError">
        <a v-if="options.settingsUrl" class="ml-1 font-semibold underline" :href="options.settingsUrl + '#scholarship-accounts'">
          {{ __('Open scholarship accounts') }}
        </a>
        <span v-else>{{ __('Ask a school administrator to update these settings.') }}</span>
      </template>
    </Alert>
    <p v-if="downloaded" role="status" class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('The XML download has started.') }}</p>
  </section>
</template>

<script setup>
import { inject, ref } from 'vue'
import Alert from '@/components/Alert.vue'
import Button from '@/components/Button.vue'
import HelpText from '@/components/HelpText.vue'
import Input from '@/components/forms/Input.vue'
import Label from '@/components/forms/Label.vue'

const props = defineProps({ options: Object, kind: String })
const __ = inject('$translate')
const http = inject('$http')
const month = ref(props.options.month)
const error = ref('')
const scholarshipError = ref(false)
const downloading = ref(false)
const downloaded = ref(false)

async function download () {
  if (downloading.value) return

  downloading.value = true
  downloaded.value = false
  error.value = ''
  scholarshipError.value = false

  try {
    const response = await http.get(props.options.endpoint, {
      params: { month: month.value },
      headers: { Accept: 'application/json' },
      validateStatus: status => status === 200 || status === 422,
    })
    if (response?.status === 422) {
      const errors = response.data.errors
      scholarshipError.value = Boolean(errors.scholarship_accounts?.length)
      error.value = errors.scholarship_accounts?.[0] || errors.export?.[0] || errors.month?.[0] || response.data.message
      return
    }
    if (!response?.headers['content-type']?.startsWith('application/xml')) {
      throw new Error('Unexpected download response')
    }

    const url = URL.createObjectURL(new Blob([response.data], { type: 'application/xml' }))
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] || 'infor-journal.xml'
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    downloaded.value = true
  } catch {
    error.value = __('The XML could not be downloaded. Try again.')
  } finally {
    downloading.value = false
  }
}
</script>
