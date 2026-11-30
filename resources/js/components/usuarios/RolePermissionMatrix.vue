<script setup lang="ts">
/**
 * RolePermissionMatrix — permisos editables de un rol, módulo por módulo.
 *
 * Se usa en el paso 3 de RoleWizardDialog. La consulta (solo lectura) vive en
 * RolePermissionTable.
 *
 * Cada módulo es un bloque con su ícono, nombre, cuántas acciones tiene
 * marcadas y los atajos «Todas» / «Ninguna»; debajo, sus acciones como chips
 * conmutables agrupadas por tipo (Consultar, Crear, Editar…). La explicación
 * de cada acción, sus dependencias («Incluye también…») y, si no se puede
 * marcar, el motivo van en el tooltip del chip. La aclaración del módulo
 * (MODULE_NOTES) va en un «?».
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
import { Check, Lock, Plus } from 'lucide-vue-next';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import HelpTip from './HelpTip.vue';
import {
    MATRIX_COLUMNS,
    MODULE_NOTES,
    actionLabel,
    actionsIn,
    dependentsOf,
    moduleIcon,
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

        return {
            module: m,
            icon: moduleIcon(m.key),
            enabled,
            groups,
            total,
            granted,
        };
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

/** Conmuta la acción si se puede (los chips bloqueados siguen enfocables para leer el motivo). */
function onChip(module: string, action: string, enabled: boolean) {
    if (!disabledReason(module, action, enabled)) {
        emit('toggle', module, action);
    }
}
</script>

<template>
    <TooltipProvider :delay-duration="250">
        <div class="divide-y divide-border rounded-xl border border-border">
            <section
                v-for="block in blocks"
                :key="block.module.key"
                class="px-4 py-3.5"
                :aria-labelledby="`perm-${block.module.key}`"
            >
                <!-- Encabezado del módulo -->
                <header class="flex items-center gap-3">
                    <span
                        class="flex size-8 shrink-0 items-center justify-center rounded-md bg-selected text-primary"
                        aria-hidden="true"
                    >
                        <component :is="block.icon" class="size-4" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <h3
                            :id="`perm-${block.module.key}`"
                            class="flex items-center gap-1 text-sm font-medium text-foreground"
                        >
                            <span class="truncate">{{
                                block.module.label
                            }}</span>
                            <HelpTip
                                v-if="MODULE_NOTES[block.module.key]"
                                :text="MODULE_NOTES[block.module.key]"
                                :label="`Aclaración sobre ${block.module.label}`"
                            />
                        </h3>
                        <p
                            class="text-xs text-muted-foreground tabular-nums"
                            aria-live="polite"
                        >
                            {{
                                block.total > 0
                                    ? `${block.granted} de ${block.total}`
                                    : 'Solo consulta'
                            }}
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

                <!-- Acciones como chips conmutables, agrupadas por tipo -->
                <div v-if="block.groups.length" class="mt-3 space-y-2 sm:pl-11">
                    <div
                        v-for="group in block.groups"
                        :key="group.key"
                        class="flex flex-col gap-1.5 sm:flex-row sm:items-start sm:gap-3"
                        role="group"
                        :aria-label="group.label"
                    >
                        <span
                            class="shrink-0 text-xs text-muted-foreground sm:w-20 sm:pt-1.5"
                            >{{ group.label }}</span
                        >
                        <div class="flex flex-wrap gap-1.5">
                            <Tooltip v-for="a in group.items" :key="a.action">
                                <TooltipTrigger as-child>
                                    <button
                                        type="button"
                                        class="app-pressable inline-flex h-7 items-center gap-1.5 rounded-md border px-2 text-xs font-medium transition-colors duration-150"
                                        :class="
                                            disabledReason(
                                                block.module.key,
                                                a.action,
                                                block.enabled,
                                            )
                                                ? 'cursor-not-allowed border-dashed border-border text-muted-foreground opacity-60'
                                                : has(
                                                        block.module.key,
                                                        a.action,
                                                    )
                                                  ? 'border-primary/40 bg-selected text-foreground'
                                                  : 'border-border text-muted-foreground hover:border-foreground/20 hover:bg-hover hover:text-foreground'
                                        "
                                        :aria-pressed="
                                            has(block.module.key, a.action)
                                        "
                                        :aria-disabled="
                                            !!disabledReason(
                                                block.module.key,
                                                a.action,
                                                block.enabled,
                                            )
                                        "
                                        @click="
                                            onChip(
                                                block.module.key,
                                                a.action,
                                                block.enabled,
                                            )
                                        "
                                    >
                                        <Lock
                                            v-if="
                                                disabledReason(
                                                    block.module.key,
                                                    a.action,
                                                    block.enabled,
                                                )
                                            "
                                            class="size-3"
                                            aria-hidden="true"
                                        />
                                        <Check
                                            v-else-if="
                                                has(block.module.key, a.action)
                                            "
                                            class="size-3.5 text-primary"
                                            aria-hidden="true"
                                        />
                                        <Plus
                                            v-else
                                            class="size-3"
                                            aria-hidden="true"
                                        />
                                        {{ a.label }}
                                    </button>
                                </TooltipTrigger>
                                <TooltipContent
                                    class="z-(--z-popover) max-w-72 text-left"
                                >
                                    <span v-if="a.description" class="block">{{
                                        a.description
                                    }}</span>
                                    <span
                                        v-if="
                                            dependencyText(
                                                block.module.key,
                                                a.action,
                                            )
                                        "
                                        class="mt-1 block opacity-80"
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
                                        class="mt-1 block font-medium"
                                        >{{
                                            disabledReason(
                                                block.module.key,
                                                a.action,
                                                block.enabled,
                                            )
                                        }}</span
                                    >
                                </TooltipContent>
                            </Tooltip>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </TooltipProvider>
</template>
