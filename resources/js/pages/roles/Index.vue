<script setup lang="ts">
/**
 * Pantalla: ROLES Y PERMISOS (/roles) — módulo de Administración (prioridad 8),
 * separado de Usuarios.
 *
 * Para qué sirve: lista los roles, muestra la matriz visual de módulos/acciones
 * del rol elegido y abre el asistente de 3 pasos para crear o editar un rol.
 *
 * Origen de los datos: `App\Http\Controllers\Okr\RoleController@index`
 * (alias `RoleAdministrationController` en routes/web.php), que renderiza
 * `roles/Index` con roles, catálogos de módulos/acciones, URLs y permisos.
 *
 * Rutas que usa: `roles.store` (store_url, POST desde RoleWizardDialog),
 * `roles.update` / `roles.destroy` (update_url / destroy_url de cada rol, usadas
 * por los componentes hijos) y `usuarios.index` (users_url) para ir a Usuarios.
 * Esta página no hace peticiones directas: las delega a sus componentes.
 */
import { Head } from '@inertiajs/vue3';
import { Pencil, Plus, Users } from 'lucide-vue-next';
import { computed, nextTick, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import RoleManager from '@/components/usuarios/RoleManager.vue';
import RolePermissionTable from '@/components/usuarios/RolePermissionTable.vue';
import type {
    ActionOption,
    Grantable,
    ModuleOption,
    RoleInfo,
} from '@/components/usuarios/roles';
import RoleWizardDialog from '@/components/usuarios/RoleWizardDialog.vue';
import { useAdminFlash } from '@/components/usuarios/useAdminFlash';
import AppLayout from '@/layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

/**
 * Props que envía RoleController@index.
 * - roles: roles con sus módulos, acciones, usuarios, resumen y URLs de edición/borrado.
 * - module_catalog / action_catalog: catálogos para la matriz y el asistente.
 * - columns: etiquetas de columnas de acciones (ActionPermissionService::COLUMNS).
 * - store_url: URL para crear un rol nuevo.
 * - users_url: enlace a Usuarios (null si el actor no tiene ese módulo).
 * - can.create: si el actor puede crear roles.
 * - grantable: lo máximo que el actor puede otorgar (AccessDelegationGuard).
 */
const props = defineProps<{
    roles: RoleInfo[];
    module_catalog: ModuleOption[];
    action_catalog: ActionOption[];
    columns: Record<string, string>;
    store_url: string;
    users_url: string | null;
    can: { create: boolean };
    grantable: Grantable;
}>();

// Muestra con SweetAlert los mensajes flash (éxito/error) que devuelve el servidor.
useAdminFlash();

/** Clave del rol seleccionado; arranca en el primer rol que no sea Administrador (su matriz es "todo"). */
const selectedKey = ref<string | null>(
    props.roles.find((r) => r.key !== 'admin')?.key ??
        props.roles[0]?.key ??
        null,
);
/** Rol completo correspondiente a `selectedKey` (null si ya no existe tras recargar props). */
const selected = computed(
    () => props.roles.find((r) => r.key === selectedKey.value) ?? null,
);

/** Controla la visibilidad del asistente de rol (crear/editar). */
const wizardOpen = ref(false);
/** Rol en edición; null significa que el asistente está creando uno nuevo. */
const editing = ref<RoleInfo | null>(null);

/**
 * Selecciona un rol para ver su matriz de permisos.
 * Tras renderizar, desplaza la vista a la matriz (en móvil queda muy abajo).
 */
async function select(role: RoleInfo) {
    selectedKey.value = role.key;
    await nextTick();
    document
        .getElementById('matriz-permisos')
        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

/** Abre el asistente en modo "nuevo rol" (sin rol precargado). */
function create() {
    editing.value = null;
    wizardOpen.value = true;
}

/** Abre el asistente precargado con el rol indicado para editarlo. */
function edit(role: RoleInfo) {
    editing.value = role;
    wizardOpen.value = true;
}
</script>

<template>
    <Head title="Roles y permisos" />
    <div class="w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Roles y permisos"
            subtitle="Qué módulos puede usar cada rol y qué acciones puede hacer dentro de ellos. Cada permiso se valida también en el servidor."
        >
            <template #actions>
                <Button v-if="users_url" variant="outline" as-child>
                    <a :href="users_url">
                        <Users aria-hidden="true" /> Usuarios
                    </a>
                </Button>
                <Button v-if="can.create" type="button" @click="create">
                    <Plus aria-hidden="true" /> Nuevo rol
                </Button>
            </template>
        </AppPageHeader>

        <!-- Listado de roles: clic en una fila = ver su matriz -->
        <RoleManager
            :roles="roles"
            :selected-key="selectedKey"
            @edit="edit"
            @select="select"
        />

        <!-- Matriz de permisos del rol seleccionado -->
        <AppSectionCard
            v-if="selected"
            id="matriz-permisos"
            class="scroll-mt-4"
            :title="`Permisos de «${selected.name}»`"
            :subtitle="
                selected.key === 'admin'
                    ? 'El Administrador siempre tiene todos los módulos y acciones; no se configura.'
                    : selected.summary
            "
            :padded="false"
        >
            <template v-if="selected.can_edit" #actions>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="edit(selected)"
                >
                    <Pencil aria-hidden="true" /> Editar permisos
                </Button>
            </template>

            <!-- Usuarios con este rol -->
            <details
                class="group border-b border-border px-4 py-2.5 text-sm sm:px-5"
            >
                <summary
                    class="flex cursor-pointer list-none items-center gap-2 text-muted-foreground select-none hover:text-foreground"
                >
                    <Users class="size-4" aria-hidden="true" />
                    <span>
                        <span
                            class="font-medium text-foreground tabular-nums"
                            >{{ selected.users.length }}</span
                        >
                        {{
                            selected.users.length === 1
                                ? 'usuario tiene este rol'
                                : 'usuarios tienen este rol'
                        }}
                    </span>
                    <span
                        v-if="selected.users.length"
                        class="text-xs group-open:hidden"
                        >· Ver quiénes</span
                    >
                </summary>
                <ul
                    v-if="selected.users.length"
                    class="mt-2.5 flex flex-wrap gap-1.5"
                >
                    <li v-for="u in selected.users" :key="u.id">
                        <Badge
                            :variant="u.blocked ? 'danger' : 'outline'"
                            :title="u.email"
                        >
                            {{ u.name }}
                            <template v-if="u.blocked"> · Bloqueado</template>
                        </Badge>
                    </li>
                </ul>
                <p v-else class="mt-2 text-xs text-muted-foreground">
                    Nadie tiene este rol todavía. Se asigna desde Usuarios.
                </p>
            </details>

            <RolePermissionTable
                :modules="selected.modules"
                :actions="selected.actions"
                :module-catalog="module_catalog"
                :action-catalog="action_catalog"
            />
        </AppSectionCard>

        <!-- Asistente de 3 pasos para crear/editar rol -->
        <RoleWizardDialog
            v-model:open="wizardOpen"
            :role="editing"
            :store-url="store_url"
            :modules="module_catalog"
            :actions="action_catalog"
            :grantable="grantable"
        />
    </div>
</template>
