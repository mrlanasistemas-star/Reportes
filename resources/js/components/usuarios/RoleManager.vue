<script setup lang="ts">
/**
 * RoleManager — lista de roles (sistema y personalizados) como tarjetas
 * compactas: nombre, tipo, módulos/acciones y usuarios que lo tienen.
 *
 * Se usa en pages/roles/Index, a la izquierda (≥ lg, columna fija) o arriba
 * como carrusel horizontal (< lg). Clic en una tarjeta = ver ese rol en el
 * panel de detalle; la elegida queda marcada. Editar y eliminar viven en el
 * panel de detalle (RoleDetailPanel).
 *
 * Props:
 * - roles: roles a listar.
 * - selectedKey: clave del rol que se está viendo.
 *
 * Emits:
 * - select(role): mostrar el rol en el panel de detalle.
 */
import { Lock } from 'lucide-vue-next';
import { countActions, plural } from './roles';
import type { RoleInfo } from './roles';
import UserAvatarStack from './UserAvatarStack.vue';

defineProps<{ roles: RoleInfo[]; selectedKey: string | null }>();
const emit = defineEmits<{ select: [RoleInfo] }>();

/** «8 módulos · 28 acciones» («Acceso total» para el Administrador). */
function metaText(role: RoleInfo): string {
    if (role.key === 'admin') {
        return 'Acceso total';
    }

    return `${plural(role.modules.length, 'módulo', 'módulos')} · ${plural(countActions(role.modules, role.actions), 'acción', 'acciones')}`;
}
</script>

<template>
    <ul
        class="app-stagger scrollbar-none -mx-4 flex snap-x scroll-px-4 gap-2 overflow-x-auto px-4 pb-1 lg:mx-0 lg:flex-col lg:overflow-visible lg:px-0 lg:pb-0"
        aria-label="Roles"
    >
        <li
            v-for="role in roles"
            :key="role.key"
            class="w-60 shrink-0 snap-start lg:w-auto"
        >
            <button
                type="button"
                class="app-pressable group flex w-full flex-col gap-2 rounded-xl border px-3.5 py-3 text-left transition-colors duration-150"
                :class="
                    selectedKey === role.key
                        ? 'border-primary/50 bg-selected'
                        : 'border-border bg-card hover:border-foreground/15 hover:bg-hover'
                "
                :aria-current="selectedKey === role.key ? 'true' : undefined"
                @click="emit('select', role)"
            >
                <span class="flex w-full items-center gap-2">
                    <span
                        class="min-w-0 flex-1 truncate text-sm font-medium text-foreground"
                        :title="role.description ?? role.name"
                        >{{ role.name }}</span
                    >
                    <Lock
                        v-if="role.is_system"
                        class="size-3.5 shrink-0 text-muted-foreground"
                        aria-label="Rol del sistema"
                    />
                    <span
                        v-else
                        class="shrink-0 rounded-sm bg-info-soft px-1.5 text-[11px] leading-5 font-medium text-info"
                        >Personalizado</span
                    >
                </span>
                <span class="flex w-full items-center justify-between gap-2">
                    <span class="text-xs text-muted-foreground tabular-nums">
                        {{ metaText(role) }}
                    </span>
                    <span
                        class="flex items-center gap-1.5 text-xs text-muted-foreground tabular-nums"
                    >
                        <UserAvatarStack :users="role.users" />
                        <span
                            :aria-label="
                                plural(role.users.length, 'usuario', 'usuarios')
                            "
                            >{{ role.users.length || 'Sin usuarios' }}</span
                        >
                    </span>
                </span>
            </button>
        </li>
    </ul>
</template>
