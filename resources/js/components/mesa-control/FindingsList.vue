<script setup lang="ts">
/**
 * FindingsList — hallazgos y plan de acción del periodo, SOLO LECTURA (se
 * registran y editan en Chat Manager): hallazgo, acción, responsable, fecha
 * compromiso, quién lo registró y cuándo.
 */
import { dateTime, shortDate } from '@/lib/mesaControl';
import type { McFinding } from '@/types/mesaControl';

defineProps<{ findings: McFinding[]; timezone?: string }>();
</script>

<template>
    <ul v-if="findings.length" class="divide-y divide-border">
        <li v-for="f in findings" :key="f.id" class="py-3 first:pt-0 last:pb-0">
            <p class="text-sm text-foreground">{{ f.finding }}</p>
            <p v-if="f.action" class="mt-1 text-sm text-muted-foreground">
                <span class="font-medium text-foreground">Acción:</span>
                {{ f.action }}
            </p>
            <p
                class="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground"
            >
                <span v-if="f.responsible"
                    >Responsable: {{ f.responsible }}</span
                >
                <span v-if="f.due_date"
                    >Compromiso: {{ shortDate(f.due_date) }}</span
                >
                <span
                    >Registró {{ f.author }} ·
                    {{ dateTime(f.updated_at, timezone) }}</span
                >
            </p>
        </li>
    </ul>
    <p v-else class="text-sm text-muted-foreground">
        Sin hallazgos registrados para este periodo.
    </p>
</template>
