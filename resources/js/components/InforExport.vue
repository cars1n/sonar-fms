<template>
  <section aria-labelledby="infor-export-title" class="mb-5 rounded-md border border-gray-300 px-4 py-3 dark:border-gray-600">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 id="infor-export-title" class="text-sm font-medium">{{ options.receivablesUrl ? __('School-wide exports') : __('School-wide Infor export') }}</h2>
        <HelpText v-if="options.receivablesUrl">{{ __('Excel shows each student’s month-end balance, including amounts carried forward.') }}</HelpText>
        <HelpText v-if="options.configured">
          {{ kind === 'invoices' ? __('Infor XML includes published invoices dated in the selected month.') : __('Collections recorded for the selected month.') }}
        </HelpText>
        <HelpText v-else>{{ __('Set up the school’s Infor accounts and fiscal calendar to enable XML downloads.') }}</HelpText>
      </div>
      <form v-if="options.configured || options.receivablesUrl" class="flex flex-wrap items-end gap-3" @submit.prevent="download(!options.configured)">
        <div>
          <Label for="infor-export-month">{{ __('Month') }}</Label>
          <Input id="infor-export-month" v-model="month" type="month" required />
        </div>
        <Button v-if="options.configured" type="submit" :loading="downloading === 'xml'" :disabled="!!downloading">{{ __('Export Infor XML') }}</Button>
        <Button v-if="options.receivablesUrl" type="button" color="white" :disabled="!month || !!downloading" :loading="downloading === 'excel'" @click="download(true)">
          {{ __('Month-end receivables (Excel)') }}
        </Button>
      </form>
      <Button
        v-if="!options.configured && options.settingsUrl"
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
    <p v-if="downloaded" role="status" class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ downloaded }}</p>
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
const downloading = ref('')
const downloaded = ref('')

async function download (excel) {
  if (downloading.value) return

  downloading.value = excel ? 'excel' : 'xml'
  downloaded.value = ''
  error.value = ''
  scholarshipError.value = false

  try {
    const mime = excel ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/xml'
    const response = await http.get(excel ? props.options.receivablesUrl : props.options.endpoint, {
      params: { month: month.value },
      responseType: 'blob',
      headers: { Accept: 'application/json' },
      validateStatus: status => status === 200 || status === 422,
    })
    if (response?.status === 422) {
      const { errors, message } = JSON.parse(await response.data.text())
      scholarshipError.value = Boolean(errors.scholarship_accounts?.length)
      error.value = errors.scholarship_accounts?.[0] || errors.export?.[0] || errors.month?.[0] || message
      return
    }
    if (!response?.headers['content-type']?.startsWith(mime)) {
      throw new Error('Unexpected download response')
    }

    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = response.headers['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] || (excel ? 'receivables.xlsx' : 'infor-journal.xml')
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    downloaded.value = excel ? __('The Excel download has started.') : __('The XML download has started.')
  } catch {
    error.value = excel ? __('The Excel report could not be downloaded. Try again.') : __('The XML could not be downloaded. Try again.')
  } finally {
    downloading.value = ''
  }
}
</script>
