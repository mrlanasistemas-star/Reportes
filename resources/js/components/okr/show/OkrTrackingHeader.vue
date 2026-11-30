<script setup lang="ts">
/**
 * OkrTrackingHeader — encabezado de "Seguimiento OKR" en pages/Okr/Show
 * (15-oct-2026): qué se está viendo (sucursal o gestor), periodo, estado,
 * semanas, evaluado y responsable, con las acciones principales visibles y
 * el resto en un menú secundario.
 *
 * Props:
 * - objective: OKR mostrado.
 * - canAssign: permite activar el OKR en borrador.
 * - canUpdate: permite configurar KR, editar meta, redistribuir y recalcular.
 * - canManage: permite eliminar el OKR.
 * - canCheckin: permite registrar seguimiento (solo OKR activo).
 * - canUploadPlacement: muestra "Cargar colocación".
 *
 * Emits (cada uno pide a la página abrir la acción correspondiente):
 * - letter, upload, checkin, activate, edit, weights, refresh, destroy, warning.
 * - tour: iniciar el recorrido guiado "¿Cómo funciona este OKR?".
 *
 * Sistema visual 30-nov-2026: usa AppPageHeader (sin tarjeta); una sola
 * acción primaria según el estado (Activar en borrador, Registrar
 * seguimiento en activo) y el resto en outline o en "Más acciones".
 */
import { Link } from '@inertiajs/vue3';
import {
    CalendarRange,
    CircleHelp,
    ClipboardCheck,
    FileSignature,
    History,
    MoreHorizontal,
    PencilLine,
    RefreshCw,
    Rocket,
    Scale,
    Settings2,
    ShieldAlert,
    Trash2,
    Upload,
    UserRound,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import OkrHelpTooltip from '@/components/okr/OkrHelpTooltip.vue';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatFriendlyDate } from '@/lib/okrFormat';

const props = defineProps<{
    objective: any;
    canAssign: boolean;
    canUpdate: boolean;
    canManage: boolean;
    canCheckin: boolean;
    canUploadPlacement: boolean;
}>();
const emit = defineEmits<{
    letter: [];
    upload: [];
    checkin: [];
    activate: [];
    edit: [];
    weights: [];
    refresh: [];
    destroy: [];
    warning: [];
    tour: [];
}>();

/** true si el OKR es de sucursal completa (no de un gestor). Reactivo: se actualiza al recargar el OKR. */
const isBranch = computed(() => props.objective.scope_type === 'branch');
/** Avance del plazo en % (semana actual / duración). Reactivo: se actualiza al recargar el OKR. */
const progressPct = computed(() =>
    Math.min(
        100,
        Math.round(
            ((props.objective.current_week ?? 0) /
                Math.max(1, props.objective.duration_weeks)) *
                100,
        ),
    ),
);
</script>

<template>
    <AppPageHeader
        :title="`Seguimiento OKR — ${
            isBranch
                ? (objective.branch?.name ?? 'Sucursal')
                : (objective.employee?.full_name ?? 'Colaborador')
        }`"
        :subtitle="objective.title"
    >
        <template #meta>
            <Badge variant="outline">{{
                isBranch ? 'Sucursal completa' : 'Gestor individual'
            }}</Badge>
            <OkrStatusBadge
                kind="lifecycle"
                :value="objective.lifecycle_status"
            />
            <span
                v-if="objective.health_status"
                class="inline-flex items-center gap-1"
            >
                <OkrStatusBadge
                    kind="health"
                    :value="objective.health_status"
                />
                <OkrHelpTooltip
                    text="El semáforo indica visualmente si estás cumpliendo la meta: verde vas bien, amarillo alerta, rojo necesitas corregir."
                />
            </span>
            <span class="inline-flex items-center gap-1 tabular-nums"
                ><CalendarRange class="size-3.5" aria-hidden="true" />
                {{ formatFriendlyDate(objective.start_date) }} –
                {{ formatFriendlyDate(objective.end_date) }}</span
            >
            <!-- Evaluado (con SU puesto) y responsable del seguimiento, nunca mezclados. -->
            <span
                v-if="!isBranch && objective.subject?.full_name"
                class="inline-flex items-center gap-1 text-foreground"
                title="Colaborador evaluado por este OKR."
                ><UserRound class="size-3.5" aria-hidden="true" /> Evaluado:
                {{ objective.subject.full_name
                }}<template v-if="objective.subject?.position">
                    · {{ objective.subject.position }}</template
                ></span
            >
            <span
                title="Usuario del sistema que administra el seguimiento; no es la persona evaluada."
                >Seguimiento a cargo de:
                {{ objective.responsible?.name ?? '—' }}</span
            >
            <!-- Avance del plazo -->
            <span class="flex w-full max-w-sm items-center gap-2 pt-1">
                <span
                    class="h-1 flex-1 overflow-hidden rounded-full bg-muted"
                    role="progressbar"
                    :aria-valuenow="progressPct"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-label="Avance del plazo"
                >
                    <span
                        class="block h-full w-full rounded-full bg-primary transition-transform duration-500 ease-out"
                        :style="{
                            transform: `translateX(${progressPct - 100}%)`,
                        }"
                    />
                </span>
                <span class="shrink-0 tabular-nums"
                    >Semana {{ objective.current_week || 0 }} de
                    {{ objective.duration_weeks }}</span
                >
            </span>
            <button
                type="button"
                class="inline-flex items-center gap-1 rounded-sm font-medium text-primary hover:underline"
                @click="emit('tour')"
            >
                <CircleHelp class="size-3.5" aria-hidden="true" /> ¿Cómo
                funciona este OKR?
            </button>
        </template>

        <!-- Acciones principales y menú "Más acciones" -->
        <template #actions>
            <Button
                v-if="objective.lifecycle_status === 'draft' && canAssign"
                @click="emit('activate')"
            >
                <Rocket aria-hidden="true" /> Activar OKR
            </Button>
            <Button
                v-if="objective.lifecycle_status === 'draft' && canUpdate"
                variant="outline"
                @click="emit('edit')"
                ><Settings2 aria-hidden="true" /> Configurar KR</Button
            >
            <Button variant="outline" @click="emit('letter')"
                ><FileSignature aria-hidden="true" /> Revisar carta</Button
            >
            <Button
                v-if="canUploadPlacement"
                variant="outline"
                @click="emit('upload')"
                ><Upload aria-hidden="true" /> Cargar colocación</Button
            >
            <Button
                v-if="
                    objective.lifecycle_status === 'active' ||
                    objective.lifecycle_status === 'closed'
                "
                variant="outline"
                @click="emit('warning')"
                ><ShieldAlert aria-hidden="true" /> Evaluar Warning</Button
            >
            <Button
                v-if="canCheckin && objective.lifecycle_status === 'active'"
                @click="emit('checkin')"
                ><ClipboardCheck aria-hidden="true" /> Registrar
                seguimiento</Button
            >
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="outline"
                        size="icon"
                        aria-label="Más acciones"
                        ><MoreHorizontal aria-hidden="true"
                    /></Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="w-56">
                    <DropdownMenuItem
                        v-if="
                            canUpdate &&
                            objective.lifecycle_status !== 'closed' &&
                            objective.lifecycle_status !== 'cancelled'
                        "
                        @click="emit('edit')"
                        ><PencilLine class="size-4" />
                        {{
                            objective.lifecycle_status === 'draft'
                                ? 'Configurar Key Results'
                                : 'Editar meta'
                        }}</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="
                            canUpdate && objective.lifecycle_status === 'active'
                        "
                        @click="emit('weights')"
                        ><Scale class="size-4" /> Redistribuir
                        ponderaciones</DropdownMenuItem
                    >
                    <DropdownMenuItem
                        v-if="
                            canUpdate && objective.lifecycle_status === 'active'
                        "
                        @click="emit('refresh')"
                        ><RefreshCw class="size-4" /> Recalcular con
                        Reportería</DropdownMenuItem
                    >
                    <DropdownMenuItem as-child
                        ><Link
                            href="/okr/history"
                            class="flex w-full items-center gap-2"
                            ><History class="size-4" /> Histórico</Link
                        ></DropdownMenuItem
                    >
                    <template
                        v-if="
                            canManage &&
                            objective.lifecycle_status !== 'cancelled'
                        "
                    >
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            class="text-danger focus:text-danger"
                            @click="emit('destroy')"
                            ><Trash2 class="size-4" /> Eliminar
                            OKR</DropdownMenuItem
                        >
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </template>
    </AppPageHeader>
</template>
