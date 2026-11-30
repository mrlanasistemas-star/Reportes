<script setup lang="ts">
/**
 * Pantalla: ROLES Y PERMISOS (/roles) — módulo de Administración (prioridad 8),
 * separado de Usuarios.
 *
 * Para qué sirve: lista los roles (izquierda) y muestra el rol elegido de forma
 * visual (derecha: módulos, acciones como chips, usuarios); abre el asistente
 * de 3 pasos para crear o editar un rol.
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
import { Plus, Users } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import { Button } from '@/components/ui/button';
import RoleDetailPanel from '@/components/usuarios/RoleDetailPanel.vue';
import RoleManager from '@/components/usuarios/RoleManager.vue';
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
/** Rol completo de `selectedKey`; si ya no existe (p. ej. se eliminó), el primero disponible. */
const selected = computed(
    () =>
        props.roles.find((r) => r.key === selectedKey.value) ??
        props.roles.find((r) => r.key !== 'admin') ??
        props.roles[0] ??
        null,
);

/** Controla la visibilidad del asistente de rol (crear/editar). */
const wizardOpen = ref(false);
/** Rol en edición; null significa que el asistente está creando uno nuevo. */
const editing = ref<RoleInfo | null>(null);

/** Selecciona un rol para verlo en el panel de detalle. */
function select(role: RoleInfo) {
    selectedKey.value = role.key;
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
        <AppPageHeader title="Roles y permisos">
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

        <!-- Dos paneles: roles a la izquierda, el rol elegido a la derecha -->
        <div
            class="grid items-start gap-4 lg:grid-cols-[17rem_minmax(0,1fr)] xl:grid-cols-[19rem_minmax(0,1fr)]"
        >
            <RoleManager
                class="lg:sticky lg:top-2"
                :roles="roles"
                :selected-key="selected?.key ?? null"
                @select="select"
            />

            <Transition
                mode="out-in"
                enter-active-class="transition duration-(--duration-base) ease-(--ease-out)"
                enter-from-class="opacity-0 translate-y-1.5"
                leave-active-class="transition duration-100 ease-out"
                leave-to-class="opacity-0"
            >
                <RoleDetailPanel
                    v-if="selected"
                    :key="selected.key"
                    :role="selected"
                    :module-catalog="module_catalog"
                    :action-catalog="action_catalog"
                    @edit="edit"
                />
            </Transition>
        </div>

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
