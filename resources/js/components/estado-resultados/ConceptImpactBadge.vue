<script setup lang="ts">
/**
 * ConceptImpactBadge — etiqueta corta de qué toca un tipo/tratamiento en el
 * Estado de Resultados («Afecta EBITDA», «Afecta EBT», «Después de la
 * utilidad», «Fuera del ER»), con la explicación completa en el título.
 *
 * La usan ConceptTypesPanel y ConceptTypePicker.
 *
 * Props:
 * - impact: efecto (de ConceptTypeService::impact o treatmentImpact), o null.
 */
import { IMPACT_SHORT, IMPACT_TONE } from './conceptTypes';
import type { Impact } from './conceptTypes';

defineProps<{ impact: Impact | null }>();
</script>

<template>
    <span
        v-if="impact"
        class="inline-flex shrink-0 items-center rounded-sm border px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap"
        :class="IMPACT_TONE[impact.key]"
        :title="impact.label"
        >{{ IMPACT_SHORT[impact.key] }}</span
    >
</template>
