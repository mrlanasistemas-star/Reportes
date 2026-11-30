<script setup lang="ts">
/**
 * UserFilters — barra única de búsqueda y filtros de la lista de usuarios
 * (AppToolbar). En móvil la búsqueda ocupa la fila completa y los filtros
 * bajan debajo.
 *
 * Se usa en pages/usuarios/Index.
 *
 * Props:
 * - roles: roles para el filtro (clave y nombre).
 * - branches: nombres de sucursal para el filtro.
 *
 * v-model:
 * - search: texto de búsqueda.
 * - role: clave de rol ('' = todos).
 * - access: estado de acceso ('' = todos).
 * - branch: sucursal ('' = todas, '__none__' = sin sucursal).
 *
 * Slot actions: acciones a la derecha de la barra.
 */
import { Search, X } from 'lucide-vue-next';
import { computed } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Button } from '@/components/ui/button';
import type { AccessState } from './users';
import { ACCESS_META } from './users';

defineProps<{ roles: { key: string; name: string }[]; branches: string[] }>();
const search = defineModel<string>('search', { required: true });
const role = defineModel<string>('role', { required: true });
const access = defineModel<'' | AccessState>('access', { required: true });
const branch = defineModel<string>('branch', { required: true });

/** Hay algún filtro o búsqueda aplicada (muestra «Limpiar»). */
const active = computed(
    () =>
        search.value !== '' ||
        role.value !== '' ||
        access.value !== '' ||
        branch.value !== '',
);

/** Quita la búsqueda y todos los filtros. */
function clear() {
    search.value = '';
    role.value = '';
    access.value = '';
    branch.value = '';
}

/** Opciones del filtro de estado de acceso, tomadas de ACCESS_META. */
const accessOptions = Object.entries(ACCESS_META) as [
    AccessState,
    { label: string },
][];
</script>

<template>
    <AppToolbar
        label="Buscar y filtrar usuarios"
        class="sm:sticky sm:top-2 sm:z-20"
    >
        <label class="relative w-full sm:w-auto sm:min-w-56 sm:flex-1">
            <span class="sr-only">Buscar usuarios</span>
            <Search
                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                aria-hidden="true"
            />
            <input
                v-model="search"
                type="search"
                placeholder="Buscar por nombre, correo o colaborador…"
                class="app-input h-9 pl-9"
            />
        </label>
        <select
            v-model="role"
            class="app-select h-9 w-[calc(50%-0.25rem)] sm:w-40"
            aria-label="Filtrar por rol"
        >
            <option value="">Todos los roles</option>
            <option v-for="r in roles" :key="r.key" :value="r.key">
                {{ r.name }}
            </option>
        </select>
        <select
            v-model="access"
            class="app-select h-9 w-[calc(50%-0.25rem)] sm:w-48"
            aria-label="Filtrar por estado de acceso"
        >
            <option value="">Todos los estados</option>
            <option
                v-for="[key, meta] in accessOptions"
                :key="key"
                :value="key"
            >
                {{ meta.label }}
            </option>
        </select>
        <select
            v-model="branch"
            class="app-select h-9 w-full sm:w-44"
            aria-label="Filtrar por sucursal"
        >
            <option value="">Todas las sucursales</option>
            <option value="__none__">Sin sucursal</option>
            <option v-for="b in branches" :key="b" :value="b">
                {{ b }}
            </option>
        </select>
        <Button
            v-if="active"
            type="button"
            variant="ghost"
            class="text-muted-foreground"
            @click="clear"
        >
            <X aria-hidden="true" /> Limpiar
        </Button>
        <template v-if="$slots.actions" #actions>
            <slot name="actions" />
        </template>
    </AppToolbar>
</template>
