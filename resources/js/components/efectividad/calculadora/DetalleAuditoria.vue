<script setup lang="ts">
/**
 * DetalleAuditoria — panel desplegable "Notas metodológicas e incidencias" con
 * dos pestañas: las notas del cálculo y la tabla de incidencias de auditoría.
 *
 * Se usa en ResultadoEfectividad. Las incidencias se pueden filtrar por código
 * (botones con su conteo) y la tabla muestra como máximo LIMITE filas.
 *
 * Props:
 * - notas: notas metodológicas generadas por el cálculo.
 * - incidencias: incidencias de auditoría (contrato, fecha, importe, descripción).
 */
import { BookOpen, ChevronDown, FileWarning } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import type { Incidencia } from './types';
import { fmtMoney } from './types';

const props = defineProps<{ notas: string[]; incidencias: Incidencia[] }>();

/** Máximo de incidencias que se pintan en la tabla (evita tablas enormes). */
const LIMITE = 500;

/** Pestaña activa; inicia en Incidencias solo si no hay notas y sí hay incidencias. */
const pestana = ref<'notas' | 'incidencias'>(
    props.notas.length || !props.incidencias.length ? 'notas' : 'incidencias',
);
/** Código de incidencia seleccionado como filtro (null = todas). */
const codigo = ref<string | null>(null);

/** Definición de las pestañas con su texto, conteo e icono. */
const pestanas = computed(() => [
    {
        id: 'notas' as const,
        texto: 'Notas',
        n: props.notas.length,
        icono: BookOpen,
    },
    {
        id: 'incidencias' as const,
        texto: 'Incidencias',
        n: props.incidencias.length,
        icono: FileWarning,
    },
]);

/** Pares [código, cantidad] de incidencias, ordenados de mayor a menor. */
const porCodigo = computed(() => {
    const m = new Map<string, number>();
    props.incidencias.forEach((i) =>
        m.set(i.codigo, (m.get(i.codigo) ?? 0) + 1),
    );

    return [...m.entries()].sort((a, b) => b[1] - a[1]);
});

/** Incidencias que pasan el filtro de código. */
const visibles = computed(() =>
    codigo.value
        ? props.incidencias.filter((i) => i.codigo === codigo.value)
        : props.incidencias,
);

/** Formatea un conteo con separadores es-MX. */
const fmtN = (v: number) => v.toLocaleString('es-MX');

/** Activa el filtro por un código o lo quita si ya estaba activo. */
function alternarCodigo(c: string) {
    codigo.value = codigo.value === c ? null : c;
}
</script>

<template>
    <details class="group app-section overflow-hidden">
        <!-- Encabezado clicable con el total de notas e incidencias -->
        <summary
            class="flex cursor-pointer list-none items-center justify-between gap-3 px-5 py-3.5 transition-colors duration-150 hover:bg-hover focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset [&::-webkit-details-marker]:hidden"
        >
            <span class="min-w-0">
                <span class="app-section-title block"
                    >Notas metodológicas e incidencias</span
                >
                <span class="block text-xs text-muted-foreground tabular-nums">
                    {{ fmtN(notas.length) }}
                    {{ notas.length === 1 ? 'nota' : 'notas' }} ·
                    {{ fmtN(incidencias.length) }}
                    {{
                        incidencias.length === 1 ? 'incidencia' : 'incidencias'
                    }}
                    de auditoría
                </span>
            </span>
            <ChevronDown
                class="size-4 shrink-0 text-muted-foreground transition-transform duration-200 group-open:rotate-180"
                aria-hidden="true"
            />
        </summary>

        <!-- Contenido: selector de pestañas y panel activo -->
        <div class="space-y-4 border-t border-border p-5 text-sm">
            <div
                class="inline-flex rounded-md bg-muted p-0.5"
                role="tablist"
                aria-label="Detalle del cálculo"
            >
                <button
                    v-for="t in pestanas"
                    :key="t.id"
                    type="button"
                    role="tab"
                    :aria-selected="pestana === t.id"
                    class="inline-flex h-8 items-center gap-1.5 rounded-sm px-3 text-[13px] font-medium transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="
                        pestana === t.id
                            ? 'bg-card text-foreground shadow-soft-xs'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="pestana = t.id"
                >
                    <component
                        :is="t.icono"
                        class="size-4"
                        aria-hidden="true"
                    />
                    {{ t.texto }}
                    <span class="text-xs text-muted-foreground tabular-nums">{{
                        fmtN(t.n)
                    }}</span>
                </button>
            </div>

            <!-- Pestaña Notas (la pestaña Incidencias es el v-else siguiente) -->
            <div v-if="pestana === 'notas'" role="tabpanel">
                <ul
                    v-if="notas.length"
                    class="list-disc space-y-1.5 pl-5 leading-relaxed text-muted-foreground marker:text-border"
                >
                    <li v-for="(n, idx) in notas" :key="`${idx}-${n}`">
                        {{ n }}
                    </li>
                </ul>
                <p v-else class="text-muted-foreground">
                    Este cálculo no generó notas.
                </p>
            </div>

            <div v-else role="tabpanel" class="space-y-3">
                <p v-if="!incidencias.length" class="text-muted-foreground">
                    No se registraron incidencias de auditoría.
                </p>
                <template v-else>
                    <!-- Botones para filtrar por código de incidencia -->
                    <div
                        class="flex flex-wrap gap-1.5"
                        role="group"
                        aria-label="Filtrar por código"
                    >
                        <Button
                            v-for="[c, total] in porCodigo"
                            :key="c"
                            :variant="codigo === c ? 'soft' : 'outline'"
                            size="sm"
                            class="h-7 px-2 text-xs"
                            :aria-pressed="codigo === c"
                            @click="alternarCodigo(c)"
                        >
                            <span class="font-mono">{{ c }}</span>
                            <span class="text-muted-foreground tabular-nums">{{
                                fmtN(total)
                            }}</span>
                        </Button>
                        <Button
                            v-if="codigo"
                            variant="ghost"
                            size="sm"
                            class="h-7 px-2 text-xs"
                            @click="codigo = null"
                        >
                            Ver todas
                        </Button>
                    </div>
                    <!-- Tabla de incidencias (limitada a LIMITE filas) -->
                    <div
                        class="-mx-5 max-h-96 overflow-auto border-y border-border"
                    >
                        <table class="app-table text-xs">
                            <thead>
                                <tr>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-10 h-9 bg-muted"
                                    >
                                        Código
                                    </th>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-10 h-9 bg-muted"
                                    >
                                        Contrato
                                    </th>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-10 h-9 bg-muted"
                                    >
                                        Fecha
                                    </th>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-10 h-9 bg-muted text-right"
                                    >
                                        Importe
                                    </th>
                                    <th
                                        scope="col"
                                        class="sticky top-0 z-10 h-9 bg-muted"
                                    >
                                        Descripción
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="(i, idx) in visibles.slice(
                                        0,
                                        LIMITE,
                                    )"
                                    :key="`${i.id}-${idx}`"
                                >
                                    <td class="h-9 py-1.5 font-mono">
                                        {{ i.codigo }}
                                    </td>
                                    <td class="h-9 py-1.5">
                                        {{ i.contrato ?? '—' }}
                                    </td>
                                    <td class="h-9 py-1.5 whitespace-nowrap">
                                        {{ i.fecha ?? '—' }}
                                    </td>
                                    <td
                                        class="h-9 py-1.5 text-right whitespace-nowrap"
                                    >
                                        {{
                                            i.importe !== null
                                                ? fmtMoney(i.importe)
                                                : '—'
                                        }}
                                    </td>
                                    <td class="h-9 min-w-[16rem] py-1.5">
                                        {{ i.descripcion }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p
                        v-if="visibles.length > LIMITE"
                        class="text-xs text-muted-foreground"
                    >
                        Se muestran las primeras {{ fmtN(LIMITE) }} de
                        {{ fmtN(visibles.length) }}.
                    </p>
                </template>
            </div>
        </div>
    </details>
</template>
