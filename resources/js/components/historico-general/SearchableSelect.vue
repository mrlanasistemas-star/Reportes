<script setup lang="ts">
/**
 * Select desplegable con búsqueda usado en el flujo Histórico general (sucursales,
 * colaboradores, periodos). Filtra por etiqueta o subetiqueta, cierra con Escape o clic fuera
 * y permite limpiar la selección.
 * Props: `items`, `modelValue` (id o null), `placeholder`, `disabled`.
 * Emits: `update:modelValue` (id o null). No llama rutas.
 */
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

/** Opción del select: id numérico, etiqueta y subetiqueta opcional (p. ej. sucursal). */
interface SelectItem {
    id: number;
    label: string;
    sublabel?: string;
}

/** Props con valores por defecto: placeholder «Selecciona una opción», disabled false. */
const props = withDefaults(
    defineProps<{
        items: SelectItem[];
        modelValue: number | null;
        placeholder?: string;
        disabled?: boolean;
    }>(),
    {
        placeholder: 'Selecciona una opción',
        disabled: false,
    },
);

/** `update:modelValue`: nueva selección (null al limpiar). */
const emit = defineEmits<{
    (e: 'update:modelValue', value: number | null): void;
}>();

/** Si el desplegable está abierto. */
const open = ref(false);
/** Texto de búsqueda dentro del desplegable. */
const search = ref('');
/** Contenedor raíz (para detectar clics fuera). */
const containerRef = ref<HTMLDivElement | null>(null);
/** Input de búsqueda (recibe el foco al abrir). */
const searchRef = ref<HTMLInputElement | null>(null);

/** Opción seleccionada actualmente o null. */
const selected = computed(
    () => props.items.find((item) => item.id === props.modelValue) ?? null,
);

/** Opciones que coinciden con la búsqueda (todas si está vacía). */
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();

    if (!q) {
        return props.items;
    }

    return props.items.filter(
        (item) =>
            item.label.toLowerCase().includes(q) ||
            (item.sublabel?.toLowerCase().includes(q) ?? false),
    );
});

/** Abre el desplegable, limpia la búsqueda y enfoca el input. */
function openDropdown() {
    if (props.disabled || open.value) {
        return;
    }

    open.value = true;
    search.value = '';
    nextTick(() => searchRef.value?.focus());
}

/** Cierra el desplegable y limpia la búsqueda. */
function closeDropdown() {
    open.value = false;
    search.value = '';
}

/** Alterna abrir/cerrar (sin efecto si está deshabilitado). */
function toggle() {
    if (props.disabled) {
        return;
    }

    if (open.value) {
        closeDropdown();
    } else {
        openDropdown();
    }
}

/**
 * Selecciona una opción y cierra.
 * @param id Id de la opción elegida.
 */
function pick(id: number) {
    emit('update:modelValue', id);
    closeDropdown();
}

/**
 * Limpia la selección sin abrir el desplegable.
 * @param event Clic del botón X (se detiene su propagación).
 */
function clear(event: Event) {
    event.stopPropagation();
    emit('update:modelValue', null);
}

/**
 * Cierra el desplegable con la tecla Escape.
 * @param e Evento de teclado.
 */
function onKeydown(e: KeyboardEvent) {
    if (e.key === 'Escape') {
        e.stopPropagation();
        closeDropdown();
    }
}

/**
 * Cierra el desplegable si el clic ocurrió fuera del componente.
 * @param event Evento mousedown del documento.
 */
function onOutsideClick(event: MouseEvent) {
    if (
        containerRef.value &&
        !containerRef.value.contains(event.target as Node)
    ) {
        closeDropdown();
    }
}

/** Registra/retira el listener global de mousedown mientras el desplegable está abierto. */
watch(open, (val) => {
    if (val) {
        document.addEventListener('mousedown', onOutsideClick);
    } else {
        document.removeEventListener('mousedown', onOutsideClick);
    }
});
</script>

<template>
    <div ref="containerRef" class="relative" @keydown="onKeydown">
        <!-- Disparador: valor seleccionado / placeholder y botón limpiar -->
        <button
            type="button"
            class="flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-card px-3 text-sm shadow-soft-xs transition-[color,background-color,border-color,box-shadow] duration-150 outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25"
            :class="
                disabled
                    ? 'cursor-not-allowed opacity-50'
                    : 'hover:border-foreground/20'
            "
            :disabled="disabled"
            :aria-expanded="open"
            aria-haspopup="listbox"
            @click.stop="toggle"
        >
            <span
                v-if="selected"
                class="truncate font-medium text-foreground"
                >{{ selected.label }}</span
            >
            <span v-else class="truncate text-muted-foreground">{{
                placeholder
            }}</span>
            <span class="flex shrink-0 items-center gap-1">
                <span
                    v-if="selected && !disabled"
                    role="button"
                    tabindex="-1"
                    aria-label="Quitar selección"
                    class="rounded-sm p-0.5 text-muted-foreground transition-colors hover:bg-hover hover:text-foreground"
                    @click="clear"
                >
                    <X class="size-3.5" aria-hidden="true" />
                </span>
                <ChevronDown
                    class="size-4 shrink-0 text-muted-foreground transition-transform duration-150"
                    :class="open ? 'rotate-180' : ''"
                    aria-hidden="true"
                />
            </span>
        </button>

        <!-- Panel desplegable: búsqueda y lista de opciones -->
        <transition name="dropdown">
            <div
                v-if="open"
                class="absolute z-50 mt-1.5 w-full origin-top overflow-hidden rounded-lg border bg-popover text-popover-foreground shadow-soft-overlay"
            >
                <div class="border-b border-border p-1.5">
                    <div class="flex items-center gap-2 rounded-md px-2 py-1.5">
                        <Search
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <input
                            ref="searchRef"
                            v-model="search"
                            type="text"
                            class="min-w-0 flex-1 bg-transparent text-sm text-foreground outline-none placeholder:text-muted-foreground"
                            placeholder="Buscar..."
                            aria-label="Buscar opción"
                            @keydown.esc.stop="closeDropdown"
                        />
                    </div>
                </div>
                <ul class="max-h-60 overflow-y-auto p-1" role="listbox">
                    <li
                        v-if="filtered.length === 0"
                        class="px-3 py-2.5 text-sm text-muted-foreground"
                    >
                        Sin resultados
                    </li>
                    <li
                        v-for="item in filtered"
                        :key="item.id"
                        role="option"
                        :aria-selected="modelValue === item.id"
                        class="flex cursor-pointer items-center gap-2.5 rounded-md px-2.5 py-2 transition-colors hover:bg-hover"
                        :class="modelValue === item.id ? 'bg-selected' : ''"
                        @mousedown.prevent="pick(item.id)"
                    >
                        <Check
                            class="size-4 shrink-0 text-primary"
                            :class="
                                modelValue === item.id
                                    ? 'opacity-100'
                                    : 'opacity-0'
                            "
                            aria-hidden="true"
                        />
                        <div class="min-w-0">
                            <p
                                class="truncate text-sm font-medium text-foreground"
                            >
                                {{ item.label }}
                            </p>
                            <p
                                v-if="item.sublabel"
                                class="truncate text-xs text-muted-foreground"
                            >
                                {{ item.sublabel }}
                            </p>
                        </div>
                    </li>
                </ul>
            </div>
        </transition>
    </div>
</template>

<style scoped>
.dropdown-enter-active {
    transition:
        opacity var(--duration-fast) var(--ease-out),
        transform var(--duration-fast) var(--ease-out);
}
.dropdown-leave-active {
    transition:
        opacity 100ms var(--ease-out),
        transform 100ms var(--ease-out);
}
.dropdown-enter-from,
.dropdown-leave-to {
    opacity: 0;
    transform: translateY(-4px) scale(0.98);
}
</style>
