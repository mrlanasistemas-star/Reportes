<script setup lang="ts">
/**
 * RolePermissionTable — permisos de un rol, solo consulta, módulo por módulo.
 *
 * Cada módulo con acceso es una fila: ícono del módulo (el del menú), nombre,
 * interruptor encendido (solo lectura) y sus acciones como chips agrupadas
 * por tipo (Consultar, Crear, Editar…): ✓ verde = permitida, ✗ gris = no.
 * Los módulos sin acceso van juntos al final, colapsados («5 módulos sin
 * acceso»). Las aclaraciones por módulo (MODULE_NOTES) van en un «?».
 *
 * Se usa en RoleDetailPanel. El modo editable es RolePermissionMatrix
 * (paso 3 del asistente).
 *
 * Props:
 * - modules: módulos con acceso del rol.
 * - actions: acciones concedidas por módulo.
 * - moduleCatalog / actionCatalog: catálogos del backend.
 */
import { Check, ChevronRight, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import HelpTip from './HelpTip.vue';
import {
    MATRIX_COLUMNS,
    MODULE_NOTES,
    actionsIn,
    moduleIcon,
    plural,
} from './roles';
import type { ActionColumn, ActionOption, ModuleOption } from './roles';

const props = defineProps<{
    modules: string[];
    actions: Record<string, string[]>;
    moduleCatalog: ModuleOption[];
    actionCatalog: ActionOption[];
}>();

/** Columnas de acción (todas menos «Ver», que es el acceso al módulo). */
const ACTION_COLUMNS = MATRIX_COLUMNS.filter((c) => c.key !== 'ver') as {
    key: ActionColumn;
    label: string;
}[];

/** Una fila por módulo: grupos de acciones no vacíos con su estado. */
const rows = computed(() =>
    props.moduleCatalog.map((m) => {
        const enabled = props.modules.includes(m.key);
        const groups = ACTION_COLUMNS.map((c) => ({
            ...c,
            items: actionsIn(props.actionCatalog, m.key, c.key).map((a) => ({
                ...a,
                granted:
                    enabled &&
                    (props.actions[m.key]?.includes(a.action) ?? false),
            })),
        })).filter((g) => g.items.length > 0);
        const all = groups.flatMap((g) => g.items);

        return {
            module: m,
            icon: moduleIcon(m.key),
            enabled,
            groups,
            total: all.length,
            granted: all.filter((a) => a.granted).length,
            note: MODULE_NOTES[m.key] ?? null,
        };
    }),
);

const enabledRows = computed(() => rows.value.filter((r) => r.enabled));
const disabledRows = computed(() => rows.value.filter((r) => !r.enabled));

/** Sección «sin acceso» desplegada. */
const showDisabled = ref(false);
</script>

<template>
    <div>
        <ul v-if="enabledRows.length" class="divide-y divide-border">
            <li
                v-for="row in enabledRows"
                :key="row.module.key"
                class="grid gap-x-6 gap-y-2.5 px-4 py-3.5 sm:px-5 md:grid-cols-[16rem_minmax(0,1fr)]"
            >
                <!-- Módulo: ícono, nombre, conteo e interruptor (solo lectura) -->
                <div class="flex min-w-0 items-center gap-3 md:self-start">
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-md bg-selected text-primary"
                        aria-hidden="true"
                    >
                        <component :is="row.icon" class="size-4" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium text-foreground">
                            {{ row.module.label }}
                            <span
                                v-if="row.note"
                                class="inline-flex align-middle"
                            >
                                <HelpTip
                                    :text="row.note"
                                    :label="`Aclaración sobre ${row.module.label}`"
                                />
                            </span>
                        </span>
                        <span
                            class="block text-xs text-muted-foreground tabular-nums"
                        >
                            {{
                                row.total
                                    ? `${row.granted} de ${row.total}`
                                    : 'Solo consulta'
                            }}
                        </span>
                    </span>
                    <span
                        class="relative inline-flex h-[18px] w-8 shrink-0 items-center rounded-full bg-primary"
                        role="img"
                        aria-label="Con acceso"
                        title="Con acceso · se cambia en «Editar»"
                    >
                        <span
                            class="absolute right-0.5 size-3.5 rounded-full bg-card shadow-soft-xs"
                        />
                    </span>
                </div>

                <!-- Acciones como chips, agrupadas por tipo -->
                <div
                    v-if="row.groups.length"
                    class="space-y-1.5 sm:pl-11 md:pl-0"
                >
                    <div
                        v-for="g in row.groups"
                        :key="g.key"
                        class="flex items-start gap-2"
                        role="group"
                        :aria-label="g.label"
                    >
                        <span
                            class="w-16 shrink-0 pt-1 text-xs text-muted-foreground"
                            >{{ g.label }}</span
                        >
                        <span class="flex flex-wrap gap-1.5">
                            <span
                                v-for="a in g.items"
                                :key="a.action"
                                class="inline-flex min-h-6 items-center gap-1 rounded-sm border px-1.5 py-0.5 text-xs leading-4"
                                :class="
                                    a.granted
                                        ? 'border-success-border bg-success-soft text-foreground'
                                        : 'border-border text-muted-foreground'
                                "
                                :title="a.description"
                            >
                                <Check
                                    v-if="a.granted"
                                    class="size-3 text-success"
                                    aria-hidden="true"
                                />
                                <X
                                    v-else
                                    class="size-3 opacity-70"
                                    aria-hidden="true"
                                />
                                {{ a.label
                                }}<span class="sr-only">{{
                                    a.granted
                                        ? ' (permitida)'
                                        : ' (no permitida)'
                                }}</span>
                            </span>
                        </span>
                    </div>
                </div>
            </li>
        </ul>
        <p v-else class="px-5 py-6 text-sm text-muted-foreground">
            Este rol no abre ningún módulo.
        </p>

        <!-- Módulos sin acceso: juntos y colapsados -->
        <div v-if="disabledRows.length" class="border-t border-border">
            <button
                type="button"
                class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm text-muted-foreground transition-colors duration-150 hover:bg-hover hover:text-foreground sm:px-5"
                :aria-expanded="showDisabled"
                aria-controls="modulos-sin-acceso"
                @click="showDisabled = !showDisabled"
            >
                <ChevronRight
                    class="size-4 shrink-0 transition-transform duration-200 ease-(--ease-out)"
                    :class="showDisabled ? 'rotate-90' : ''"
                    aria-hidden="true"
                />
                <span class="font-medium">{{
                    plural(
                        disabledRows.length,
                        'módulo sin acceso',
                        'módulos sin acceso',
                    )
                }}</span>
                <span
                    class="ml-auto flex items-center gap-1.5 opacity-60"
                    aria-hidden="true"
                >
                    <component
                        :is="row.icon"
                        v-for="row in disabledRows"
                        :key="row.module.key"
                        class="size-3.5"
                    />
                </span>
            </button>
            <Transition
                enter-active-class="transition duration-(--duration-base) ease-(--ease-out)"
                enter-from-class="opacity-0 -translate-y-1"
                leave-active-class="transition duration-100 ease-out"
                leave-to-class="opacity-0"
            >
                <ul
                    v-if="showDisabled"
                    id="modulos-sin-acceso"
                    class="grid gap-x-6 px-4 pb-3 sm:grid-cols-2 sm:px-5 xl:grid-cols-3"
                >
                    <li
                        v-for="row in disabledRows"
                        :key="row.module.key"
                        class="flex items-center gap-3 py-2"
                    >
                        <span
                            class="flex size-7 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
                            aria-hidden="true"
                        >
                            <component :is="row.icon" class="size-3.5" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span
                                class="flex items-center gap-1 text-sm text-muted-foreground"
                            >
                                <span class="truncate">{{
                                    row.module.label
                                }}</span>
                                <HelpTip
                                    v-if="row.note"
                                    :text="row.note"
                                    :label="`Aclaración sobre ${row.module.label}`"
                                />
                            </span>
                            <span
                                v-if="row.total"
                                class="block text-xs text-muted-foreground/80 tabular-nums"
                                >{{
                                    plural(row.total, 'acción', 'acciones')
                                }}</span
                            >
                        </span>
                        <span
                            class="relative inline-flex h-[18px] w-8 shrink-0 items-center rounded-full bg-input"
                            role="img"
                            aria-label="Sin acceso"
                            title="Sin acceso · no aparece en su menú"
                        >
                            <span
                                class="absolute left-0.5 size-3.5 rounded-full bg-card shadow-soft-xs"
                            />
                        </span>
                    </li>
                </ul>
            </Transition>
        </div>
    </div>
</template>
