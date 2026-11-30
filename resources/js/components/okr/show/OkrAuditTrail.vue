<script setup lang="ts">
/**
 * OkrAuditTrail — bitácora plegable del OKR en pages/Okr/Show: cada cambio de
 * meta/peso/titular, activación, emisión o anulación de documentos, con quién
 * lo hizo, cuándo y su motivo. Los valores se muestran con su unidad ($, %).
 * Si no hay registros no se muestra nada.
 *
 * Props:
 * - logs: registros de la bitácora (action, field, old_value, new_value,
 *   unit, user, reason, created_at).
 */
import { ChevronDown, ScrollText } from 'lucide-vue-next';
import { formatByUnit, formatFriendlyDateTime } from '@/lib/okrFormat';

defineProps<{ logs: any[] }>();

/** Texto a mostrar cuando el registro es un cambio de campo (action = field_changed). */
const FIELD_LABELS: Record<string, string> = {
    weight: 'Ponderación modificada',
    target_value: 'Meta modificada',
    accountable_employee_id: 'Titular del OKR asignado',
};
/** Texto a mostrar por tipo de acción registrada. */
const ACTION_LABELS: Record<string, string> = {
    created: 'OKR creado',
    activated: 'OKR activado',
    key_result_removed: 'Resultado clave eliminado',
    key_result_completed: 'Key Result configurado',
    baseline_manual_authorized: 'Línea base manual autorizada',
    commitment_letter_issued: 'Carta Compromiso emitida',
    commitment_letter_voided: 'Carta Compromiso anulada',
    warning_issued: 'Warning emitido',
    warning_voided: 'Warning anulado',
};

/**
 * Título legible de un registro de la bitácora.
 * @param log registro de la bitácora.
 * @returns etiqueta del campo o de la acción; si no se conoce, "<campo> modificado".
 */
function label(log: any): string {
    if (log.action === 'field_changed' && FIELD_LABELS[log.field]) {
        return FIELD_LABELS[log.field];
    }

    return (
        ACTION_LABELS[log.action] ??
        (log.field ? `${log.field} modificado` : 'Actualización del OKR')
    );
}

/**
 * Formatea un valor anterior/nuevo del registro según el campo modificado
 * (meta y línea base con su unidad, peso con %).
 * @param log registro de la bitácora (aporta field y unit).
 * @param v valor a formatear.
 * @returns el valor formateado o "—" si está vacío.
 */
function value(log: any, v: any): string {
    if (v === null || v === undefined || v === '') {
        return '—';
    }

    if (['target_value', 'baseline_value'].includes(log.field)) {
        return formatByUnit(v, log.unit);
    }

    return log.field === 'weight' ? `${v}%` : String(v);
}
</script>

<template>
    <details v-if="logs.length" class="group app-section">
        <summary
            class="flex cursor-pointer list-none items-center gap-2 rounded-xl px-5 py-3.5 text-[15px] font-semibold text-foreground transition-colors duration-150 hover:bg-hover [&::-webkit-details-marker]:hidden"
        >
            <ScrollText
                class="size-4 text-muted-foreground"
                aria-hidden="true"
            />
            Bitácora del OKR ({{ logs.length }})
            <span
                class="ml-auto inline-flex items-center gap-1 text-xs font-normal text-muted-foreground"
                ><span class="group-open:hidden">Ver cambios</span
                ><ChevronDown
                    class="size-4 transition-transform duration-150 group-open:rotate-180"
                    aria-hidden="true"
            /></span>
        </summary>
        <ol class="space-y-3 border-t border-border px-5 py-4">
            <li
                v-for="log in logs"
                :key="log.id"
                class="relative pl-4 text-xs before:absolute before:top-1.5 before:left-0 before:size-1.5 before:rounded-full before:bg-border"
            >
                <p class="font-medium text-foreground">
                    {{ label(log) }}
                    <span
                        v-if="log.old_value !== null || log.new_value !== null"
                        class="font-normal text-muted-foreground"
                        >— {{ value(log, log.old_value) }} →
                        {{ value(log, log.new_value) }}</span
                    >
                </p>
                <p class="text-muted-foreground">
                    {{ log.user ?? 'Sistema' }} ·
                    {{ formatFriendlyDateTime(log.created_at)
                    }}<span v-if="log.reason"> · "{{ log.reason }}"</span>
                </p>
            </li>
        </ol>
    </details>
</template>
