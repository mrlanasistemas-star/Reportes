<script setup lang="ts">
/**
 * RolePermissionMatrix — permisos editables de un rol, módulo por módulo.
 *
 * Se usa en el paso 3 de RoleWizardDialog. La consulta (solo lectura) vive en
 * RolePermissionTable.
 *
 * Cada módulo es un bloque con su nombre, cuántas acciones tiene marcadas y
 * los atajos «Todas» / «Ninguna»; debajo, sus acciones agrupadas por tipo
 * (Consultar, Crear, Editar, Eliminar, Exportar, Autorizar). Cada acción es
 * una fila marcable con su explicación, sus dependencias («Incluye también…»)
 * y, si no se puede marcar, el motivo.
 *
 * Props:
 * - modules: módulos con acceso del rol.
 * - actions: acciones concedidas por módulo.
 * - moduleCatalog / actionCatalog: catálogos de módulos y acciones del backend.
 * - rows: limita los bloques a estos módulos (omitido = todos).
 * - grantable: lo que el usuario actual puede conceder (null = sin límite).
 *
 * Emits:
 * - toggle(module, action): el usuario marcó o desmarcó una acción.
 * - setAll(module, on): marcar todas (true) o ninguna (false) en el módulo.
 */
import { Info, Lock } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    MATRIX_COLUMNS,
    MODULE_NOTES,
    actionLabel,
    actionsIn,
    dependentsOf,
    requiredBy,
} from './roles';
import type {
    ActionColumn,
    ActionOption,
    Grantable,
    ModuleOption,
} from './roles';

const props = defineProps<{
    modules: string[];
    actions: Record<string, string[]>;
    moduleCatalog: ModuleOption[];
    actionCatalog: ActionOption[];
    /** Solo estos módulos (p. ej. los elegidos en el paso 2). Omitido = todos. */
    rows?: string[];
    grantable?: Grantable | null;
}>();
const emit = defineEmits<{
    toggle: [module: string, action: string];
    setAll: [module: string, on: boolean];
}>();

/** Indica si el rol tiene concedida la acción en el módulo. */
function has(module: string, action: string): boolean {
    return props.actions[module]?.includes(action) ?? false;
}

/** Se puede marcar si no hay límite, si el actor la tiene o si el rol ya la tiene. */
function canGrant(module: string, action: string): boolean {
    return (
        !props.grantable ||
        (props.grantable.actions[module]?.includes(action) ?? false) ||
        has(module, action)
    );
}

/** Columnas de acciones (todas menos "Ver"). */
const ACTION_COLUMNS = MATRIX_COLUMNS.filter((c) => c.key !== 'ver') as {
    key: ActionColumn;
    label: string;
}[];

/** Un bloque por módulo con sus acciones agrupadas (solo grupos no vacíos). */
const blocks = computed(() => {
    const list = props.rows
        ? props.moduleCatalog.filter((m) => props.rows!.includes(m.key))
        : props.moduleCatalog;

    return list.map((m) => {
        const enabled = props.modules.includes(m.key);
        const groups = ACTION_COLUMNS.map((c) => ({
            ...c,
            items: actionsIn(props.actionCatalog, m.key, c.key),
        })).filter((g) => g.items.length > 0);
        const total = groups.reduce((n, g) => n + g.items.length, 0);
        const granted = groups.reduce(
            (n, g) => n + g.items.filter((a) => has(m.key, a.action)).length,
            0,
        );

        return { module: m, enabled, groups, total, granted };
    });
});

/** "Incluye también …" / "Necesaria para …" (ActionPermissionService::REQUIRES). */
function dependencyText(module: string, action: string): string | null {
    const quote = (list: string[]) =>
        list
            .map((a) => `«${actionLabel(props.actionCatalog, module, a)}»`)
            .join(', ');
    const req = requiredBy(props.actionCatalog, module, action);
    const deps = dependentsOf(props.actionCatalog, module, action);
    const parts: string[] = [];

    if (req.length) {
        parts.push(`Incluye también ${quote(req)} (se marca sola).`);
    }

    if (deps.length) {
        parts.push(
            `Necesaria para ${quote(deps)}: si la quitas, se quitan también.`,
        );
    }

    return parts.length ? parts.join(' ') : null;
}

/** Motivo por el que una acción no se puede marcar (null si sí se puede). */
function disabledReason(
    module: string,
    action: string,
    enabled: boolean,
): string | null {
    if (!enabled) {
        return 'Primero da acceso a este módulo.';
    }

    if (!canGrant(module, action)) {
        return 'Tu propio rol no tiene esta acción; no puedes otorgarla.';
    }

    return null;
}
</script>

<template>
    <div class="divide-y divide-border rounded-xl border border-border">
        <section
            v-for="block in blocks"
            :key="block.module.key"
            :aria-labelledby="`perm-${block.module.key}`"
        >
            <!-- Encabezado del módulo -->
            <header
                class="flex items-start justify-between gap-3 bg-muted/50 px-4 py-2.5"
            >
                <div class="min-w-0">
                    <h3
                        :id="`perm-${block.module.key}`"
                        class="text-sm font-medium text-foreground"
                    >
                        {{ block.module.label }}
                    </h3>
                    <p
                        v-if="block.total > 0"
                        class="text-xs text-muted-foreground tabular-nums"
                    >
                        {{ block.granted }} de {{ block.total }} acciones
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        Solo consulta: sin acciones adicionales.
                    </p>
                </div>
                <div
                    v-if="block.total > 0"
                    class="flex shrink-0 items-center gap-1"
                >
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="h-7 px-2 text-xs"
                        :disabled="block.granted === block.total"
                        @click="emit('setAll', block.module.key, true)"
                    >
                        Todas
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="h-7 px-2 text-xs text-muted-foreground"
                        :disabled="block.granted === 0"
                        @click="emit('setAll', block.module.key, false)"
                    >
                        Ninguna
                    </Button>
                </div>
            </header>

            <p
                v-if="MODULE_NOTES[block.module.key]"
                class="flex items-start gap-2 border-t border-border bg-info-soft px-4 py-2 text-xs leading-relaxed text-foreground"
            >
                <Info
                    class="mt-0.5 size-3.5 shrink-0 text-info"
                    aria-hidden="true"
                />
                <span>{{ MODULE_NOTES[block.module.key] }}</span>
            </p>

            <!-- Acciones agrupadas por tipo -->
            <div
                v-for="group in block.groups"
                :key="group.key"
                class="border-t border-border px-2 py-2"
            >
                <p class="px-2 pb-1 text-xs text-muted-foreground">
                    {{ group.label }}
                </p>
                <ul>
                    <li v-for="a in group.items" :key="a.action">
                        <label
                            class="flex items-start gap-3 rounded-md px-2 py-2 transition-colors duration-150"
                            :class="
                                disabledReason(
                                    block.module.key,
                                    a.action,
                                    block.enabled,
                                )
                                    ? 'cursor-not-allowed opacity-60'
                                    : has(block.module.key, a.action)
                                      ? 'cursor-pointer bg-selected'
                                      : 'cursor-pointer hover:bg-hover'
                            "
                        >
                            <Checkbox
                                class="mt-0.5"
                                :model-value="has(block.module.key, a.action)"
                                :disabled="
                                    !!disabledReason(
                                        block.module.key,
                                        a.action,
                                        block.enabled,
                                    )
                                "
                                @update:model-value="
                                    emit('toggle', block.module.key, a.action)
                                "
                            />
                            <span class="min-w-0">
                                <span
                                    class="block text-sm font-medium text-foreground"
                                    >{{ a.label }}</span
                                >
                                <span
                                    v-if="a.description"
                                    class="block text-xs leading-relaxed text-muted-foreground"
                                    >{{ a.description }}</span
                                >
                                <span
                                    v-if="
                                        dependencyText(
                                            block.module.key,
                                            a.action,
                                        )
                                    "
                                    class="mt-0.5 block text-xs leading-relaxed text-info"
                                    >{{
                                        dependencyText(
                                            block.module.key,
                                            a.action,
                                        )
                                    }}</span
                                >
                                <span
                                    v-if="
                                        disabledReason(
                                            block.module.key,
                                            a.action,
                                            block.enabled,
                                        )
                                    "
                                    class="mt-0.5 flex items-center gap-1 text-xs text-warning"
                                >
                                    <Lock class="size-3" aria-hidden="true" />
                                    {{
                                        disabledReason(
                                            block.module.key,
                                            a.action,
                                            block.enabled,
                                        )
                                    }}
                                </span>
                            </span>
                        </label>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
