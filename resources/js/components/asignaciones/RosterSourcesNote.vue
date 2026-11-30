<script setup lang="ts">
/**
 * RosterSourcesNote — tres notas sobre las fuentes de la plantilla: presencia
 * (nómina NOI normal/fiscal), vigencia (directorio laboral del periodo) y
 * evidencia posterior (solo informativa). Columnas separadas por líneas finas
 * (sin cajas con borde: va dentro de la sección de la plantilla).
 *
 * Se usa en RosterOverviewPanel.
 *
 * Props:
 * - roster: resumen de la plantilla (fuentes y directorios).
 */
import type { LaborRosterSummary } from '@/types/asignaciones';

defineProps<{
    roster: LaborRosterSummary;
}>();
</script>

<template>
    <dl
        class="grid divide-y divide-border text-xs md:grid-cols-3 md:divide-x md:divide-y-0"
    >
        <!-- Presencia: nómina NOI -->
        <div class="min-w-0 py-2 md:py-0 md:pr-4">
            <dt class="font-medium text-foreground">Presencia: nómina NOI</dt>
            <dd class="mt-0.5 text-muted-foreground">
                {{ roster.fuentes.ambos }} en normal y fiscal ·
                {{ roster.fuentes.solo_normal }} solo normal ·
                {{ roster.fuentes.solo_fiscal }} solo fiscal. Cada persona
                cuenta una vez.
            </dd>
        </div>
        <!-- Vigencia: directorio laboral del periodo -->
        <div class="min-w-0 py-2 md:px-4 md:py-0">
            <dt class="font-medium text-foreground">
                Vigencia: directorio laboral
            </dt>
            <dd class="mt-0.5 break-words text-muted-foreground">
                <template v-if="roster.directorio?.vigente">{{
                    roster.directorio.vigente
                }}</template>
                <template v-else
                    >Sin directorio con corte válido para este periodo: ninguna
                    ausencia se confirma como baja por directorio.</template
                >
            </dd>
        </div>
        <!-- Evidencia posterior (no confirma bajas) -->
        <div class="min-w-0 py-2 md:py-0 md:pl-4">
            <dt class="font-medium text-foreground">
                Evidencia posterior (solo informativa)
            </dt>
            <dd class="mt-0.5 break-words text-muted-foreground">
                <template v-if="roster.directorio?.posterior"
                    >{{ roster.directorio.posterior }}. Un corte posterior no
                    confirma bajas de este periodo.</template
                >
                <template v-else
                    >No hay directorios con corte posterior al
                    periodo.</template
                >
            </dd>
        </div>
    </dl>
</template>
