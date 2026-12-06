<script setup lang="ts">
import { toast } from 'vue3-toastify';
import { useDataTable } from '~/composables/useDataTable';
import { useAuthStore } from '~/stores/auth';
import {
    WAITLIST_SHIFT_LABELS,
    WAITLIST_STATUS_LABELS,
    type WaitlistItem,
    type WaitlistShift,
    type WaitlistStatus,
} from '~/types/clinic';
import type { FilterCondition, FilterField, TableColumn } from '~/types/table';
import { apiRequest } from '~/utils/api';

definePageMeta({ permission: 'waitlist.view' });

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();

const entries = ref<WaitlistItem[]>([]);

const columns: TableColumn[] = [
    { key: 'patient_name', label: 'Paciente' },
    { key: 'specialty', label: 'Especialidade' },
    { key: 'preferred_shift', label: 'Turno' },
    { key: 'status', label: 'Status' },
    { key: 'created_at', label: 'Entrada' },
];

const filterFields: FilterField[] = [
    { key: 'patient_name', label: 'Paciente', type: 'text' },
    { key: 'specialty', label: 'Especialidade', type: 'text' },
    {
        key: 'preferred_shift',
        label: 'Turno',
        type: 'select',
        options: (Object.entries(WAITLIST_SHIFT_LABELS) as [WaitlistShift, string][]).map(([value, label]) => ({
            label,
            value,
        })),
    },
    {
        key: 'status',
        label: 'Status',
        type: 'select',
        options: (Object.entries(WAITLIST_STATUS_LABELS) as [WaitlistStatus, string][]).map(([value, label]) => ({
            label,
            value,
        })),
    },
    { key: 'created_at', label: 'Data de Entrada', type: 'date' },
];

const table = useDataTable(entries, filterFields, 'created_at');

// Hydrate table state from URL query
if (typeof route.query.q === 'string') table.search.value = route.query.q;
if (typeof route.query.sort_by === 'string') table.sortBy.value = route.query.sort_by;
if (route.query.sort_dir === 'asc' || route.query.sort_dir === 'desc') table.sortDirection.value = route.query.sort_dir;
if (route.query.per_page && !Number.isNaN(Number(route.query.per_page))) {
    table.perPage.value = Math.max(5, Math.min(100, Number(route.query.per_page)));
}
if (route.query.page && !Number.isNaN(Number(route.query.page))) {
    table.currentPage.value = Math.max(1, Number(route.query.page));
}
if (typeof route.query.filters === 'string') {
    try {
        const parsed = JSON.parse(route.query.filters) as FilterCondition[];
        if (Array.isArray(parsed)) {
            table.appliedFilters.value = parsed;
            table.draftFilters.value = parsed.map((item) => ({ ...item }));
        }
    } catch {
        // Ignore malformed filters query
    }
}

watch(
    [table.search, table.sortBy, table.sortDirection, table.perPage, table.currentPage, table.appliedFilters],
    () => {
        router.replace({
            query: {
                ...route.query,
                q: table.search.value || undefined,
                sort_by: table.sortBy.value || undefined,
                sort_dir: table.sortDirection.value || undefined,
                per_page: String(table.perPage.value),
                page: String(table.currentPage.value),
                filters: table.appliedFilters.value.length > 0 ? JSON.stringify(table.appliedFilters.value) : undefined,
            },
        });
    },
    { deep: true }
);

const loading = ref(true);

async function loadWaitlist(): Promise<void> {
    if (!auth.tenantId) return;
    loading.value = true;
    try {
        const res = await apiRequest<{ data: any[] }>('/api/tenant/waitlist?per_page=200', {
            tenantId: auth.tenantId,
        });
        entries.value = (res.data ?? []).map((item) => ({
            id: item.id,
            patient_name: item.patient?.name || 'Paciente',
            phone: item.patient?.phone || '—',
            preferred_shift: item.preferred_shift || 'ANY',
            specialty: item.professional?.specialty || item.professional?.name || '—',
            status: item.status || 'WAITING',
            created_at: String(item.preferred_date || item.created_at || '').slice(0, 10),
        }));
    } catch {
        if (import.meta.client) {
            toast.error('Erro ao carregar fila de espera.');
        }
    } finally {
        loading.value = false;
    }
}

watch(
    () => auth.tenantId,
    (id) => {
        if (id) loadWaitlist();
    },
    { immediate: true }
);

function notifyCandidate(item: WaitlistItem): void {
    item.status = 'NOTIFIED';
    toast.success(`Oferta de encaixe enviada via WhatsApp para ${item.patient_name}.`);
}
</script>

<template>
    <TemplatesCrudListTemplate
        title="Fila de Espera"
        description="Pacientes aguardando encaixe automático em caso de cancelamentos."
        table-title="Candidatos na Fila"
        table-description="Listagem paginada e ordenável da fila inteligente."
        search-placeholder="Buscar paciente ou especialidade..."
        :table="table"
        :fields="filterFields"
    >
        <TableDataTable
            :loading="loading"
            :columns="columns"
            :records="table.paginatedRecords.value"
            :total-count="table.filteredRecords.value.length"
            :sort-by="table.sortBy.value"
            :sort-direction="table.sortDirection.value"
            :current-page="table.currentPage.value"
            :per-page="table.perPage.value"
            :total-pages="table.totalPages.value"
            :start-index="table.startIndex.value"
            :page-numbers="table.pageNumbers.value"
            :selected-ids="table.selectedIds.value"
            @sort="table.sort"
            @toggle-all="table.toggleAllOnPage"
            @toggle-row="table.toggleSelection"
            @update:current-page="table.currentPage.value = $event"
            @update:per-page="table.perPage.value = $event"
        >
            <template #row="{ record }">
                <td class="px-4 py-2.5">
                    <div class="text-[12px] text-gray-900">{{ record.patient_name }}</div>
                    <div class="font-mono text-[10px] text-gray-400">{{ record.phone }}</div>
                </td>
                <td class="px-4 py-2.5 text-[12px] text-gray-600">{{ record.specialty }}</td>
                <td class="px-4 py-2.5 text-[11px] text-gray-500">
                    {{ WAITLIST_SHIFT_LABELS[record.preferred_shift] ?? record.preferred_shift }}
                </td>
                <td class="px-4 py-2.5">
                    <span class="rounded border border-gray-200 bg-gray-50 px-2 py-0.5 text-[10px] text-gray-700">
                        {{ WAITLIST_STATUS_LABELS[record.status] ?? record.status }}
                    </span>
                </td>
                <td class="px-4 py-2.5 text-[11px] tabular-nums text-gray-500">{{ record.created_at }}</td>
            </template>

            <template #actions="{ record }">
                <button
                    v-if="auth.can('waitlist.manage')"
                    type="button"
                    title="Notificar encaixe"
                    class="inline-flex size-7 items-center justify-center rounded text-gray-400 hover:bg-teal-50 hover:text-teal-600"
                    @click="notifyCandidate(record)"
                >
                    <Icon name="lucide:send" class="size-3.5" />
                </button>
            </template>
        </TableDataTable>
    </TemplatesCrudListTemplate>
</template>
