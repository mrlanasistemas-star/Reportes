<script setup lang="ts">
/**
 * RoleManager — tabla de roles (sistema y personalizados).
 *
 * Se usa en pages/roles/Index. Cada fila muestra el rol, su tipo, cuántos
 * módulos y acciones tiene, cuántos usuarios lo usan y las acciones Editar /
 * Eliminar (según can_edit y can_delete). Clic (o Enter) en la fila = ver su
 * matriz de permisos; la fila elegida queda resaltada. En móvil cada rol es
 * una fila compacta.
 *
 * Props:
 * - roles: roles a listar.
 * - selectedKey: clave del rol cuya matriz se está viendo.
 *
 * Emits:
 * - edit(role): abrir el asistente de edición del rol.
 * - select(role): mostrar la matriz de permisos del rol.
 */
import { router } from '@inertiajs/vue3';
import { ChevronRight, Lock, Pencil, Trash2 } from 'lucide-vue-next';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { dangerDialog, infoDialog } from '@/components/feedback/ConfirmDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { countActions } from './roles';
import type { RoleInfo } from './roles';

defineProps<{ roles: RoleInfo[]; selectedKey: string | null }>();
const emit = defineEmits<{ edit: [RoleInfo]; select: [RoleInfo] }>();

/**
 * Elimina un rol tras confirmar. Si tiene usuarios asignados, solo avisa que
 * hay que cambiarlos de rol antes.
 */
function remove(role: RoleInfo) {
    if (!role.destroy_url) {
        return;
    }

    if (role.users.length > 0) {
        infoDialog({
            title: 'Este rol está en uso',
            text: `${role.users.length} usuario(s) tienen «${role.name}». Cámbialos de rol antes de eliminarlo.`,
        });

        return;
    }

    dangerDialog({
        title: `¿Eliminar el rol «${role.name}»?`,
        text: 'Se borran también sus permisos. Esta acción no se puede deshacer.',
        confirmText: 'Eliminar',
    }).then((r) => {
        if (r.isConfirmed) {
            router.delete(role.destroy_url as string, { preserveScroll: true });
        }
    });
}

/** Módulos del rol como texto («Todos» para el Administrador). */
function modulesText(role: RoleInfo): string {
    return role.key === 'admin' ? 'Todos' : String(role.modules.length);
}

/** Acciones permitidas del rol como texto («Todas» para el Administrador). */
function actionsText(role: RoleInfo): string {
    return role.key === 'admin'
        ? 'Todas'
        : String(countActions(role.modules, role.actions));
}
</script>

<template>
    <AppSectionCard
        title="Roles"
        subtitle="Elige un rol para ver su matriz de permisos."
        :padded="false"
    >
        <!-- Escritorio y tableta -->
        <div class="app-table-content hidden md:block">
            <table class="app-table">
                <thead>
                    <tr>
                        <th scope="col">Rol</th>
                        <th scope="col">Tipo</th>
                        <th scope="col" class="text-right">Módulos</th>
                        <th scope="col" class="text-right">Acciones</th>
                        <th scope="col" class="text-right">Usuarios</th>
                        <th scope="col" class="w-px">
                            <span class="sr-only">Opciones</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="role in roles"
                        :key="role.key"
                        tabindex="0"
                        class="group cursor-pointer focus-visible:bg-hover focus-visible:outline-none"
                        :class="
                            selectedKey === role.key
                                ? 'bg-selected hover:bg-selected'
                                : ''
                        "
                        :aria-current="
                            selectedKey === role.key ? 'true' : undefined
                        "
                        @click="emit('select', role)"
                        @keydown.enter.self="emit('select', role)"
                    >
                        <td class="max-w-md">
                            <p class="font-medium text-foreground">
                                {{ role.name }}
                            </p>
                            <p
                                class="truncate text-xs text-muted-foreground"
                                :title="role.description ?? undefined"
                            >
                                {{ role.description || 'Sin descripción' }}
                            </p>
                        </td>
                        <td>
                            <Badge v-if="role.is_system" variant="muted">
                                <Lock aria-hidden="true" /> Sistema
                            </Badge>
                            <Badge v-else variant="info">Personalizado</Badge>
                        </td>
                        <td class="text-right">{{ modulesText(role) }}</td>
                        <td class="text-right">{{ actionsText(role) }}</td>
                        <td class="text-right">{{ role.users.length }}</td>
                        <td class="pr-3">
                            <div
                                class="flex items-center justify-end gap-1"
                                @click.stop
                            >
                                <Button
                                    v-if="role.can_edit"
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    :aria-label="`Editar ${role.name}`"
                                    title="Editar"
                                    @click="emit('edit', role)"
                                >
                                    <Pencil />
                                </Button>
                                <Button
                                    v-if="role.can_delete"
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    class="text-muted-foreground hover:bg-danger-soft hover:text-danger"
                                    :aria-label="`Eliminar ${role.name}`"
                                    title="Eliminar"
                                    @click="remove(role)"
                                >
                                    <Trash2 />
                                </Button>
                                <ChevronRight
                                    class="size-4 text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Móvil -->
        <ul class="divide-y divide-border md:hidden">
            <li
                v-for="role in roles"
                :key="role.key"
                class="flex items-center gap-2 pr-2"
                :class="selectedKey === role.key ? 'bg-selected' : ''"
            >
                <button
                    type="button"
                    class="flex min-w-0 flex-1 items-center gap-3 px-4 py-3 text-left"
                    :aria-current="
                        selectedKey === role.key ? 'true' : undefined
                    "
                    @click="emit('select', role)"
                >
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-1.5">
                            <span class="truncate text-sm font-medium">{{
                                role.name
                            }}</span>
                            <Badge v-if="role.is_system" variant="muted"
                                >Sistema</Badge
                            >
                            <Badge v-else variant="info">Personalizado</Badge>
                        </span>
                        <span
                            class="mt-0.5 block text-xs text-muted-foreground tabular-nums"
                        >
                            <template v-if="role.key === 'admin'"
                                >Acceso total</template
                            >
                            <template v-else
                                >{{ role.modules.length }} módulos ·
                                {{ actionsText(role) }} acciones</template
                            >
                            · {{ role.users.length }} usuarios
                        </span>
                    </span>
                    <ChevronRight
                        class="size-4 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                </button>
                <Button
                    v-if="role.can_edit"
                    type="button"
                    variant="ghost"
                    size="icon"
                    :aria-label="`Editar ${role.name}`"
                    @click="emit('edit', role)"
                >
                    <Pencil />
                </Button>
                <Button
                    v-if="role.can_delete"
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="text-muted-foreground hover:bg-danger-soft hover:text-danger"
                    :aria-label="`Eliminar ${role.name}`"
                    @click="remove(role)"
                >
                    <Trash2 />
                </Button>
            </li>
        </ul>
    </AppSectionCard>
</template>
