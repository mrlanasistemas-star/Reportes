<script setup lang="ts">
/**
 * Pantalla: CATEGORÍAS (/categorias).
 *
 * Reglas con las que se asigna la categoría de:
 *   - COLABORADORES: un esquema «General» y esquemas por puesto, cada uno con
 *     niveles en orden y sus condiciones (gana el primero que se cumple).
 *   - SUCURSALES: 5 categorías fijas con su EBITDA mínimo.
 *
 * Esta página solo orquesta: qué pestaña se ve, qué diálogo está abierto y los
 * avisos de cada acción. Sin permiso de edición todo se ve en solo lectura.
 *
 * Origen: CategoryController@index (CategorySchemeService::payload + canEdit).
 */
import { Head } from '@inertiajs/vue3';
import { Building2, Eye, Users } from 'lucide-vue-next';
import { ref } from 'vue';
import BranchCategoriesCard from '@/components/categorias/BranchCategoriesCard.vue';
import EmployeeSchemeList from '@/components/categorias/EmployeeSchemeList.vue';
import SchemeEditorDialog from '@/components/categorias/SchemeEditorDialog.vue';
import SchemePreviewDialog from '@/components/categorias/SchemePreviewDialog.vue';
import {
    confirmDialog,
    dangerDialog,
    errorDialog,
    successDialog,
    toastNotice,
} from '@/components/feedback/ConfirmDialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useCategoryActions } from '@/composables/useCategoryActions';
import type {
    CategoriesPageProps,
    EmployeeScheme,
    SchemeErrors,
} from '@/types/categorias';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Categorías', href: '/categorias' }],
    },
});

const props = defineProps<CategoriesPageProps>();

const actions = useCategoryActions();
const tab = ref('colaboradores');

const CONNECTION_ERROR =
    'No recibimos respuesta del servidor. Revisa tu conexión e inténtalo de nuevo.';

/** Primer mensaje de un grupo de errores, o el de conexión si vino vacío. */
const firstError = (errors: SchemeErrors) =>
    Object.values(errors)[0] ?? CONNECTION_ERROR;

// ── Sucursales ───────────────────────────────────────────────────────────────
const branchSaving = ref(false);
const branchErrors = ref<SchemeErrors>({});

async function saveBranch(thresholds: Record<string, number>): Promise<void> {
    branchSaving.value = true;
    branchErrors.value = {};
    const res = await actions.saveBranch(thresholds);
    branchSaving.value = false;

    if (res.ok) {
        successDialog({
            title: 'Mínimos guardados',
            text:
                res.message ??
                'Las radiografías ya generadas toman los nuevos mínimos al volver a generarse.',
        });

        return;
    }

    branchErrors.value = res.errors;

    if (!Object.keys(res.errors).length) {
        errorDialog({ text: CONNECTION_ERROR });
    }
}

async function restoreBranch(): Promise<void> {
    const answer = await confirmDialog({
        title: '¿Restablecer los valores predeterminados?',
        text: 'Las categorías de sucursal vuelven a sus mínimos originales. Las radiografías ya generadas los toman al volver a generarse.',
        confirmText: 'Sí, restablecer',
    });

    if (!answer.isConfirmed) {
        return;
    }

    branchSaving.value = true;
    branchErrors.value = {};
    const res = await actions.restoreBranch();
    branchSaving.value = false;

    if (res.ok) {
        toastNotice(
            'success',
            res.message ?? 'Categorías de sucursal restablecidas.',
            { timer: 3500 },
        );
    } else {
        errorDialog({ text: firstError(res.errors) });
    }
}

// ── Colaboradores ────────────────────────────────────────────────────────────
const editorOpen = ref(false);
const editing = ref<EmployeeScheme | null>(null);
const previewOpen = ref(false);
const previewing = ref<EmployeeScheme | null>(null);

function openEditor(scheme: EmployeeScheme | null): void {
    editing.value = scheme;
    editorOpen.value = true;
}

function openPreview(scheme: EmployeeScheme): void {
    previewing.value = scheme;
    previewOpen.value = true;
}

function onSaved(message: string | null): void {
    toastNotice('success', message ?? 'Esquema guardado.', { timer: 3500 });
}

async function removeScheme(scheme: EmployeeScheme): Promise<void> {
    const answer = await dangerDialog({
        title: `¿Eliminar «${scheme.name}»?`,
        text: 'Las personas de sus puestos volverán a evaluarse con el esquema General. Esta acción no se puede deshacer.',
        confirmText: 'Sí, eliminar',
    });

    if (!answer.isConfirmed) {
        return;
    }

    const res = await actions.deleteScheme(scheme.id);

    if (res.ok) {
        toastNotice('success', res.message ?? 'Esquema eliminado.', {
            timer: 3500,
        });
    } else {
        errorDialog({ text: firstError(res.errors) });
    }
}
</script>

<template>
    <Head title="Categorías" />

    <div
        class="mx-auto flex w-full max-w-screen-2xl flex-col gap-5 px-4 pt-4 pb-24 sm:px-6 lg:pb-10"
    >
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div class="max-w-3xl min-w-0">
                <h1
                    class="text-xl font-semibold tracking-tight text-foreground"
                >
                    Categorías
                </h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Aquí se define cómo se decide la categoría de cada
                    colaborador y de cada sucursal.
                </p>
            </div>
            <p
                v-if="!props.canEdit"
                class="inline-flex items-center gap-1.5 rounded-md border border-border bg-card px-2.5 py-1 text-xs font-medium text-muted-foreground"
            >
                <Eye class="size-3.5" aria-hidden="true" /> Solo consulta: no
                puedes hacer cambios
            </p>
        </header>

        <Tabs v-model="tab" class="gap-5">
            <TabsList>
                <TabsTrigger value="colaboradores">
                    <Users aria-hidden="true" /> Colaboradores
                </TabsTrigger>
                <TabsTrigger value="sucursales">
                    <Building2 aria-hidden="true" /> Sucursales
                </TabsTrigger>
            </TabsList>

            <TabsContent value="colaboradores">
                <EmployeeSchemeList
                    :schemes="props.employee"
                    :metrics="props.metrics"
                    :positions="props.positions"
                    :can-edit="props.canEdit"
                    :can-preview="props.periods.length > 0"
                    @create="openEditor(null)"
                    @edit="openEditor"
                    @remove="removeScheme"
                    @preview="openPreview"
                />
            </TabsContent>

            <TabsContent value="sucursales">
                <BranchCategoriesCard
                    :branch="props.branch"
                    :can-edit="props.canEdit"
                    :saving="branchSaving"
                    :errors="branchErrors"
                    @save="saveBranch"
                    @restore="restoreBranch"
                />
            </TabsContent>
        </Tabs>
    </div>

    <SchemeEditorDialog
        v-if="props.canEdit"
        v-model:open="editorOpen"
        :scheme="editing"
        :metrics="props.metrics"
        :operators="props.operators"
        :positions="props.positions"
        :periods="props.periods"
        @saved="onSaved"
    />
    <SchemePreviewDialog
        v-model:open="previewOpen"
        :scheme="previewing"
        :periods="props.periods"
    />
</template>
