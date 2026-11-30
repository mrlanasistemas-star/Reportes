<script setup lang="ts">
/**
 * RoleDetailPanel — el rol elegido, mostrado de forma visual: nombre y tipo,
 * resumen («7 módulos · 30 acciones · 4 usuarios»), quién lo tiene (popover)
 * y sus permisos módulo por módulo (RolePermissionTable).
 *
 * Se usa en pages/roles/Index (panel derecho). Editar abre el asistente;
 * eliminar confirma con dangerDialog y hace DELETE a `role.destroy_url`
 * (si tiene usuarios, solo avisa que hay que cambiarlos de rol antes).
 *
 * Props:
 * - role: rol a mostrar.
 * - moduleCatalog / actionCatalog: catálogos del backend.
 *
 * Emits:
 * - edit(role): abrir el asistente de edición.
 */
import { router } from '@inertiajs/vue3';
import { Lock, Pencil, Trash2, Users } from 'lucide-vue-next';
import { computed } from 'vue';
import { dangerDialog, infoDialog } from '@/components/feedback/ConfirmDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import HelpTip from './HelpTip.vue';
import RolePermissionTable from './RolePermissionTable.vue';
import { countActions } from './roles';
import type { ActionOption, ModuleOption, RoleInfo } from './roles';
import UserAvatarStack from './UserAvatarStack.vue';
import { initialsOf } from './users';

const props = defineProps<{
    role: RoleInfo;
    moduleCatalog: ModuleOption[];
    actionCatalog: ActionOption[];
}>();
const emit = defineEmits<{ edit: [RoleInfo] }>();

const isAdmin = computed(() => props.role.key === 'admin');
const actionCount = computed(() =>
    countActions(props.role.modules, props.role.actions),
);

/**
 * Elimina el rol tras confirmar. Si tiene usuarios asignados, solo avisa que
 * hay que cambiarlos de rol antes.
 */
function remove() {
    const role = props.role;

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
</script>

<template>
    <section
        class="overflow-hidden rounded-xl border border-border bg-card"
        :aria-label="`Permisos de ${role.name}`"
    >
        <!-- Encabezado: nombre, tipo, resumen y acciones -->
        <header
            class="flex flex-col gap-3 border-b border-border px-4 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-5"
        >
            <div class="min-w-0 space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="app-section-title truncate">{{ role.name }}</h2>
                    <Badge v-if="role.is_system" variant="muted">
                        <Lock aria-hidden="true" /> Sistema
                    </Badge>
                    <Badge v-else variant="info">Personalizado</Badge>
                    <HelpTip
                        v-if="isAdmin"
                        text="El Administrador siempre tiene todos los módulos y acciones; no se configura."
                    />
                    <HelpTip
                        v-else-if="role.description"
                        :text="role.description"
                        label="Descripción del rol"
                    />
                </div>

                <!-- Resumen visual -->
                <div
                    class="flex flex-wrap items-center gap-x-3 gap-y-1.5 text-sm text-muted-foreground tabular-nums"
                >
                    <span
                        ><span class="font-semibold text-foreground">{{
                            role.modules.length
                        }}</span>
                        {{
                            role.modules.length === 1 ? 'módulo' : 'módulos'
                        }}</span
                    >
                    <span aria-hidden="true" class="text-border">•</span>
                    <span
                        ><span class="font-semibold text-foreground">{{
                            actionCount
                        }}</span>
                        {{ actionCount === 1 ? 'acción' : 'acciones' }}</span
                    >
                    <span aria-hidden="true" class="text-border">•</span>
                    <Popover v-if="role.users.length">
                        <PopoverTrigger as-child>
                            <button
                                type="button"
                                class="-mx-1.5 inline-flex items-center gap-2 rounded-md px-1.5 py-0.5 transition-colors duration-150 hover:bg-hover hover:text-foreground"
                            >
                                <UserAvatarStack :users="role.users" />
                                <span
                                    ><span
                                        class="font-semibold text-foreground"
                                        >{{ role.users.length }}</span
                                    >
                                    {{
                                        role.users.length === 1
                                            ? 'usuario'
                                            : 'usuarios'
                                    }}</span
                                >
                            </button>
                        </PopoverTrigger>
                        <PopoverContent align="start" class="w-72 p-1.5">
                            <ul class="max-h-72 overflow-y-auto">
                                <li
                                    v-for="u in role.users"
                                    :key="u.id"
                                    class="flex items-center gap-2.5 rounded-md px-2 py-1.5"
                                >
                                    <span
                                        class="flex size-7 shrink-0 items-center justify-center rounded-full bg-muted text-[11px] font-semibold text-foreground"
                                        aria-hidden="true"
                                        >{{ initialsOf(u.name) }}</span
                                    >
                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="block truncate text-sm text-foreground"
                                            >{{ u.name }}</span
                                        >
                                        <span
                                            class="block truncate text-xs text-muted-foreground"
                                            >{{ u.email }}</span
                                        >
                                    </span>
                                    <Badge v-if="u.blocked" variant="danger"
                                        >Bloqueado</Badge
                                    >
                                </li>
                            </ul>
                        </PopoverContent>
                    </Popover>
                    <span v-else class="inline-flex items-center gap-1">
                        <Users class="size-3.5" aria-hidden="true" />
                        Sin usuarios
                        <HelpTip text="Se asigna desde Usuarios." />
                    </span>
                </div>
            </div>

            <div
                v-if="role.can_edit || role.can_delete"
                class="flex shrink-0 items-center gap-1.5"
            >
                <Button
                    v-if="role.can_edit"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="emit('edit', role)"
                >
                    <Pencil aria-hidden="true" /> Editar
                </Button>
                <Button
                    v-if="role.can_delete"
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    class="text-muted-foreground hover:bg-danger-soft hover:text-danger"
                    :aria-label="`Eliminar ${role.name}`"
                    title="Eliminar rol"
                    @click="remove"
                >
                    <Trash2 />
                </Button>
            </div>
        </header>

        <RolePermissionTable
            :modules="role.modules"
            :actions="role.actions"
            :module-catalog="moduleCatalog"
            :action-catalog="actionCatalog"
        />
    </section>
</template>
