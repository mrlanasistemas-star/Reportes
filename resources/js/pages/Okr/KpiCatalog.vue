<script setup lang="ts">
/**
 * Pantalla: CATÁLOGO DE KPI (/okr/kpis) — módulo OKR. Sistema visual
 * 30-nov-2026: encabezado → formulario plegable (sección) → tabla del catálogo.
 *
 * Para qué sirve: listar las métricas disponibles para armar Key Results,
 * crear KPI nuevos y activar/desactivar los existentes.
 *
 * Acceso: el controlador exige el gate `okr.kpi.manage` (definido en
 * OkrServiceProvider; pensado solo para administradores).
 *
 * Origen de los datos: `App\Http\Controllers\Okr\KpiController@index`
 * renderiza `Okr/KpiCatalog` con `kpis` (tabla okr_kpis ordenada por nombre)
 * y `availableProviders` (claves de OkrKpiProviderRegistry).
 *
 * Rutas que usa: POST /okr/kpis (crear) y PUT /okr/kpis/{id} (activar/desactivar).
 */
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowUp, Loader2, Plus } from 'lucide-vue-next';
import { ref } from 'vue';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import AppSectionCard from '@/components/app/AppSectionCard.vue';
import { appSwal as Swal } from '@/components/feedback/ConfirmDialog';
import SelectField from '@/components/forms/SelectField.vue';
import TextField from '@/components/forms/TextField.vue';
import OkrHelpTooltip from '@/components/okr/OkrHelpTooltip.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'OKR', href: '/okr' },
            { title: 'Catálogo de KPI', href: '/okr/kpis' },
        ],
    },
});

/**
 * Props de KpiController@index.
 * - kpis: registros del catálogo okr_kpis.
 * - availableProviders: provider_key registrados (únicos valores válidos para
 *   KPI automáticos/híbridos; nunca texto libre).
 */
defineProps<{ kpis: any[]; availableProviders: string[] }>();

/** Muestra/oculta el formulario de "Nuevo KPI". */
const showCreate = ref(false);
/** Formulario Inertia del KPI nuevo (valores por defecto: moneda, acumulado, incrementar, manual). */
const form = useForm({
    code: '',
    name: '',
    description: '',
    unit: 'currency',
    type: 'cumulative',
    direction: 'increase',
    automation: 'manual',
    provider_key: '',
    is_active: true,
});

/**
 * Envía el KPI nuevo a POST /okr/kpis. Si el servidor lo acepta, limpia el
 * formulario, lo cierra y muestra un aviso breve de éxito. Los errores de
 * validación (StoreKpiRequest) quedan en form.errors.
 */
function submit() {
    form.post('/okr/kpis', {
        onSuccess: () => {
            form.reset();
            showCreate.value = false;
            Swal.fire({
                icon: 'success',
                title: 'KPI creado',
                timer: 1800,
                showConfirmButton: false,
            });
        },
    });
}

/** Id del KPI cuyo estado se está guardando; evita doble clic (todos los botones quedan deshabilitados). */
const togglingId = ref<number | null>(null);

/**
 * Activa/desactiva un KPI: reenvía TODOS sus campos con is_active invertido
 * vía PUT /okr/kpis/{id} (el update exige el registro completo).
 * Ignora el clic si ya hay otro cambio en curso.
 */
function toggleActive(kpi: any) {
    if (togglingId.value !== null) {
        return;
    }

    togglingId.value = kpi.id;
    useForm({
        code: kpi.code,
        name: kpi.name,
        description: kpi.description,
        unit: kpi.unit,
        type: kpi.type,
        direction: kpi.direction,
        automation: kpi.automation,
        provider_key: kpi.provider_key,
        is_active: !kpi.is_active,
    }).put(`/okr/kpis/${kpi.id}`, {
        preserveScroll: true,
        onFinish: () => (togglingId.value = null),
    });
}
</script>

<template>
    <Head title="Catálogo de KPI" />

    <div class="w-full space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="Catálogo de KPI"
            subtitle="Métricas disponibles para armar Key Results — automáticas (Reportería) o manuales."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <Link href="/okr">
                        <ArrowLeft aria-hidden="true" /> Volver a OKR
                    </Link>
                </Button>
                <Button
                    type="button"
                    :aria-expanded="showCreate ? 'true' : 'false'"
                    aria-controls="okr-kpi-create"
                    @click="showCreate = !showCreate"
                >
                    <Plus aria-hidden="true" /> Nuevo KPI
                </Button>
            </template>
        </AppPageHeader>

        <!-- Formulario de alta de KPI -->
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0 -translate-y-1"
            leave-active-class="transition duration-150 ease-in"
            leave-to-class="opacity-0"
        >
            <AppSectionCard
                v-if="showCreate"
                id="okr-kpi-create"
                title="Nuevo KPI"
                subtitle="El code es la llave técnica estable; la fuente solo puede ser una ya registrada."
            >
                <template #actions>
                    <OkrHelpTooltip
                        text="El 'code' es la llave técnica estable (nunca cambia). 'provider' solo puede ser una fuente ya registrada en el sistema — nunca texto libre."
                    />
                </template>
                <div class="space-y-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <TextField
                            id="kpi-code"
                            v-model="form.code"
                            label="Code"
                            placeholder="Ej. new_metric"
                            autocomplete="off"
                            :maxlength="60"
                            description="Solo minúsculas, números y guion bajo."
                            :error="form.errors.code"
                            required
                        />
                        <TextField
                            id="kpi-name"
                            v-model="form.name"
                            label="Nombre visible"
                            placeholder="Ej. Margen operativo"
                            autocomplete="off"
                            :error="form.errors.name"
                            required
                        />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <SelectField
                            v-model="form.unit"
                            label="Unidad"
                            :options="[
                                { value: 'currency', label: 'Moneda' },
                                { value: 'percentage', label: 'Porcentaje' },
                                { value: 'integer', label: 'Entero' },
                                { value: 'decimal', label: 'Decimal' },
                            ]"
                        />
                        <SelectField
                            v-model="form.type"
                            label="Tipo"
                            :options="[
                                { value: 'cumulative', label: 'Acumulado' },
                                { value: 'balance', label: 'Saldo' },
                                { value: 'percentage', label: 'Porcentaje' },
                            ]"
                        />
                        <SelectField
                            v-model="form.direction"
                            label="Dirección"
                            :options="[
                                { value: 'increase', label: 'Incrementar ↑' },
                                { value: 'decrease', label: 'Disminuir ↓' },
                            ]"
                        />
                        <SelectField
                            v-model="form.automation"
                            label="Automatización"
                            :options="[
                                { value: 'manual', label: 'Manual' },
                                { value: 'automatic', label: 'Automático' },
                                { value: 'hybrid', label: 'Híbrido' },
                            ]"
                        />
                    </div>
                    <div v-if="form.automation !== 'manual'">
                        <SelectField
                            v-model="form.provider_key"
                            label="Provider (fuente registrada — nunca texto libre)"
                            placeholder="— Ninguno —"
                            :options="
                                availableProviders.map((p) => ({
                                    value: p,
                                    label: p,
                                }))
                            "
                            :error="form.errors.provider_key"
                        />
                    </div>
                </div>
                <template #footer>
                    <div class="flex flex-wrap justify-end gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="form.processing"
                            @click="showCreate = false"
                            >Cancelar</Button
                        >
                        <Button
                            type="button"
                            :disabled="form.processing"
                            @click="submit"
                        >
                            <Loader2
                                v-if="form.processing"
                                class="animate-spin"
                                aria-hidden="true"
                            />
                            {{ form.processing ? 'Guardando…' : 'Guardar KPI' }}
                        </Button>
                    </div>
                </template>
            </AppSectionCard>
        </Transition>

        <!-- Tabla del catálogo (o estado vacío) -->
        <AppSectionCard
            title="KPI registrados"
            :subtitle="`${kpis.length} en el catálogo · clic en el estado para activar o desactivar`"
            :padded="false"
        >
            <div v-if="kpis.length" class="app-table-content">
                <table class="app-table min-w-[820px]">
                    <thead>
                        <tr>
                            <th>Nombre</th>
                            <th>Code</th>
                            <th>Tipo</th>
                            <th>Dirección</th>
                            <th>Fuente</th>
                            <th class="text-right">Estado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="k in kpis" :key="k.id">
                            <td class="font-medium text-foreground">
                                {{ k.name }}
                            </td>
                            <td class="font-mono text-xs text-muted-foreground">
                                {{ k.code }}
                            </td>
                            <td class="text-muted-foreground">
                                {{ k.type }}
                            </td>
                            <td>
                                <span
                                    class="inline-flex items-center gap-1 text-muted-foreground"
                                >
                                    <ArrowUp
                                        v-if="k.direction === 'increase'"
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    <ArrowDown
                                        v-else
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {{
                                        k.direction === 'increase'
                                            ? 'Incrementar'
                                            : 'Disminuir'
                                    }}
                                </span>
                            </td>
                            <td>
                                <Badge
                                    v-if="k.automation === 'automatic'"
                                    variant="success"
                                    >Automático — {{ k.provider_key }}</Badge
                                >
                                <Badge
                                    v-else-if="k.automation === 'hybrid'"
                                    variant="info"
                                    >Híbrido</Badge
                                >
                                <Badge v-else variant="muted">Manual</Badge>
                            </td>
                            <td class="text-right">
                                <button
                                    type="button"
                                    :disabled="togglingId !== null"
                                    :aria-pressed="
                                        k.is_active ? 'true' : 'false'
                                    "
                                    :title="
                                        k.is_active
                                            ? 'Clic para desactivar este KPI'
                                            : 'Clic para activar este KPI'
                                    "
                                    class="inline-flex h-7 items-center gap-1.5 rounded-sm border px-2 text-xs font-medium transition-colors duration-150 disabled:cursor-wait disabled:opacity-60"
                                    :class="
                                        k.is_active
                                            ? 'border-success-border bg-success-soft text-success hover:border-success/40'
                                            : 'border-border bg-muted text-muted-foreground hover:border-foreground/20 hover:text-foreground'
                                    "
                                    @click="toggleActive(k)"
                                >
                                    <Loader2
                                        v-if="togglingId === k.id"
                                        class="size-3 animate-spin"
                                        aria-hidden="true"
                                    />
                                    <span
                                        v-else
                                        class="size-1.5 rounded-full bg-current"
                                        aria-hidden="true"
                                    />
                                    {{ k.is_active ? 'Activo' : 'Inactivo' }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <AppEmptyState
                v-else
                bare
                title="Sin KPI en el catálogo"
                message="Agrega el primero para poder usarlo en un Key Result."
            >
                <Button type="button" @click="showCreate = true"
                    ><Plus aria-hidden="true" /> Nuevo KPI</Button
                >
            </AppEmptyState>
        </AppSectionCard>
    </div>
</template>
