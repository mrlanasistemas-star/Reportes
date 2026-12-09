<script setup lang="ts">
/**
 * EmployeeSchemeCard — un esquema de categorías de colaboradores tal como
 * está guardado: a quién aplica y sus niveles en orden, cada uno con lo que
 * pide. Acciones: ver el reparto de la gente, editar y eliminar (el «General»
 * no se elimina).
 */
import { Pencil, Trash2, Users } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import type {
    CategoryMetric,
    CategoryPosition,
    EmployeeScheme,
} from '@/types/categorias';
import {
    describeConditions,
    normalizePosition,
    shortDate,
    softColor,
} from './categorias';

const props = defineProps<{
    scheme: EmployeeScheme;
    metrics: CategoryMetric[];
    positions: CategoryPosition[];
    canEdit: boolean;
    canPreview: boolean;
}>();
const emit = defineEmits<{
    edit: [scheme: EmployeeScheme];
    remove: [scheme: EmployeeScheme];
    preview: [scheme: EmployeeScheme];
}>();

/** Personas activas en los puestos del esquema (null en el General: son «los demás»). */
const people = computed(() => {
    if (props.scheme.is_default) {
        return null;
    }

    const keys = new Set(props.scheme.positions.map(normalizePosition));

    return props.positions
        .filter((p) => keys.has(p.key))
        .reduce((n, p) => n + p.count, 0);
});

const updated = computed(() => shortDate(props.scheme.updated_at));

const levels = computed(() => {
    const last = props.scheme.levels.length - 1;

    return props.scheme.levels.map((level, i) => ({
        ...level,
        rule:
            i === last || !level.conditions?.length
                ? null
                : describeConditions(level.conditions, props.metrics),
    }));
});
</script>

<template>
    <article
        :class="[
            'flex flex-col rounded-xl border border-border bg-card p-4 transition-shadow duration-200 hover:shadow-soft-md sm:p-5',
            scheme.is_active ? '' : 'opacity-75',
        ]"
    >
        <header class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <h3
                        class="min-w-0 truncate text-base font-semibold text-foreground"
                    >
                        {{ scheme.name }}
                    </h3>
                    <span
                        v-if="scheme.is_default"
                        class="rounded-md bg-primary/10 px-1.5 py-0.5 text-[11px] font-semibold text-primary"
                        >Para todos los demás</span
                    >
                    <span
                        v-if="!scheme.is_active"
                        class="rounded-md bg-muted px-1.5 py-0.5 text-[11px] font-semibold text-muted-foreground"
                        >Apagado</span
                    >
                </div>
                <p
                    v-if="scheme.description"
                    class="mt-1 text-sm text-muted-foreground"
                >
                    {{ scheme.description }}
                </p>
            </div>
        </header>

        <!-- A quién aplica -->
        <div class="mt-3">
            <p
                v-if="scheme.is_default"
                class="text-xs leading-relaxed text-muted-foreground"
            >
                Aplica a los colaboradores cuyo puesto no tiene un esquema
                propio.
            </p>
            <template v-else>
                <div class="flex flex-wrap items-center gap-1.5">
                    <span
                        v-for="p in scheme.positions"
                        :key="p"
                        class="max-w-full truncate rounded-md border border-border px-2 py-0.5 text-xs font-medium text-foreground"
                        >{{ p }}</span
                    >
                </div>
                <p class="mt-1.5 text-xs text-muted-foreground">
                    {{ people }}
                    {{ people === 1 ? 'persona activa' : 'personas activas' }}
                    en
                    {{
                        scheme.positions.length === 1
                            ? 'este puesto'
                            : 'estos puestos'
                    }}<template v-if="!scheme.is_active"
                        >. Mientras esté apagado se evalúan con el esquema
                        General</template
                    >.
                </p>
            </template>
        </div>

        <!-- Niveles en orden -->
        <ol class="mt-4 flex flex-1 flex-col gap-2">
            <li
                v-for="(level, i) in levels"
                :key="level.key"
                class="flex items-start gap-2.5"
            >
                <span
                    class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold text-foreground tabular-nums"
                    :style="{ backgroundColor: softColor(level.color, 24) }"
                    aria-hidden="true"
                    >{{ i + 1 }}</span
                >
                <div class="min-w-0 flex-1">
                    <p
                        class="flex items-center gap-1.5 text-sm font-semibold text-foreground"
                    >
                        <span
                            class="size-2 shrink-0 rounded-full"
                            :style="{ backgroundColor: level.color }"
                            aria-hidden="true"
                        />
                        <span class="truncate">{{ level.label }}</span>
                    </p>
                    <p
                        class="mt-0.5 text-xs leading-relaxed text-muted-foreground"
                    >
                        {{
                            level.rule ??
                            'El resto: quien no alcanza los niveles anteriores.'
                        }}
                    </p>
                </div>
            </li>
        </ol>

        <footer
            class="mt-4 flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3"
        >
            <p class="text-xs text-muted-foreground">
                <template v-if="updated">Actualizado el {{ updated }}</template>
            </p>
            <div class="flex flex-wrap items-center gap-1.5">
                <Button
                    v-if="canPreview"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="emit('preview', scheme)"
                >
                    <Users aria-hidden="true" /> Ver reparto
                </Button>
                <template v-if="canEdit">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="emit('edit', scheme)"
                    >
                        <Pencil aria-hidden="true" /> Editar
                    </Button>
                    <Button
                        v-if="!scheme.is_default"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="text-danger hover:bg-danger-soft hover:text-danger"
                        :aria-label="`Eliminar ${scheme.name}`"
                        @click="emit('remove', scheme)"
                    >
                        <Trash2 aria-hidden="true" /> Eliminar
                    </Button>
                </template>
            </div>
        </footer>
    </article>
</template>
