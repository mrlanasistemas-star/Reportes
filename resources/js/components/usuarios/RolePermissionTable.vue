<script setup lang="ts">
/**
 * RolePermissionTable — matriz de permisos de un rol, solo consulta.
 *
 * Filas = módulos del catálogo; columnas = Acceso y los tipos de acción
 * (Consultar, Crear, Editar, Eliminar, Exportar, Autorizar). Cada celda lista
 * las acciones de ese tipo con ✓ (permitida) o — (no permitida); una celda
 * vacía significa que el módulo no tiene acciones de ese tipo. Solo se
 * muestran columnas que existen en el catálogo. Los módulos sin acceso se
 * atenúan. Las aclaraciones por módulo (MODULE_NOTES) van como notas al pie.
 *
 * En pantallas angostas (< lg) la misma información se muestra como una lista
 * por módulo (sin scroll horizontal).
 *
 * Se usa en pages/roles/Index. El modo editable sigue en RolePermissionMatrix
 * (paso 3 del asistente).
 *
 * Props:
 * - modules: módulos con acceso del rol.
 * - actions: acciones concedidas por módulo.
 * - moduleCatalog / actionCatalog: catálogos del backend.
 */
import { Check, Info, Minus } from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { MATRIX_COLUMNS, MODULE_NOTES, actionsIn } from './roles';
import type { ActionColumn, ActionOption, ModuleOption } from './roles';

const props = defineProps<{
    modules: string[];
    actions: Record<string, string[]>;
    moduleCatalog: ModuleOption[];
    actionCatalog: ActionOption[];
}>();

/** Columnas de acción que existen en el catálogo (en el orden de la matriz). */
const columns = computed(
    () =>
        MATRIX_COLUMNS.filter(
            (c) =>
                c.key !== 'ver' &&
                props.actionCatalog.some((a) => a.column === c.key),
        ) as { key: ActionColumn; label: string }[],
);

/** Indica si el rol tiene concedida la acción en el módulo. */
function has(module: string, action: string): boolean {
    return props.actions[module]?.includes(action) ?? false;
}

/** Una fila por módulo con sus celdas por columna y el conteo de acciones. */
const rows = computed(() =>
    props.moduleCatalog.map((m) => {
        const enabled = props.modules.includes(m.key);
        const cells = columns.value.map((c) =>
            actionsIn(props.actionCatalog, m.key, c.key).map((a) => ({
                ...a,
                granted: enabled && has(m.key, a.action),
            })),
        );
        const all = cells.flat();

        return {
            module: m,
            enabled,
            cells,
            total: all.length,
            granted: all.filter((a) => a.granted).length,
            note: MODULE_NOTES[m.key] ?? null,
        };
    }),
);

/** Notas al pie numeradas (solo de módulos con nota). */
const notes = computed(() =>
    rows.value
        .filter((r) => r.note)
        .map((r, i) => ({
            n: i + 1,
            key: r.module.key,
            label: r.module.label,
            text: r.note as string,
        })),
);

/** Número de nota de un módulo (0 si no tiene). */
function noteNumber(key: string): number {
    return notes.value.find((n) => n.key === key)?.n ?? 0;
}
</script>

<template>
    <div>
        <!-- Escritorio: matriz módulo × tipo de acción -->
        <div class="app-table-content hidden lg:block">
            <table class="app-table">
                <thead>
                    <tr>
                        <th
                            scope="col"
                            class="sticky left-0 z-10 min-w-52 bg-[color-mix(in_oklab,var(--muted)_50%,var(--card))]"
                        >
                            Módulo
                        </th>
                        <th
                            v-for="c in columns"
                            :key="c.key"
                            scope="col"
                            class="min-w-32"
                        >
                            {{ c.label }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.module.key">
                        <th
                            scope="row"
                            class="sticky left-0 z-10 border-b bg-card px-4 py-2.5 text-left align-top font-normal"
                        >
                            <p
                                class="text-sm font-medium"
                                :class="
                                    row.enabled
                                        ? 'text-foreground'
                                        : 'text-muted-foreground'
                                "
                            >
                                {{ row.module.label }}
                                <sup
                                    v-if="noteNumber(row.module.key)"
                                    class="text-xs text-info"
                                    :aria-label="`Ver nota ${noteNumber(row.module.key)}`"
                                    >{{ noteNumber(row.module.key) }}</sup
                                >
                            </p>
                            <p v-if="!row.enabled" class="mt-1">
                                <Badge variant="muted">Sin acceso</Badge>
                            </p>
                            <p
                                v-else-if="row.total > 0"
                                class="text-xs text-muted-foreground tabular-nums"
                            >
                                {{ row.granted }} de {{ row.total }} acciones
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                Solo consulta
                            </p>
                        </th>
                        <td
                            v-if="!row.enabled"
                            :colspan="columns.length"
                            class="align-top text-xs text-muted-foreground"
                        >
                            Sin acceso al módulo: no aparece en su menú
                            <template v-if="row.total > 0">
                                y sus {{ row.total }} acciones no
                                aplican</template
                            >.
                        </td>
                        <td
                            v-for="(cell, ci) in row.enabled ? row.cells : []"
                            :key="columns[ci].key"
                            class="align-top"
                        >
                            <ul v-if="cell.length" class="space-y-1">
                                <li
                                    v-for="a in cell"
                                    :key="a.action"
                                    class="flex items-start gap-1.5 text-xs leading-5"
                                    :class="
                                        a.granted
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    :title="a.description"
                                >
                                    <Check
                                        v-if="a.granted"
                                        class="mt-[3px] size-3.5 shrink-0 text-success"
                                        aria-hidden="true"
                                    />
                                    <Minus
                                        v-else
                                        class="mt-[3px] size-3.5 shrink-0 opacity-60"
                                        aria-hidden="true"
                                    />
                                    <span
                                        >{{ a.label
                                        }}<span class="sr-only">{{
                                            a.granted
                                                ? ' (permitido)'
                                                : ' (no permitido)'
                                        }}</span></span
                                    >
                                </li>
                            </ul>
                            <span
                                v-else
                                class="text-xs text-muted-foreground/60"
                                aria-label="No aplica"
                                >·</span
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Móvil y tableta: lista por módulo -->
        <ul class="divide-y divide-border lg:hidden">
            <li
                v-for="row in rows"
                :key="row.module.key"
                class="px-4 py-3 sm:px-5"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p
                            class="text-sm font-medium"
                            :class="
                                row.enabled
                                    ? 'text-foreground'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{ row.module.label }}
                            <sup
                                v-if="noteNumber(row.module.key)"
                                class="text-xs text-info"
                                >{{ noteNumber(row.module.key) }}</sup
                            >
                        </p>
                        <p
                            v-if="row.enabled && row.total > 0"
                            class="text-xs text-muted-foreground tabular-nums"
                        >
                            {{ row.granted }} de {{ row.total }} acciones
                        </p>
                    </div>
                    <Badge :variant="row.enabled ? 'success' : 'muted'">
                        {{ row.enabled ? 'Con acceso' : 'Sin acceso' }}
                    </Badge>
                </div>
                <dl
                    v-if="row.enabled && row.total > 0"
                    class="mt-2.5 space-y-2"
                >
                    <template v-for="(cell, ci) in row.cells" :key="ci">
                        <div
                            v-if="cell.length"
                            class="grid grid-cols-[5.5rem_minmax(0,1fr)] gap-2"
                        >
                            <dt class="text-xs text-muted-foreground">
                                {{ columns[ci].label }}
                            </dt>
                            <dd class="flex flex-wrap gap-x-3 gap-y-1">
                                <span
                                    v-for="a in cell"
                                    :key="a.action"
                                    class="inline-flex items-start gap-1 text-xs"
                                    :class="
                                        a.granted
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                >
                                    <Check
                                        v-if="a.granted"
                                        class="mt-px size-3.5 shrink-0 text-success"
                                        aria-hidden="true"
                                    />
                                    <Minus
                                        v-else
                                        class="mt-px size-3.5 shrink-0 opacity-60"
                                        aria-hidden="true"
                                    />
                                    {{ a.label
                                    }}<span class="sr-only">{{
                                        a.granted
                                            ? ' (permitido)'
                                            : ' (no permitido)'
                                    }}</span>
                                </span>
                            </dd>
                        </div>
                    </template>
                </dl>
                <p
                    v-else-if="row.enabled"
                    class="mt-1 text-xs text-muted-foreground"
                >
                    Solo consulta: sin acciones adicionales.
                </p>
            </li>
        </ul>

        <!-- Notas al pie -->
        <div
            v-if="notes.length"
            class="space-y-2 border-t border-border px-4 py-3 sm:px-5"
        >
            <p
                v-for="n in notes"
                :key="n.key"
                class="flex items-start gap-2 text-xs leading-relaxed text-muted-foreground"
            >
                <Info
                    class="mt-0.5 size-3.5 shrink-0 text-info"
                    aria-hidden="true"
                />
                <span
                    ><span class="font-medium text-foreground"
                        >{{ n.n }}. {{ n.label }}:</span
                    >
                    {{ n.text }}</span
                >
            </p>
        </div>
    </div>
</template>
