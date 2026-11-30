<script setup lang="ts">
/**
 * OkrEvidencePanel — panel "Evidencias y check-ins" del detalle de un OKR
 * (8.10 §7, 19-oct-2026): lo que respalda el seguimiento semana a semana.
 * Se usa en pages/Okr/Show.
 *
 * Compacto: muestra las 5 evidencias y los 4 check-ins más recientes, con
 * acceso directo para subir evidencia o registrar seguimiento.
 *
 * Props:
 * - objective: OKR mostrado (se usa su lifecycle_status).
 * - evidences: evidencias subidas (cada una se descarga en /okr/evidences/{id}/download).
 * - checkIns: check-ins semanales registrados.
 * - canUploadEvidence: muestra el botón "Subir evidencia".
 * - canCheckin: muestra "Registrar seguimiento" (solo si el OKR está activo).
 *
 * Emits:
 * - evidence: abrir el diálogo para subir evidencia.
 * - checkin: abrir el diálogo de check-in.
 */
import { ClipboardCheck, Download, Upload } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { formatFriendlyDate } from '@/lib/okrFormat';

defineProps<{
    objective: any;
    evidences: any[];
    checkIns: any[];
    canUploadEvidence: boolean;
    canCheckin: boolean;
}>();
const emit = defineEmits<{ evidence: []; checkin: [] }>();
</script>

<template>
    <section class="app-section">
        <!-- Encabezado del panel -->
        <header
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-border px-5 py-3.5"
        >
            <div>
                <h2 class="app-section-title">Evidencias y check-ins</h2>
                <p
                    class="mt-0.5 text-[13px] leading-relaxed text-muted-foreground"
                >
                    Respaldo del seguimiento semanal.
                </p>
            </div>
        </header>
        <div
            class="grid grid-cols-1 divide-y divide-border lg:grid-cols-2 lg:divide-x lg:divide-y-0"
        >
            <!-- Columna de evidencias -->
            <div class="min-w-0 space-y-3 p-5">
                <div class="flex min-h-8 items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-foreground">
                        Evidencias
                        <span
                            class="font-normal text-muted-foreground tabular-nums"
                            >({{ evidences.length }})</span
                        >
                    </h3>
                    <Button
                        v-if="canUploadEvidence"
                        size="sm"
                        variant="outline"
                        @click="emit('evidence')"
                        ><Upload aria-hidden="true" /> Subir evidencia</Button
                    >
                </div>
                <ul
                    v-if="evidences.length"
                    class="divide-y divide-border overflow-hidden rounded-lg border border-border"
                >
                    <li v-for="e in evidences.slice(0, 5)" :key="e.id">
                        <a
                            :href="`/okr/evidences/${e.id}/download`"
                            class="group flex items-center justify-between gap-3 px-3.5 py-2.5 text-xs transition-colors duration-150 hover:bg-hover"
                        >
                            <span class="min-w-0">
                                <span
                                    class="block truncate font-medium text-foreground"
                                    >{{ e.original_name }}</span
                                >
                                <span class="block text-muted-foreground"
                                    >{{
                                        e.week_number
                                            ? `Semana ${e.week_number} · `
                                            : ''
                                    }}{{ e.uploader }} ·
                                    {{ formatFriendlyDate(e.created_at) }}</span
                                >
                            </span>
                            <Download
                                class="size-4 shrink-0 text-muted-foreground transition-colors duration-150 group-hover:text-primary"
                                aria-label="Descargar"
                            />
                        </a>
                    </li>
                </ul>
                <p
                    v-if="!evidences.length"
                    class="rounded-lg border border-dashed border-border px-3.5 py-3 text-[13px] text-muted-foreground"
                >
                    Sin evidencias todavía.
                </p>
                <p
                    v-else-if="evidences.length > 5"
                    class="text-xs text-muted-foreground"
                >
                    +{{ evidences.length - 5 }} evidencia(s) anteriores.
                </p>
            </div>
            <!-- Columna de check-ins -->
            <div class="min-w-0 space-y-3 p-5">
                <div class="flex min-h-8 items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-foreground">
                        Check-ins
                        <span
                            class="font-normal text-muted-foreground tabular-nums"
                            >({{ checkIns.length }})</span
                        >
                    </h3>
                    <Button
                        v-if="
                            canCheckin &&
                            objective.lifecycle_status === 'active'
                        "
                        size="sm"
                        variant="outline"
                        @click="emit('checkin')"
                        ><ClipboardCheck aria-hidden="true" /> Registrar
                        seguimiento</Button
                    >
                </div>
                <ol v-if="checkIns.length" class="space-y-0">
                    <li
                        v-for="(c, i) in checkIns.slice(0, 4)"
                        :key="c.id"
                        class="relative flex gap-3 pb-4 text-xs last:pb-0"
                    >
                        <!-- Línea de tiempo: semana en un marcador y línea hacia el siguiente -->
                        <span
                            class="relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full bg-muted text-[11px] font-semibold text-foreground tabular-nums ring-1 ring-border"
                            :title="`Semana ${c.week_number}`"
                            >S{{ c.week_number }}</span
                        >
                        <span
                            v-if="i < Math.min(checkIns.length, 4) - 1"
                            class="absolute top-7 bottom-0 left-3.5 w-px bg-border"
                            aria-hidden="true"
                        />
                        <div class="min-w-0 pt-1">
                            <p class="font-medium text-foreground">
                                Semana {{ c.week_number }} · {{ c.user }}
                                <span class="font-normal text-muted-foreground"
                                    >·
                                    {{
                                        formatFriendlyDate(c.check_in_date)
                                    }}</span
                                >
                            </p>
                            <p
                                v-if="c.main_blocker"
                                class="mt-0.5 text-muted-foreground"
                            >
                                Bloqueo: {{ c.main_blocker }}
                            </p>
                            <p
                                v-if="c.corrective_action"
                                class="mt-0.5 text-muted-foreground"
                            >
                                Acción: {{ c.corrective_action }}
                            </p>
                        </div>
                    </li>
                </ol>
                <p
                    v-else
                    class="rounded-lg border border-dashed border-border px-3.5 py-3 text-[13px] text-muted-foreground"
                >
                    Sin check-ins todavía.
                </p>
            </div>
        </div>
    </section>
</template>
