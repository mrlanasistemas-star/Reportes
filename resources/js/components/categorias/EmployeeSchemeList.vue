<script setup lang="ts">
/**
 * EmployeeSchemeList — sección «Colaboradores»: explica cómo se decide la
 * categoría de una persona y lista los esquemas (el General y los de cada
 * puesto). Solo avisa lo que el usuario pide; Index decide qué hacer.
 */
import { Info, Plus } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import type {
    CategoryMetric,
    CategoryPosition,
    EmployeeScheme,
} from '@/types/categorias';
import EmployeeSchemeCard from './EmployeeSchemeCard.vue';

defineProps<{
    schemes: EmployeeScheme[];
    metrics: CategoryMetric[];
    positions: CategoryPosition[];
    canEdit: boolean;
    canPreview: boolean;
}>();
const emit = defineEmits<{
    create: [];
    edit: [scheme: EmployeeScheme];
    remove: [scheme: EmployeeScheme];
    preview: [scheme: EmployeeScheme];
}>();
</script>

<template>
    <section aria-labelledby="cat-emp-title" class="flex flex-col gap-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="max-w-3xl min-w-0">
                <h2
                    id="cat-emp-title"
                    class="text-lg font-semibold tracking-tight text-foreground"
                >
                    Categorías de colaboradores
                </h2>
                <p class="mt-1 text-sm leading-relaxed text-muted-foreground">
                    Cada persona se evalúa con el esquema de su puesto; si su
                    puesto no tiene uno, con el General. Los niveles se revisan
                    en orden y se queda con el primero que cumple todas sus
                    condiciones.
                </p>
            </div>
            <Button
                v-if="canEdit"
                type="button"
                class="w-full sm:w-auto"
                @click="emit('create')"
            >
                <Plus aria-hidden="true" /> Nuevo esquema por puesto
            </Button>
        </div>

        <p
            class="flex items-start gap-2 rounded-lg border border-info-border bg-info-soft px-3 py-2.5 text-xs leading-relaxed text-foreground"
        >
            <Info class="mt-px size-4 shrink-0 text-info" aria-hidden="true" />
            <span
                >Ejemplo: un gerente de sucursal casi no tiene cartera propia,
                así que se evalúa con los resultados de su sucursal. «Gerente de
                sucursal: Oro si el EBITDA de su sucursal ≥ $300,000 y la mora
                de su sucursal ≤ 8%».</span
            >
        </p>

        <div
            v-if="schemes.length"
            class="grid grid-cols-1 gap-3 lg:grid-cols-2 2xl:grid-cols-3"
        >
            <EmployeeSchemeCard
                v-for="scheme in schemes"
                :key="scheme.id"
                :scheme="scheme"
                :metrics="metrics"
                :positions="positions"
                :can-edit="canEdit"
                :can-preview="canPreview"
                @edit="emit('edit', $event)"
                @remove="emit('remove', $event)"
                @preview="emit('preview', $event)"
            />
        </div>
        <div
            v-else
            class="flex flex-col items-center rounded-xl border border-dashed border-border px-6 py-12 text-center"
        >
            <p class="text-base font-semibold text-foreground">
                Todavía no hay esquemas de colaboradores
            </p>
            <p class="mt-1 max-w-md text-sm text-muted-foreground">
                Mientras no exista uno, cada colaborador conserva la categoría
                que sale de su EBITDA.
            </p>
        </div>
    </section>
</template>
