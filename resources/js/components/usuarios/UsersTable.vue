<script setup lang="ts">
/**
 * UsersTable — listado paginado de usuarios (módulo Usuarios).
 *
 * Una sola superficie (AppSectionCard sin relleno): tabla densa y visual en
 * escritorio (≥ lg) — avatar, rol como etiqueta, alcance como chip, acceso con
 * punto de color, invitación como ícono con tooltip, colaborador como chip y
 * último acceso relativo — y filas compactas en móvil/tableta, ambas con el
 * mismo menú de acciones (UserActionsMenu). Selección masiva para la
 * asignación de contraseñas y paginación en cliente (25 por página).
 *
 * Movimiento: las filas entran escalonadas solo la primera vez; al filtrar o
 * cambiar de página, las nuevas entran con <TransitionGroup name="app-list">.
 *
 * Props:
 * - users: usuarios ya filtrados a mostrar.
 * - resendingId: id del usuario cuya invitación se está reenviando.
 * - selectable: habilita la selección masiva.
 * - filtered: hay búsqueda o filtros activos (cambia el mensaje de vacío).
 *
 * Emits: reenvía hacia la página las acciones de cada fila (enable, revoke,
 * toggleBlocked, reset, resend, changeRole, linkEmployee, editScope) y
 * clearFilters desde el estado vacío.
 *
 * v-model:
 * - selected: ids seleccionados para acciones masivas. Se recorta
 *   automáticamente a los usuarios visibles cuando cambian los filtros.
 */
import { Link2, MapPin, ShieldCheck, UserSearch } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import AppPagination from '@/components/navigation/AppPagination.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import HelpTip from './HelpTip.vue';
import UserActionsMenu from './UserActionsMenu.vue';
import UserInvitationStatus from './UserInvitationStatus.vue';
import { ACCESS_META, formatDateTime, initialsOf, relativeTime } from './users';
import type { AccessState, UserRow } from './users';

/** Filas por página. */
const PAGE_SIZE = 25;

const props = defineProps<{
    users: UserRow[];
    resendingId: number | null;
    selectable?: boolean;
    filtered?: boolean;
}>();
const emit = defineEmits<{
    enable: [UserRow];
    revoke: [UserRow];
    toggleBlocked: [UserRow];
    reset: [UserRow];
    resend: [UserRow];
    changeRole: [UserRow];
    linkEmployee: [UserRow];
    editScope: [UserRow];
    clearFilters: [];
}>();
const selected = defineModel<number[]>('selected', { default: () => [] });

/** Página actual (empieza en 1). */
const page = ref(1);
const lastPage = computed(() =>
    Math.max(1, Math.ceil(props.users.length / PAGE_SIZE)),
);
const pageUsers = computed(() =>
    props.users.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE),
);
/** Texto "1–25 de 80" (vacío si no hay usuarios). */
const rangeLabel = computed(() => {
    if (props.users.length === 0) {
        return '';
    }

    const from = (page.value - 1) * PAGE_SIZE + 1;
    const to = Math.min(page.value * PAGE_SIZE, props.users.length);

    return `${from}–${to} de ${props.users.length}`;
});

// Si al filtrar la página quedó fuera de rango se vuelve a la primera.
watch(
    () => props.users,
    () => {
        if (page.value > lastPage.value) {
            page.value = 1;
        }
    },
);

// «Todos los visibles» = los que pasan los filtros actuales (todas las páginas).
const selectableIds = computed(() =>
    props.users.filter((u) => u.can.reset_password).map((u) => u.id),
);
const selectedSet = computed(() => new Set(selected.value));

// La selección se recorta a los usuarios que siguen visibles y seleccionables:
// la barra de contraseñas masivas nunca actúa sobre usuarios que no se ven.
watch(selectableIds, (ids) => {
    const visible = new Set(ids);
    const kept = selected.value.filter((id) => visible.has(id));

    if (kept.length !== selected.value.length) {
        selected.value = kept;
    }
});

const allSelected = computed(
    () =>
        selectableIds.value.length > 0 &&
        selectableIds.value.every((id) => selectedSet.value.has(id)),
);
const someSelected = computed(
    () =>
        !allSelected.value &&
        selectableIds.value.some((id) => selectedSet.value.has(id)),
);
/** Estado de la casilla general (reka-ui admite 'indeterminate'). */
const headerState = computed<boolean | 'indeterminate'>(() =>
    allSelected.value ? true : someSelected.value ? 'indeterminate' : false,
);

/** Marca todos los visibles seleccionables o, si ya lo están, los desmarca. */
function toggleAll() {
    const visible = new Set(selectableIds.value);
    selected.value = allSelected.value
        ? selected.value.filter((id) => !visible.has(id))
        : [...new Set([...selected.value, ...selectableIds.value])];
}

function toggleOne(id: number) {
    selected.value = selectedSet.value.has(id)
        ? selected.value.filter((x) => x !== id)
        : [...selected.value, id];
}

/** Reenvía los eventos del menú de acciones hacia la página. */
const menuHandlers = {
    onEnable: (u: UserRow) => emit('enable', u),
    onRevoke: (u: UserRow) => emit('revoke', u),
    onToggleBlocked: (u: UserRow) => emit('toggleBlocked', u),
    onReset: (u: UserRow) => emit('reset', u),
    onResend: (u: UserRow) => emit('resend', u),
    onChangeRole: (u: UserRow) => emit('changeRole', u),
    onLinkEmployee: (u: UserRow) => emit('linkEmployee', u),
    onEditScope: (u: UserRow) => emit('editScope', u),
};

/** Título explicativo del alcance por sucursal. */
function scopeTitle(u: UserRow): string {
    return u.data_scope.mode === 'legacy'
        ? 'Alcance por defecto de su nivel (usuario previo a la asignación por sucursal). Un administrador puede restringirlo.'
        : `Alcance por sucursal: ${u.data_scope.label}`;
}

/** Color del punto de estado de acceso. */
const ACCESS_DOT: Record<AccessState, string> = {
    enabled: 'bg-success',
    pending: 'bg-warning',
    blocked: 'bg-danger',
};

/**
 * Entrada escalonada solo la primera vez; luego se quita la clase para que
 * filtrar no repita la cascada (de eso se encarga TransitionGroup).
 */
const firstEntrance = ref(true);
onMounted(() => {
    window.setTimeout(() => (firstEntrance.value = false), 800);
});
</script>

<template>
    <AppSectionCard :padded="false">
        <AppEmptyState
            v-if="users.length === 0"
            bare
            :title="
                filtered ? 'Sin coincidencias' : 'Sin usuarios en esta sección'
            "
            :message="
                filtered
                    ? 'Quita filtros para ver la lista completa.'
                    : 'Cuando haya usuarios en este estado aparecerán aquí.'
            "
        >
            <template #icon><UserSearch /></template>
            <Button
                v-if="filtered"
                variant="outline"
                size="sm"
                @click="emit('clearFilters')"
            >
                Quitar filtros
            </Button>
        </AppEmptyState>

        <TooltipProvider v-else :delay-duration="250">
            <!-- Escritorio: tabla densa -->
            <div class="app-table-content hidden lg:block">
                <table class="app-table">
                    <thead>
                        <tr>
                            <th v-if="selectable" scope="col" class="w-10 pr-0">
                                <Checkbox
                                    :model-value="headerState"
                                    :disabled="selectableIds.length === 0"
                                    aria-label="Seleccionar todos los usuarios visibles"
                                    @update:model-value="toggleAll"
                                />
                            </th>
                            <th scope="col">Usuario</th>
                            <th scope="col">Rol y alcance</th>
                            <th scope="col">
                                <span class="inline-flex items-center gap-1"
                                    >Acceso
                                    <HelpTip
                                        text="Habilitar, revocar o bloquear el acceso nunca cambia la situación laboral del colaborador."
                                /></span>
                            </th>
                            <th scope="col">
                                <span class="inline-flex items-center gap-1"
                                    >Invitación
                                    <HelpTip
                                        text="El correo de bienvenida entrega una contraseña temporal. «Aceptada» significa que el servidor de correo tomó el mensaje, no que la persona lo recibió. Si no llegó, reenvíala (se genera una nueva)."
                                /></span>
                            </th>
                            <th scope="col">Colaborador</th>
                            <th scope="col">Último acceso</th>
                            <th scope="col" class="w-12">
                                <span class="sr-only">Acciones</span>
                            </th>
                        </tr>
                    </thead>
                    <TransitionGroup
                        tag="tbody"
                        name="app-list"
                        :class="firstEntrance ? 'app-stagger' : ''"
                    >
                        <tr
                            v-for="u in pageUsers"
                            :key="u.id"
                            :data-state="
                                selectedSet.has(u.id) ? 'selected' : undefined
                            "
                            class="data-[state=selected]:bg-selected"
                        >
                            <td v-if="selectable" class="pr-0">
                                <Checkbox
                                    :model-value="selectedSet.has(u.id)"
                                    :disabled="!u.can.reset_password"
                                    :title="
                                        u.can.reset_password
                                            ? undefined
                                            : 'No puedes cambiar la contraseña de este usuario.'
                                    "
                                    :aria-label="`Seleccionar a ${u.name}`"
                                    @update:model-value="toggleOne(u.id)"
                                />
                            </td>
                            <td class="max-w-72">
                                <div class="flex min-w-0 items-center gap-3">
                                    <span
                                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-semibold text-foreground"
                                        aria-hidden="true"
                                        >{{ initialsOf(u.name) }}</span
                                    >
                                    <div class="min-w-0">
                                        <p
                                            class="flex items-center gap-1.5 font-medium text-foreground"
                                        >
                                            <span
                                                class="truncate"
                                                :title="u.name"
                                                >{{ u.name }}</span
                                            >
                                            <Badge
                                                v-if="u.is_self"
                                                variant="muted"
                                                >Tú</Badge
                                            >
                                        </p>
                                        <p
                                            class="truncate text-xs text-muted-foreground"
                                            :title="u.email"
                                        >
                                            {{ u.email }}
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td class="max-w-64">
                                <div class="flex flex-wrap items-center gap-1">
                                    <Badge
                                        :variant="
                                            u.role === 'admin'
                                                ? 'info'
                                                : 'outline'
                                        "
                                    >
                                        <ShieldCheck
                                            v-if="u.role === 'admin'"
                                            aria-hidden="true"
                                        />
                                        {{ u.role_name }}
                                    </Badge>
                                    <span
                                        class="inline-flex max-w-44 items-center gap-1 rounded-sm bg-muted px-1.5 py-0.5 text-xs text-muted-foreground"
                                        :title="scopeTitle(u)"
                                    >
                                        <MapPin
                                            class="size-3 shrink-0"
                                            aria-hidden="true"
                                        />
                                        <span class="truncate">{{
                                            u.data_scope.label
                                        }}</span>
                                    </span>
                                </div>
                            </td>
                            <td>
                                <Badge
                                    :variant="ACCESS_META[u.access].variant"
                                    :title="ACCESS_META[u.access].hint"
                                >
                                    <span
                                        class="size-1.5 rounded-full"
                                        :class="ACCESS_DOT[u.access]"
                                        aria-hidden="true"
                                    />
                                    {{ ACCESS_META[u.access].label }}
                                </Badge>
                            </td>
                            <td>
                                <UserInvitationStatus
                                    :user="u"
                                    :resending="resendingId === u.id"
                                    @resend="emit('resend', u)"
                                />
                            </td>
                            <td class="max-w-52">
                                <span
                                    v-if="u.employee_name"
                                    class="inline-flex max-w-full items-center gap-1 rounded-sm border border-border px-1.5 py-0.5 text-xs text-foreground"
                                    :title="u.employee_name"
                                >
                                    <Link2
                                        class="size-3 shrink-0 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <span class="truncate">{{
                                        u.employee_name
                                    }}</span>
                                </span>
                                <span
                                    v-else
                                    class="text-muted-foreground"
                                    title="Sin colaborador vinculado"
                                    >—</span
                                >
                                <p
                                    v-if="u.current_branch"
                                    class="mt-0.5 truncate text-xs text-muted-foreground"
                                >
                                    {{ u.current_branch }}
                                </p>
                            </td>
                            <td
                                class="text-xs whitespace-nowrap text-muted-foreground"
                            >
                                <Tooltip v-if="u.last_login_at">
                                    <TooltipTrigger as-child>
                                        <time
                                            :datetime="u.last_login_at"
                                            tabindex="0"
                                            class="cursor-default rounded-sm"
                                            >{{
                                                relativeTime(u.last_login_at)
                                            }}</time
                                        >
                                    </TooltipTrigger>
                                    <TooltipContent class="z-(--z-popover)">
                                        {{ formatDateTime(u.last_login_at) }}
                                    </TooltipContent>
                                </Tooltip>
                                <span v-else>Nunca</span>
                            </td>
                            <td class="pr-3 text-right">
                                <UserActionsMenu
                                    :user="u"
                                    v-bind="menuHandlers"
                                />
                            </td>
                        </tr>
                    </TransitionGroup>
                </table>
            </div>

            <!-- Móvil y tableta: una fila compacta por usuario -->
            <div class="lg:hidden">
                <div
                    v-if="selectable"
                    class="flex items-center gap-3 border-b border-border bg-muted/50 px-4 py-2.5 text-xs text-muted-foreground"
                >
                    <Checkbox
                        id="users-select-all"
                        :model-value="headerState"
                        :disabled="selectableIds.length === 0"
                        @update:model-value="toggleAll"
                    />
                    <label for="users-select-all" class="cursor-pointer">
                        Seleccionar los {{ selectableIds.length }} visibles
                    </label>
                </div>
                <TransitionGroup
                    tag="ul"
                    name="app-list"
                    class="divide-y divide-border"
                    :class="firstEntrance ? 'app-stagger' : ''"
                >
                    <li
                        v-for="u in pageUsers"
                        :key="u.id"
                        class="flex items-start gap-3 px-4 py-3"
                        :class="selectedSet.has(u.id) ? 'bg-selected' : ''"
                    >
                        <Checkbox
                            v-if="selectable"
                            class="mt-2"
                            :model-value="selectedSet.has(u.id)"
                            :disabled="!u.can.reset_password"
                            :aria-label="`Seleccionar a ${u.name}`"
                            @update:model-value="toggleOne(u.id)"
                        />
                        <span
                            class="relative flex size-9 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-semibold text-foreground"
                            aria-hidden="true"
                            >{{ initialsOf(u.name) }}
                            <span
                                class="absolute -right-0.5 -bottom-0.5 size-3 rounded-full border-2 border-card"
                                :class="ACCESS_DOT[u.access]"
                            />
                        </span>
                        <div class="min-w-0 flex-1">
                            <p
                                class="flex items-center gap-1.5 text-sm font-medium text-foreground"
                            >
                                <span class="truncate">{{ u.name }}</span>
                                <Badge v-if="u.is_self" variant="muted"
                                    >Tú</Badge
                                >
                            </p>
                            <p class="truncate text-xs text-muted-foreground">
                                {{ u.email }}
                            </p>
                            <div
                                class="mt-2 flex flex-wrap items-center gap-1.5"
                            >
                                <Badge :variant="ACCESS_META[u.access].variant">
                                    {{ ACCESS_META[u.access].label }}
                                </Badge>
                                <Badge
                                    :variant="
                                        u.role === 'admin' ? 'info' : 'outline'
                                    "
                                    >{{ u.role_name }}</Badge
                                >
                                <UserInvitationStatus
                                    :user="u"
                                    :resending="resendingId === u.id"
                                    @resend="emit('resend', u)"
                                />
                            </div>
                            <p
                                class="mt-1.5 flex min-w-0 items-center gap-1 text-xs text-muted-foreground"
                            >
                                <MapPin
                                    class="size-3 shrink-0"
                                    aria-hidden="true"
                                />
                                <span class="truncate">{{
                                    u.data_scope.label
                                }}</span>
                                <span aria-hidden="true">·</span>
                                <span class="shrink-0">{{
                                    u.last_login_at
                                        ? relativeTime(u.last_login_at)
                                        : 'Nunca entró'
                                }}</span>
                            </p>
                            <p
                                v-if="u.employee_name"
                                class="flex min-w-0 items-center gap-1 text-xs text-muted-foreground"
                            >
                                <Link2
                                    class="size-3 shrink-0"
                                    aria-hidden="true"
                                />
                                <span class="truncate"
                                    >{{ u.employee_name
                                    }}<template v-if="u.current_branch">
                                        · {{ u.current_branch }}</template
                                    ></span
                                >
                            </p>
                        </div>
                        <UserActionsMenu :user="u" v-bind="menuHandlers" />
                    </li>
                </TransitionGroup>
            </div>
        </TooltipProvider>

        <template v-if="users.length > 0" #footer>
            <div
                class="flex flex-col items-center gap-2 sm:flex-row sm:justify-between"
            >
                <span class="text-xs text-muted-foreground tabular-nums">{{
                    rangeLabel
                }}</span>
                <AppPagination
                    v-if="lastPage > 1"
                    :current-page="page"
                    :last-page="lastPage"
                    @change="(p: number) => (page = p)"
                />
            </div>
        </template>
    </AppSectionCard>
</template>
