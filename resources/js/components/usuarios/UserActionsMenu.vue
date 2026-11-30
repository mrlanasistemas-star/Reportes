<script setup lang="ts">
/**
 * UserActionsMenu — menú «⋯» con las acciones permitidas sobre un usuario.
 *
 * Se usa en UsersTable (fila de escritorio y fila compacta de móvil). Solo
 * muestra las acciones que el rol del actor permite (`user.can`); el backend
 * vuelve a validar cada una. Si no hay ninguna, muestra un guion con la
 * explicación en el título.
 *
 * Props:
 * - user: usuario de la fila.
 *
 * Emits: enable / revoke / toggleBlocked / reset / resend / changeRole /
 * linkEmployee / editScope (user).
 */
import {
    Ban,
    KeyRound,
    Link2,
    MapPinned,
    MoreHorizontal,
    RotateCw,
    ShieldOff,
    UserCheck,
    UserCog,
} from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { hasAnyAction, noActionsHint } from './users';
import type { UserRow } from './users';

defineProps<{ user: UserRow }>();
const emit = defineEmits<{
    enable: [UserRow];
    revoke: [UserRow];
    toggleBlocked: [UserRow];
    reset: [UserRow];
    resend: [UserRow];
    changeRole: [UserRow];
    linkEmployee: [UserRow];
    editScope: [UserRow];
}>();
</script>

<template>
    <DropdownMenu v-if="hasAnyAction(user)">
        <DropdownMenuTrigger as-child>
            <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                class="text-muted-foreground"
                :aria-label="`Acciones para ${user.name}`"
            >
                <MoreHorizontal />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-56">
            <template v-if="user.can.manage_access">
                <DropdownMenuItem
                    v-if="user.access === 'pending'"
                    @click="emit('enable', user)"
                >
                    <UserCheck /> Activar acceso
                </DropdownMenuItem>
                <DropdownMenuItem
                    v-if="user.access === 'enabled'"
                    @click="emit('revoke', user)"
                >
                    <ShieldOff /> Revocar activación
                </DropdownMenuItem>
            </template>
            <DropdownMenuItem
                v-if="user.can.reset_password"
                @click="emit('reset', user)"
            >
                <KeyRound /> Restablecer contraseña
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="user.can.invite"
                @click="emit('resend', user)"
            >
                <RotateCw /> Reenviar invitación
            </DropdownMenuItem>
            <template
                v-if="
                    user.can.change_role ||
                    user.can.link_employee ||
                    user.can.change_branch_scope
                "
            >
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    v-if="user.can.change_role"
                    @click="emit('changeRole', user)"
                >
                    <UserCog /> Cambiar rol
                </DropdownMenuItem>
                <DropdownMenuItem
                    v-if="user.can.change_branch_scope"
                    @click="emit('editScope', user)"
                >
                    <MapPinned /> Alcance por sucursal
                </DropdownMenuItem>
                <DropdownMenuItem
                    v-if="user.can.link_employee"
                    @click="emit('linkEmployee', user)"
                >
                    <Link2 /> Vincular colaborador
                </DropdownMenuItem>
            </template>
            <template v-if="user.can.manage_access">
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    :variant="
                        user.access === 'blocked' ? 'default' : 'destructive'
                    "
                    @click="emit('toggleBlocked', user)"
                >
                    <Ban />
                    {{
                        user.access === 'blocked'
                            ? 'Desbloquear cuenta'
                            : 'Bloquear cuenta'
                    }}
                </DropdownMenuItem>
            </template>
        </DropdownMenuContent>
    </DropdownMenu>
    <span
        v-else
        class="inline-flex size-8 items-center justify-center text-xs text-muted-foreground"
        :title="noActionsHint(user)"
        :aria-label="noActionsHint(user)"
        >—</span
    >
</template>
