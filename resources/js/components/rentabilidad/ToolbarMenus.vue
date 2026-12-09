<script setup lang="ts">
/**
 * ToolbarMenus — orden, vista (lista/tarjetas) y descarga en menús compactos
 * para la barra superior. La descarga exporta exactamente lo que se ve (mismas
 * personas y orden); con `employeeId` exporta la ficha de una persona.
 */
import {
    ArrowDownWideNarrow,
    ArrowUpNarrowWide,
    Check,
    Download,
    FileSpreadsheet,
    FileText,
    LayoutGrid,
    Rows3,
} from 'lucide-vue-next';
import { computed, ref } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { downloadFile } from '@/lib/downloadOverlay';
import type { HardDataSortKey } from '@/types/hardData';

const props = defineProps<{
    sortKey: HardDataSortKey;
    sortDir: 'asc' | 'desc';
    periodId: number | null;
    ids: number[];
    canExport: boolean;
    exportDisabled?: boolean;
}>();
const view = defineModel<'cards' | 'table'>('view', { required: true });
const emit = defineEmits<{
    sort: [key: HardDataSortKey, dir: 'asc' | 'desc'];
}>();

const SORTS: { key: HardDataSortKey; label: string }[] = [
    { key: 'ebitda', label: 'EBITDA' },
    { key: 'placement', label: 'Colocación' },
    { key: 'recovery', label: 'Recuperación' },
    { key: 'portfolio', label: 'Cartera' },
    { key: 'mora_pct', label: 'Mora' },
    { key: 'payroll', label: 'Nómina' },
    { key: 'seniority', label: 'Antigüedad' },
    { key: 'name', label: 'Nombre' },
];
const sortLabel = computed(
    () => SORTS.find((s) => s.key === props.sortKey)?.label ?? '',
);

function pickSort(key: HardDataSortKey): void {
    if (key === props.sortKey) {
        emit('sort', key, props.sortDir === 'asc' ? 'desc' : 'asc');
    } else {
        emit('sort', key, key === 'name' ? 'asc' : 'desc');
    }
}

const busy = ref(false);

async function download(format: 'excel' | 'pdf'): Promise<void> {
    if (!props.periodId || busy.value) {
        return;
    }

    const q = new URLSearchParams();

    if (props.ids.length) {
        q.set('ids', props.ids.join(','));
    }

    busy.value = true;

    try {
        await downloadFile(
            `/rentabilidad-individual/periodos/${props.periodId}/exportar/${format}${q.size ? `?${q}` : ''}`,
        );
    } finally {
        busy.value = false;
    }
}

const btn =
    'inline-flex h-10 shrink-0 items-center gap-2 rounded-lg border border-border bg-card px-3 text-sm font-medium text-foreground transition-colors hover:bg-muted active:scale-[0.98] disabled:pointer-events-none disabled:opacity-50';
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <button
                type="button"
                :class="btn"
                :title="`Ordenado por ${sortLabel}`"
            >
                <ArrowUpNarrowWide v-if="sortDir === 'asc'" class="size-4" />
                <ArrowDownWideNarrow v-else class="size-4" />
                <span class="hidden sm:inline">{{ sortLabel }}</span>
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-52">
            <DropdownMenuLabel class="text-xs font-medium text-muted-foreground"
                >Ordenar por</DropdownMenuLabel
            >
            <DropdownMenuItem
                v-for="s in SORTS"
                :key="s.key"
                @select.prevent="pickSort(s.key)"
            >
                <span class="flex-1">{{ s.label }}</span>
                <span
                    v-if="s.key === sortKey"
                    class="flex items-center gap-1 text-xs text-muted-foreground"
                >
                    {{
                        s.key === 'name'
                            ? sortDir === 'asc'
                                ? 'A–Z'
                                : 'Z–A'
                            : sortDir === 'desc'
                              ? 'mayor primero'
                              : 'menor primero'
                    }}
                    <Check class="size-3.5" />
                </span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>

    <div
        class="hidden h-10 shrink-0 rounded-lg border border-border bg-card p-0.5 sm:flex"
        role="group"
        aria-label="Vista"
    >
        <button
            type="button"
            :aria-pressed="view === 'table'"
            :class="[
                'flex w-9 items-center justify-center rounded-md transition-colors',
                view === 'table'
                    ? 'bg-muted text-foreground'
                    : 'text-muted-foreground hover:text-foreground',
            ]"
            title="Lista"
            @click="view = 'table'"
        >
            <Rows3 class="size-4" />
        </button>
        <button
            type="button"
            :aria-pressed="view === 'cards'"
            :class="[
                'flex w-9 items-center justify-center rounded-md transition-colors',
                view === 'cards'
                    ? 'bg-muted text-foreground'
                    : 'text-muted-foreground hover:text-foreground',
            ]"
            title="Tarjetas"
            @click="view = 'cards'"
        >
            <LayoutGrid class="size-4" />
        </button>
    </div>

    <DropdownMenu v-if="canExport">
        <DropdownMenuTrigger as-child>
            <button
                type="button"
                :class="btn"
                :disabled="exportDisabled || busy || !periodId"
            >
                <Download class="size-4" />
                <span class="hidden lg:inline">Descargar</span>
            </button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-60">
            <DropdownMenuLabel
                class="text-xs font-medium text-muted-foreground"
            >
                {{
                    ids.length
                        ? `Los ${ids.length} que estás viendo`
                        : 'Todos los colaboradores'
                }}
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuItem @select="download('excel')">
                <FileSpreadsheet class="size-4 text-success" /> Excel
            </DropdownMenuItem>
            <DropdownMenuItem @select="download('pdf')">
                <FileText class="size-4 text-danger" /> PDF ejecutivo
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
