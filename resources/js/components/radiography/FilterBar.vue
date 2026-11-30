<script setup lang="ts">
/**
 * FilterBar — barra de filtros de la vista previa de la radiografía.
 *
 * Se usa en ReportesMensuales/Preview. Filtra por sucursal, producto, tramo de
 * mora, categoría y gestor (con buscador si hay más de 12 gestores), muestra
 * cuántos filtros están activos y permite limpiarlos.
 *
 * Props:
 * - branchOptions, productOptions, bucketOptions, gestorOptions, categoriaOptions:
 *   valores disponibles para cada filtro.
 *
 * v-model: branch, product, bucket, gestor, categoria ('' = sin filtro).
 */
import { Search, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import AppToolbar from '@/components/app/AppToolbar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

defineProps<{
    branchOptions: string[];
    productOptions: string[];
    bucketOptions: string[];
    gestorOptions: string[];
    categoriaOptions: string[];
}>();

const branch = defineModel<string>('branch', { default: '' });
const product = defineModel<string>('product', { default: '' });
const bucket = defineModel<string>('bucket', { default: '' });
const gestor = defineModel<string>('gestor', { default: '' });
const categoria = defineModel<string>('categoria', { default: '' });

/** Texto para filtrar la lista de gestores. */
const gestorSearch = ref('');

/** Número de filtros con valor. */
const activeCount = computed(
    () =>
        [
            branch.value,
            product.value,
            bucket.value,
            gestor.value,
            categoria.value,
        ].filter(Boolean).length,
);

/** Quita todos los filtros y la búsqueda de gestor. */
function clearAll() {
    branch.value = '';
    product.value = '';
    bucket.value = '';
    gestor.value = '';
    categoria.value = '';
    gestorSearch.value = '';
}

/** Clases comunes de los <select>: dos por fila en móvil, ancho natural desde sm. */
const selectClass =
    'app-select h-9 w-[calc(50%-0.25rem)] text-[13px] sm:w-auto sm:max-w-52';
</script>

<template>
    <AppToolbar sticky class="max-sm:static" label="Filtros de la radiografía">
        <select
            v-model="branch"
            :class="selectClass"
            aria-label="Filtrar por sucursal"
        >
            <option value="">Todas las sucursales</option>
            <option v-for="b in branchOptions" :key="b" :value="b">
                {{ b }}
            </option>
        </select>

        <select
            v-model="product"
            :class="selectClass"
            aria-label="Filtrar por producto"
        >
            <option value="">Todos los productos</option>
            <option v-for="p in productOptions" :key="p" :value="p">
                {{ p }}
            </option>
        </select>

        <select
            v-model="bucket"
            :class="selectClass"
            aria-label="Filtrar por tramo de mora"
        >
            <option value="">Toda la mora</option>
            <option v-for="b in bucketOptions" :key="b" :value="b">
                {{ b }}
            </option>
        </select>

        <select
            v-model="categoria"
            :class="selectClass"
            aria-label="Filtrar por categoría"
        >
            <option value="">Todas las categorías</option>
            <option v-for="c in categoriaOptions" :key="c" :value="c">
                {{ c }}
            </option>
        </select>

        <select
            v-model="gestor"
            :class="selectClass"
            aria-label="Filtrar por gestor"
        >
            <option value="">Sin gestor seleccionado</option>
            <option
                v-for="g in gestorOptions.filter(
                    (o) =>
                        !gestorSearch.trim() ||
                        o
                            .toLowerCase()
                            .includes(gestorSearch.trim().toLowerCase()),
                )"
                :key="g"
                :value="g"
            >
                {{ g }}
            </option>
        </select>

        <div
            v-if="gestorOptions.length > 12"
            class="relative w-[calc(50%-0.25rem)] sm:w-44"
        >
            <Search
                class="pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2 text-muted-foreground"
                aria-hidden="true"
            />
            <input
                v-model="gestorSearch"
                type="search"
                placeholder="Buscar gestor…"
                aria-label="Buscar gestor"
                class="app-input h-9 pl-8 text-[13px]"
            />
        </div>

        <template v-if="activeCount > 0" #actions>
            <Badge variant="muted" class="tabular-nums" aria-live="polite">
                {{ activeCount }} filtro{{
                    activeCount > 1 ? 's' : ''
                }}
                activo{{ activeCount > 1 ? 's' : '' }}
            </Badge>
            <Button type="button" variant="ghost" size="sm" @click="clearAll">
                <X aria-hidden="true" /> Limpiar filtros
            </Button>
        </template>
    </AppToolbar>
</template>
