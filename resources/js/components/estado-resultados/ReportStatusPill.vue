<script setup lang="ts">
/**
 * ReportStatusPill — píldora con el estado del reporte (Preliminar, Cifras
 * completas, Cifras aprobadas o Versión sustituida) que abre un popover con el detalle.
 *
 * Se usa en ErCommandBar. El popover lista los motivos por los que las cifras
 * aún pueden cambiar y, si la página lo provee (inject 'er:goFuentes'), un
 * enlace para ir a Fuentes a resolverlos.
 *
 * Props:
 * - report: metadatos de la versión mostrada (null si aún no hay reporte).
 * - complete: respaldo cuando no hay `report`: true = todas las fuentes completas.
 * - blockers: motivos pendientes.
 */
import { BadgeCheck, CircleDashed, ShieldAlert } from 'lucide-vue-next';
import { computed, inject } from 'vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { ReportMeta } from './types';

const props = defineProps<{
    report: ReportMeta | null;
    complete: boolean;
    /** Motivos por los que las cifras aún pueden cambiar. */
    blockers: string[];
}>();

/** Preliminar o definitivo: lo decide el backend (meta.report.preliminary). */
const view = computed(() => {
    const r = props.report;
    // Una versión aprobada o sustituida está congelada: nunca se presenta como preliminar.
    const preliminary =
        r?.source === 'snapshot' ? false : r ? r.preliminary : !props.complete;

    if (preliminary) {
        return {
            tone: 'amber',
            label: 'Preliminar',
            sub: `${props.blockers.length} motivo(s)`,
            icon: ShieldAlert,
        };
    }

    if (r?.source === 'snapshot') {
        return {
            tone: r.status === 'aprobado' ? 'emerald' : 'slate',
            label:
                r.status === 'aprobado'
                    ? 'Cifras aprobadas'
                    : 'Versión sustituida',
            sub: `v${r.version}`,
            icon: r.status === 'aprobado' ? BadgeCheck : CircleDashed,
        };
    }

    return {
        tone: 'emerald',
        label: 'Cifras completas',
        sub: null,
        icon: BadgeCheck,
    };
});

/** Acceso a Fuentes provisto por la página (sin pasar por la barra de comandos). */
const goFuentes = inject<(() => void) | null>('er:goFuentes', null);

/** Clases de borde/fondo/texto por tono de la píldora. */
const TONES: Record<string, string> = {
    emerald: 'border-success-border bg-success-soft text-success',
    amber: 'border-warning-border bg-warning-soft text-warning',
    cyan: 'border-info-border bg-info-soft text-info',
    slate: 'border-border bg-muted text-foreground',
};
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <button
                type="button"
                class="group inline-flex items-center gap-1.5 rounded-sm border px-3 py-1.5 text-xs font-semibold transition hover:shadow-soft-xs focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
                :class="TONES[view.tone]"
                :aria-label="`Estado del reporte: ${view.label}. Ver detalle`"
            >
                <span class="relative flex size-2">
                    <span
                        class="relative inline-flex size-2 rounded-full"
                        :class="
                            view.tone === 'amber'
                                ? 'bg-warning'
                                : view.tone === 'emerald'
                                  ? 'bg-success'
                                  : 'bg-current'
                        "
                    />
                </span>
                {{ view.label }}
                <span v-if="view.sub" class="font-semibold opacity-75">{{
                    view.sub
                }}</span>
            </button>
        </PopoverTrigger>
        <!-- Detalle: encabezado, motivos o explicación, y acceso a Fuentes -->
        <PopoverContent class="w-96 rounded-xl p-0" align="center">
            <div class="border-b px-4 py-3">
                <p class="flex items-center gap-2 text-sm font-semibold">
                    <component :is="view.icon" class="size-4" />
                    {{
                        report?.source === 'snapshot'
                            ? report.status === 'aprobado'
                                ? 'Cifras aprobadas: ya no cambian'
                                : 'Versión sustituida por una posterior'
                            : complete
                              ? 'Todas las fuentes y revisiones están completas'
                              : 'Por qué las cifras aún pueden cambiar'
                    }}
                </p>
                <p
                    v-if="report?.approved_by"
                    class="mt-1 text-xs text-muted-foreground"
                >
                    Aprobado por {{ report.approved_by }} ·
                    {{ report.approved_at }}
                </p>
            </div>
            <ul
                v-if="blockers.length"
                class="max-h-72 space-y-2 overflow-y-auto px-4 py-3 text-xs leading-relaxed"
            >
                <li v-for="(b, i) in blockers" :key="i" class="flex gap-2">
                    <span
                        class="mt-1.5 size-1.5 shrink-0 rounded-full bg-warning"
                    />
                    <span>{{ b }}</span>
                </li>
            </ul>
            <p
                v-else-if="report?.source === 'snapshot'"
                class="px-4 py-3 text-xs text-muted-foreground"
            >
                Se muestra tal como quedó al aprobarse. Para corregir algo hay
                que abrir una versión nueva.
            </p>
            <p v-else class="px-4 py-3 text-xs text-muted-foreground">
                Fuentes cargadas, conciliación procesada, sin pendientes,
                ajustes capturados y validaciones en $0.00.
            </p>
            <div
                v-if="
                    goFuentes &&
                    blockers.length &&
                    report?.source !== 'snapshot'
                "
                class="border-t px-4 py-2.5"
            >
                <button
                    type="button"
                    class="text-xs font-semibold text-success hover:underline focus-visible:ring-2 focus-visible:ring-ring/50 focus-visible:outline-none"
                    @click="goFuentes()"
                >
                    Ver qué falta y cómo resolverlo →
                </button>
            </div>
        </PopoverContent>
    </Popover>
</template>
