<script setup lang="ts">
/**
 * FilterBar — barra única de filtros y acciones de la radiografía
 * (ReportesMensuales/Preview). Patrón AppToolbar de DESIGN.md §13.2.
 *
 * Filtra por sucursal, producto, tramo de mora, categoría y gestor (con
 * buscador si hay más de 12 gestores), muestra cuántos filtros están activos y
 * permite limpiarlos. En escritorio los filtros van en línea; en móvil se
 * pliegan tras el botón «Filtros» para no gastar la pantalla.
 *
 * Props:
 * - branchOptions, productOptions, bucketOptions, gestorOptions, categoriaOptions:
 *   valores disponibles para cada filtro.
 *
 * v-model: branch, product, bucket, gestor, categoria ('' = sin filtro).
 *
 * Slots: actions (derecha: comparativos, exportar), below (fila bajo la barra
 * dentro de la misma superficie, p. ej. un panel que se despliega).
 */
import { ListFilter, Search, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';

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
/** Móvil: filtros desplegados. */
const mobileOpen = ref(false);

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

/** Clases de cada select: compacto, resaltado cuando tiene valor. */
function selectClass(value: string, width: string) {
    return [
        'h-9 bg-card text-[13px] shadow-none',
        width,
        value ? 'border-primary/40 bg-selected text-foreground' : '',
    ];
}
</script>

<template>
    <div
        class="rounded-xl border bg-card shadow-soft-xs"
        role="group"
        aria-label="Filtros de la radiografía"
    >
        <div class="flex flex-wrap items-center gap-2 p-2">
            <Button
                variant="outline"
                class="lg:hidden"
                :aria-expanded="mobileOpen"
                aria-controls="rx-filter-fields"
                @click="mobileOpen = !mobileOpen"
            >
                <ListFilter aria-hidden="true" />
                Filtros
                <span
                    v-if="activeCount"
                    class="rounded-sm bg-primary px-1.5 text-xs leading-5 text-primary-foreground tabular-nums"
                    >{{ activeCount }}</span
                >
            </Button>

            <div
                id="rx-filter-fields"
                class="order-last w-full flex-wrap items-center gap-2 lg:order-none lg:flex lg:w-auto lg:flex-1 [&>[data-slot=native-select-wrapper]]:w-full lg:[&>[data-slot=native-select-wrapper]]:w-fit"
                :class="mobileOpen ? 'grid grid-cols-2' : 'hidden'"
            >
                <NativeSelect
                    v-model="branch"
                    aria-label="Sucursal"
                    :class="selectClass(branch, 'w-full lg:w-44')"
                >
                    <option value="">Todas las sucursales</option>
                    <option v-for="b in branchOptions" :key="b" :value="b">
                        {{ b }}
                    </option>
                </NativeSelect>

                <NativeSelect
                    v-model="product"
                    aria-label="Producto"
                    :class="selectClass(product, 'w-full lg:w-44')"
                >
                    <option value="">Todos los productos</option>
                    <option v-for="p in productOptions" :key="p" :value="p">
                        {{ p }}
                    </option>
                </NativeSelect>

                <NativeSelect
                    v-model="bucket"
                    aria-label="Tramo de mora"
                    :class="selectClass(bucket, 'w-full lg:w-36')"
                >
                    <option value="">Toda la mora</option>
                    <option v-for="b in bucketOptions" :key="b" :value="b">
                        {{ b }}
                    </option>
                </NativeSelect>

                <NativeSelect
                    v-model="categoria"
                    aria-label="Categoría EBITDA"
                    :class="selectClass(categoria, 'w-full lg:w-44')"
                >
                    <option value="">Todas las categorías</option>
                    <option v-for="c in categoriaOptions" :key="c" :value="c">
                        {{ c }}
                    </option>
                </NativeSelect>

                <NativeSelect
                    v-model="gestor"
                    aria-label="Gestor"
                    :class="selectClass(gestor, 'w-full lg:w-48')"
                >
                    <option value="">Sin gestor seleccionado</option>
                    <option
                        v-for="g in gestorOptions.filter(
                            (o) =>
                                !gestorSearch.trim() ||
                                o
                                    .toLowerCase()
                                    .includes(
                                        gestorSearch.trim().toLowerCase(),
                                    ),
                        )"
                        :key="g"
                        :value="g"
                    >
                        {{ g }}
                    </option>
                </NativeSelect>

                <div v-if="gestorOptions.length > 12" class="relative">
                    <Search
                        aria-hidden="true"
                        class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                    />
                    <input
                        v-model="gestorSearch"
                        type="text"
                        placeholder="Buscar gestor…"
                        aria-label="Buscar gestor"
                        class="h-9 w-full rounded-md border border-input bg-card pr-2 pl-8 text-[13px] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25 lg:w-36"
                    />
                </div>

                <Button
                    v-if="activeCount > 0"
                    variant="ghost"
                    class="text-muted-foreground lg:size-9 lg:px-0"
                    aria-label="Limpiar filtros"
                    title="Limpiar filtros"
                    @click="clearAll"
                >
                    <X aria-hidden="true" />
                    <span class="lg:sr-only">Limpiar</span>
                </Button>
            </div>

            <div
                v-if="$slots.actions"
                class="ml-auto flex shrink-0 flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </div>
        <slot name="below" />
    </div>
</template>
