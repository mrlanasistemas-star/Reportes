<script setup lang="ts">
/**
 * DrillDialog — solicitudes que integran una cifra (drill-down), con los
 * mismos filtros del tablero, paginadas por cursor («Anterior» / «Siguiente»).
 * Cada folio abre la conversación en Chat Manager en otra pestaña.
 *
 * Props:
 * - request: qué lista abrir (cifra, título y filtros extra) o null.
 * - query: periodo y filtros del tablero.
 * - analystId: en el tablero individual, la analista de la ruta.
 */
import {
    AlertCircle,
    ChevronLeft,
    ChevronRight,
    ExternalLink,
} from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import type { McDrillRequest } from '@/composables/useMesaControl';
import { getJson } from '@/composables/useMesaControl';
import { dateTime, formatValue, toSearch } from '@/lib/mesaControl';
import type { McDetailPage, McError, McQuery } from '@/types/mesaControl';

const props = defineProps<{
    request: McDrillRequest | null;
    query: McQuery;
    analystId?: number | null;
    periodLabel?: string | null;
    timezone?: string;
}>();

const open = defineModel<boolean>('open', { default: false });

const PAGE_SIZE = 25;
const page = ref<McDetailPage | null>(null);
const loading = ref(false);
const error = ref<McError | null>(null);
const pageNumber = ref(1);
let controller: AbortController | null = null;

async function load(cursor: string | null, step: -1 | 0 | 1): Promise<void> {
    if (!props.request) {
        return;
    }

    controller?.abort();
    const current = new AbortController();
    controller = current;
    loading.value = true;
    error.value = null;

    const q: McQuery = { ...props.query, ...props.request.extra };

    if (props.analystId) {
        q.analyst = props.analystId;
    }

    try {
        page.value = await getJson<McDetailPage>(
            `/mesa-de-control/datos/solicitudes?${toSearch(q, {
                metric: props.request.metric,
                limit: PAGE_SIZE,
                cursor,
            })}`,
            current.signal,
        );
        pageNumber.value =
            step === 0 ? 1 : Math.max(1, pageNumber.value + step);
    } catch (e) {
        if ((e as Error)?.name !== 'AbortError') {
            error.value = e as McError;
        }
    } finally {
        if (controller === current) {
            loading.value = false;
        }
    }
}

watch(
    () => [open.value, props.request] as const,
    ([isOpen, request]) => {
        if (isOpen && request) {
            page.value = null;
            void load(null, 0);
        } else if (!isOpen) {
            controller?.abort();
        }
    },
);

const rows = computed(() => page.value?.data ?? []);

function minutes(v: number | null): string {
    return v === null ? 'No disponible' : formatValue(v, 'minutes');
}

function outcomeClass(outcome: string | null): string {
    return outcome === 'approved'
        ? 'text-success'
        : outcome === 'rejected'
          ? 'text-danger'
          : outcome === 'cancelled'
            ? 'text-warning'
            : 'text-muted-foreground';
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="gap-0 p-0 sm:max-w-5xl">
            <div class="border-b border-border px-5 py-4 pr-12">
                <DialogTitle class="text-[15px] font-semibold">
                    {{ request?.title ?? 'Solicitudes' }}
                </DialogTitle>
                <DialogDescription class="mt-0.5 text-xs text-muted-foreground">
                    {{ periodLabel }} · Cada folio abre la conversación en Chat
                    Manager.
                </DialogDescription>
            </div>

            <div
                v-if="error"
                class="app-banner app-banner-danger m-5 items-center"
                role="alert"
            >
                <AlertCircle aria-hidden="true" />
                <p class="min-w-0 flex-1">{{ error.message }}</p>
                <Button variant="outline" size="sm" @click="load(null, 0)">
                    Reintentar
                </Button>
            </div>

            <div v-else class="app-table-content max-h-[60vh] overflow-y-auto">
                <table class="app-table min-w-[56rem]">
                    <thead class="sticky top-0 z-(--z-raised) bg-card">
                        <tr>
                            <th scope="col">Folio</th>
                            <th scope="col">Cliente</th>
                            <th scope="col">Sucursal</th>
                            <th scope="col">Analista</th>
                            <th scope="col">Resultado</th>
                            <th scope="col" class="text-right">Monto</th>
                            <th scope="col">Recibida</th>
                            <th scope="col" class="text-right">Lead time</th>
                            <th scope="col" class="text-right">Cola</th>
                            <th scope="col" class="text-right">Activa</th>
                            <th scope="col" class="text-right">Reprocesos</th>
                        </tr>
                    </thead>
                    <tbody
                        :class="
                            loading && page
                                ? 'opacity-50 transition-opacity'
                                : ''
                        "
                    >
                        <template v-if="loading && !page">
                            <tr v-for="i in 6" :key="i">
                                <td v-for="j in 11" :key="j">
                                    <Skeleton class="h-4 w-full max-w-24" />
                                </td>
                            </tr>
                        </template>
                        <tr v-for="r in rows" v-else :key="r.id">
                            <td class="whitespace-nowrap">
                                <a
                                    :href="r.url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-1 font-medium text-primary underline-offset-4 hover:underline"
                                    :title="`Abrir la solicitud ${r.folio} en Chat Manager`"
                                >
                                    {{ r.folio }}
                                    <ExternalLink
                                        class="size-3"
                                        aria-hidden="true"
                                    />
                                    <span class="sr-only"
                                        >(se abre en otra pestaña)</span
                                    >
                                </a>
                            </td>
                            <td
                                class="max-w-48 truncate"
                                :title="r.client ?? undefined"
                            >
                                {{ r.client ?? '—' }}
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        [r.product, r.type]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}
                                </p>
                            </td>
                            <td class="whitespace-nowrap">
                                {{ r.branch ?? '—' }}
                            </td>
                            <td class="max-w-40 truncate">
                                {{ r.analyst ?? 'Sin asignar' }}
                            </td>
                            <td class="whitespace-nowrap">
                                <span :class="outcomeClass(r.outcome)">
                                    {{ r.outcome_label ?? 'Sin resultado' }}
                                </span>
                                <p class="text-xs text-muted-foreground">
                                    {{ r.status }}
                                </p>
                            </td>
                            <td class="text-right whitespace-nowrap">
                                {{
                                    r.amount === null
                                        ? '—'
                                        : formatValue(r.amount, 'moneyCents')
                                }}
                            </td>
                            <td class="whitespace-nowrap">
                                {{ dateTime(r.received_at, timezone) }}
                            </td>
                            <td class="text-right whitespace-nowrap">
                                {{ minutes(r.lead_minutes) }}
                            </td>
                            <td class="text-right whitespace-nowrap">
                                {{ minutes(r.queue_minutes) }}
                            </td>
                            <td class="text-right whitespace-nowrap">
                                {{ minutes(r.active_minutes) }}
                            </td>
                            <td class="text-right">{{ r.reprocesses }}</td>
                        </tr>
                        <tr v-if="!loading && page && !rows.length">
                            <td
                                colspan="11"
                                class="py-8 text-center text-muted-foreground"
                            >
                                No hay solicitudes para esta cifra.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                class="flex items-center justify-between gap-3 border-t border-border px-5 py-3"
            >
                <p class="text-xs text-muted-foreground tabular-nums">
                    Página {{ pageNumber }} · {{ PAGE_SIZE }} por página
                </p>
                <nav class="flex gap-2" aria-label="Paginación">
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="loading || !page?.meta.prev_cursor"
                        @click="load(page?.meta.prev_cursor ?? null, -1)"
                    >
                        <ChevronLeft aria-hidden="true" /> Anterior
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="loading || !page?.meta.next_cursor"
                        @click="load(page?.meta.next_cursor ?? null, 1)"
                    >
                        Siguiente <ChevronRight aria-hidden="true" />
                    </Button>
                </nav>
            </div>
        </DialogContent>
    </Dialog>
</template>
