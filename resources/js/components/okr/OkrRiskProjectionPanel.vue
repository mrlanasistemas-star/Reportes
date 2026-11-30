<script setup lang="ts">
/**
 * OkrRiskProjectionPanel — sección "Riesgo y proyección" del tablero OKR.
 * Se usa en pages/Okr/Dashboard.
 *
 * Muestra, por sucursal, el semáforo de salud y la proyección de cumplimiento
 * al cierre; si no hay filas muestra "Sin OKR activos en este alcance."
 *
 * Props:
 * - rows: filas con id, label (sucursal), health_status (semáforo) y
 *   projected_compliance (porcentaje proyectado o null si no hay dato).
 */
import { TrendingUp } from 'lucide-vue-next';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';

defineProps<{
    rows: {
        id: number;
        label: string;
        health_status: string | null;
        projected_compliance: number | null;
    }[];
}>();
</script>

<template>
    <AppSectionCard title="Riesgo y proyección" :padded="false">
        <div v-if="rows.length" class="app-table-content">
            <table class="app-table">
                <thead>
                    <tr>
                        <th class="w-8 pr-0">#</th>
                        <th>Sucursal</th>
                        <th>Estado</th>
                        <th class="text-right">Proyección de cierre</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in rows" :key="row.id">
                        <td class="pr-0 text-xs text-muted-foreground">
                            {{ i + 1 }}
                        </td>
                        <td
                            class="max-w-[140px] truncate font-medium text-foreground"
                            :title="row.label"
                        >
                            {{ row.label }}
                        </td>
                        <td class="whitespace-nowrap">
                            <OkrStatusBadge
                                kind="health"
                                :value="row.health_status"
                            />
                        </td>
                        <td
                            class="text-right font-medium whitespace-nowrap text-foreground"
                        >
                            {{
                                row.projected_compliance === null
                                    ? '—'
                                    : row.projected_compliance + '%'
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <AppEmptyState
            v-else
            bare
            title="Sin OKR activos en este alcance."
            message="La proyección de cierre aparece cuando un OKR activo acumula semanas con datos."
        >
            <template #icon><TrendingUp /></template>
        </AppEmptyState>
    </AppSectionCard>
</template>
