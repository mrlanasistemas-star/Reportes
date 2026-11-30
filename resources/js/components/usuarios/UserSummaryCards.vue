<script setup lang="ts">
/**
 * UserSummaryCards — indicadores compactos del módulo Usuarios que además
 * filtran: total, habilitados, pendientes, bloqueados (filtran por estado de
 * acceso) e invitaciones con error (abre la sección Invitaciones).
 *
 * Se usa en pages/usuarios/Index (pestaña Resumen).
 *
 * Props:
 * - users: usuarios sobre los que se cuenta.
 *
 * v-model:
 * - access: estado de acceso filtrado ('' = todos).
 *
 * Emits:
 * - invitations: ir a la sección de invitaciones (las que tienen error).
 */
import { computed } from 'vue';
import type { AccessState, UserRow } from './users';

const props = defineProps<{ users: UserRow[] }>();
const access = defineModel<'' | AccessState>('access', { required: true });
const emit = defineEmits<{ invitations: [] }>();

type Chip = {
    key: '' | AccessState | 'failed';
    label: string;
    count: number;
    dot: string;
    hint: string;
};

/** Un chip por estado, con su conteo, color de punto y aclaración (tooltip). */
const chips = computed<Chip[]>(() => {
    const u = props.users;
    const admins = u.filter((x) => x.role === 'admin').length;

    return [
        {
            key: '',
            label: 'Usuarios',
            count: u.length,
            dot: 'bg-foreground/40',
            hint: `${admins} administrador(es). Clic para quitar el filtro de estado.`,
        },
        {
            key: 'enabled',
            label: 'Habilitados',
            count: u.filter((x) => x.access === 'enabled').length,
            dot: 'bg-success',
            hint: 'Usan los módulos de su rol.',
        },
        {
            key: 'pending',
            label: 'Pendientes',
            count: u.filter((x) => x.access === 'pending').length,
            dot: 'bg-warning',
            hint: 'Esperan que alguien active su acceso.',
        },
        {
            key: 'failed',
            label: 'Invitaciones con error',
            count: u.filter((x) => x.invitation.status === 'failed').length,
            dot: 'bg-danger',
            hint: 'Abre la sección Invitaciones para reintentar el envío.',
        },
        {
            key: 'blocked',
            label: 'Bloqueados',
            count: u.filter((x) => x.access === 'blocked').length,
            dot: 'bg-danger',
            hint: 'No pueden iniciar sesión.',
        },
    ];
});

/** Aplica el filtro del chip (o abre Invitaciones). Clic en el activo lo quita. */
function pick(chip: Chip) {
    if (chip.key === 'failed') {
        emit('invitations');

        return;
    }

    access.value = access.value === chip.key ? '' : chip.key;
}
</script>

<template>
    <div
        class="app-stagger scrollbar-none -mx-4 flex snap-x scroll-px-4 gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0"
        role="group"
        aria-label="Filtrar por estado"
    >
        <button
            v-for="chip in chips"
            :key="chip.key || 'all'"
            type="button"
            class="app-pressable inline-flex h-10 shrink-0 snap-start items-center gap-2 rounded-lg border px-3 text-left transition-colors duration-150"
            :class="
                chip.key !== 'failed' && access === chip.key
                    ? 'border-primary/50 bg-selected'
                    : 'border-border bg-card hover:border-foreground/15 hover:bg-hover'
            "
            :aria-pressed="
                chip.key !== 'failed' ? access === chip.key : undefined
            "
            :title="chip.hint"
            @click="pick(chip)"
        >
            <span
                class="size-2 shrink-0 rounded-full"
                :class="chip.count ? chip.dot : 'bg-border'"
                aria-hidden="true"
            />
            <span
                class="text-base font-semibold tabular-nums"
                :class="
                    chip.count ? 'text-foreground' : 'text-muted-foreground'
                "
                >{{ chip.count }}</span
            >
            <span class="text-xs text-muted-foreground">{{ chip.label }}</span>
        </button>
    </div>
</template>
