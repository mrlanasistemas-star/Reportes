<script setup lang="ts">
/**
 * ConceptTypesPanel — «Tipos de gasto e ingreso» dentro de la pestaña Catálogo
 * del Estado de Resultados (02-dic-2026).
 *
 * Lo usa ConceptCatalogPanel. Lista los tipos agrupados en Gastos / Ingresos /
 * Otros, cada uno con la sección del ER a la que va y lo que toca (EBITDA,
 * EBT, después de la utilidad o fuera del ER), cuántas reglas lo usan y su
 * estado. Con permiso «catálogo»: alta, edición, activar/desactivar y borrar
 * (sólo si nadie lo usa). Abre ConceptTypeDialog. Datos de useConceptTypes.
 *
 * Props:
 * - canEdit: permiso «catálogo» (y acceso general).
 */
import {
    Layers,
    Loader2,
    Pause,
    Pencil,
    Play,
    Plus,
    Search,
    Trash2,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useConceptTypes } from '@/composables/estado-resultados/useConceptTypes';
import { normalizeText } from './conceptCatalog';
import ConceptImpactBadge from './ConceptImpactBadge.vue';
import ConceptTypeDialog from './ConceptTypeDialog.vue';
import { groupTypes } from './conceptTypes';
import type { ConceptType, ConceptTypeDraft } from './conceptTypes';

defineProps<{ canEdit: boolean }>();

/** Lista compartida y acciones. */
const ct = useConceptTypes();
const { types, options, loading, loadError, saving, busyId } = ct;
/** Texto del buscador. */
const search = ref('');
/** Diálogo de alta/edición. */
const dialogOpen = ref(false);
/** Tipo que se edita (null = alta). */
const editing = ref<ConceptType | null>(null);

/** Tipos que coinciden con el buscador, agrupados. */
const groups = computed(() => {
    const q = normalizeText(search.value);
    const list = q
        ? types.value.filter((t) =>
              normalizeText(
                  [t.name, t.treatment_label, t.description ?? ''].join(' '),
              ).includes(q),
          )
        : types.value;

    return groupTypes(list);
});
/** Tipos activos. */
const activeCount = computed(() => types.value.filter((t) => t.active).length);

/**
 * Abre el diálogo (alta o edición).
 * @param t tipo a editar, o null.
 */
function open(t: ConceptType | null): void {
    editing.value = t;
    dialogOpen.value = true;
}

/**
 * Guarda y cierra si se guardó.
 * @param draft valores capturados.
 * @param id tipo editado, o null.
 */
async function submit(
    draft: ConceptTypeDraft,
    id: number | null,
): Promise<void> {
    if (await ct.save(draft, id)) {
        dialogOpen.value = false;
    }
}

onMounted(() => ct.load(true));
</script>

<template>
    <div class="space-y-4">
        <header
            class="flex flex-col gap-3 rounded-xl border bg-card p-4 md:flex-row md:items-center md:justify-between"
        >
            <div class="flex items-start gap-3">
                <Layers class="mt-0.5 size-5 shrink-0 text-success" />
                <div>
                    <h2 class="text-base font-semibold">
                        Tipos de gasto e ingreso
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        Cada tipo decide a qué sección del Estado de Resultados
                        va y le da nombre a su línea. Elígelos al clasificar o
                        en una regla.
                        <span v-if="types.length"
                            >{{ activeCount }} de
                            {{ types.length }} activos.</span
                        >
                    </p>
                </div>
            </div>
            <Button v-if="canEdit" class="shrink-0" @click="open(null)">
                <Plus class="size-4" /> Nuevo tipo
            </Button>
        </header>

        <div class="relative max-w-sm">
            <Search
                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                v-model="search"
                class="pl-9"
                placeholder="Buscar tipo o sección"
                aria-label="Buscar tipos de gasto e ingreso"
            />
        </div>

        <div
            v-if="loading && !types.length"
            class="flex items-center gap-2 rounded-xl border bg-card p-6 text-sm text-muted-foreground"
        >
            <Loader2 class="size-4 animate-spin" /> Leyendo los tipos…
        </div>
        <div
            v-else-if="loadError"
            class="rounded-xl border border-danger-border bg-danger-soft p-4 text-sm text-danger"
        >
            {{ loadError }}
            <Button
                size="sm"
                variant="outline"
                class="ml-2"
                @click="ct.load(true)"
                >Reintentar</Button
            >
        </div>
        <p
            v-else-if="!groups.length"
            class="rounded-xl border border-dashed bg-card p-6 text-center text-sm text-muted-foreground"
        >
            {{
                search
                    ? `Ningún tipo coincide con «${search}».`
                    : 'Todavía no hay tipos.'
            }}
        </p>

        <template v-else>
            <section
                v-for="g in groups"
                :key="g.key"
                class="overflow-hidden rounded-xl border bg-card"
            >
                <h3
                    class="border-b bg-muted/50 px-3 py-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ g.label }} · {{ g.items.length }}
                </h3>
                <ul class="divide-y">
                    <li
                        v-for="t in g.items"
                        :key="t.id"
                        class="flex flex-col gap-2 px-3 py-2.5 sm:flex-row sm:items-center"
                        :class="t.active ? '' : 'opacity-60'"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold">{{ t.name }}</span>
                                <ConceptImpactBadge :impact="t.impact" />
                                <span
                                    v-if="!t.active"
                                    class="rounded-sm border bg-muted px-1.5 py-0.5 text-[11px] font-semibold text-muted-foreground"
                                    >Desactivado</span
                                >
                            </p>
                            <p class="text-xs text-muted-foreground">
                                Va a <b>{{ t.treatment_label }}</b> ·
                                {{ t.impact.label }}.
                            </p>
                            <p
                                v-if="t.description"
                                class="text-xs text-muted-foreground"
                            >
                                {{ t.description }}
                            </p>
                        </div>
                        <span
                            class="shrink-0 text-xs text-muted-foreground tabular-nums"
                            :title="`${t.rules_count} regla(s) del catálogo usan este tipo`"
                            >{{ t.rules_count }} regla(s)</span
                        >
                        <div
                            v-if="canEdit"
                            class="flex shrink-0 justify-end gap-1"
                        >
                            <Loader2
                                v-if="busyId === t.id"
                                class="m-2 size-4 animate-spin text-muted-foreground"
                            />
                            <template v-else>
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    :aria-label="`Editar ${t.name}`"
                                    title="Editar"
                                    @click="open(t)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    :aria-label="
                                        t.active
                                            ? `Desactivar ${t.name}`
                                            : `Activar ${t.name}`
                                    "
                                    :title="t.active ? 'Desactivar' : 'Activar'"
                                    @click="ct.toggle(t)"
                                >
                                    <Pause v-if="t.active" class="size-4" />
                                    <Play v-else class="size-4" />
                                </Button>
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    class="text-danger hover:text-danger"
                                    :aria-label="`Borrar ${t.name}`"
                                    title="Borrar"
                                    @click="ct.remove(t)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </template>
                        </div>
                    </li>
                </ul>
            </section>
        </template>

        <ConceptTypeDialog
            v-model:open="dialogOpen"
            :type="editing"
            :options="options"
            :saving="saving"
            @submit="submit"
        />
    </div>
</template>
