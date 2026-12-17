<template>
  <Authenticated>
    <p v-if="!canCreate && !canUpdate" class="mb-4 text-sm">
      {{ __('You have view-only access. Ask a school administrator to set up or edit payment methods.') }}
    </p>
    <Table>
      <Thead>
        <tr>
          <Th>{{ __('Method') }}</Th>
          <Th class="hidden md:table-cell">{{ __('Description') }}</Th>
          <Th class="hidden lg:table-cell">{{ __('For import') }}</Th>
          <Th><span class="sr-only">{{ __('Actions') }}</span></Th>
        </tr>
      </Thead>
      <Tbody>
        <tr
          v-for="method in paymentMethods"
          :key="method.key"
        >
          <Td class="align-top" :lighter="false">
            <div class="flex flex-wrap items-center gap-2">
              <span>{{ method.label }}</span>
              <SolidBadge v-if="!method.payment_method.id" size="sm" color="yellow">
                {{ __('Not configured') }}
              </SolidBadge>
              <SolidBadge v-else-if="!method.payment_method.active" size="sm" color="primary">
                {{ __('Inactive') }}
              </SolidBadge>
            </div>
          </Td>
          <Td class="hidden md:table-cell">{{ method.description }}</Td>
          <Td class="hidden lg:table-cell">{{ method.detects_list }}</Td>
          <Td class="align-top text-right whitespace-nowrap">
            <Link
              v-if="method.payment_method.id && canUpdate"
              class="focus-visible:ring-2"
              :aria-label="__('Edit :method', { method: method.label })"
              :href="$route('payment-methods.edit', method.payment_method)"
            >
              {{ __('Edit') }}
            </Link>
            <Link
              v-else-if="!method.payment_method.id && canCreate"
              class="focus-visible:ring-2"
              :aria-label="__('Set up :method', { method: method.label })"
              :href="$route('payment-methods.create', { driver: method.key })"
            >
              {{ __('Set up') }}
            </Link>
          </Td>
        </tr>
      </Tbody>
    </Table>
  </Authenticated>
</template>

<script>
import { defineComponent } from 'vue'
import Authenticated from '@/layouts/Authenticated.vue'
import PageProps from '@/mixins/PageProps'
import Table from '@/components/tables/Table.vue'
import Thead from '@/components/tables/Thead.vue'
import Th from '@/components/tables/Th.vue'
import Tbody from '@/components/tables/Tbody.vue'
import Td from '@/components/tables/Td.vue'
import Link from '@/components/Link.vue'
import SolidBadge from '@/components/SolidBadge.vue'

export default defineComponent({
  mixins: [PageProps],
  components: {
    SolidBadge,
    Td,
    Tbody,
    Th,
    Thead,
    Table,
    Authenticated,
    Link,
  },
  props: {
    paymentMethods: Array,
    canCreate: Boolean,
    canUpdate: Boolean,
  },
})
</script>
