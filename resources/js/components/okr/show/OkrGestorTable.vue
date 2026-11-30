<script setup lang="ts">
/**
 * OkrGestorTable — sección "Seguimiento por gestor" del OKR de sucursal en
 * pages/Okr/Show (15-oct-2026): una fila por cada OKR individual ligado, con
 * su puesto, estado, base, meta, incrementos, cumplimiento, semáforo y
 * acciones por persona. Un borrador muestra exactamente qué le falta (nunca
 * un mensaje confuso). Encima muestra, por KPI, la meta de sucursal contra la
 * suma de metas y reales individuales.
 *
 * Props:
 * - tracking: OKR individuales ligados (uno por gestor).
 * - contributions: comparación por KPI entre sucursal y suma individual.
 * - currentWeek / durationWeeks: semana actual y duración del plazo.
 * - canUpdate: permite configurar o editar los KR de borradores.
 *
 * Emits:
 * - configure(row): configurar/editar los KR del OKR individual.
 */
import { Link, router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ChevronRight,
    Eye,
    FileSignature,
    FolderOpen,
    History,
    MoreHorizontal,
    Settings2,
    ShieldAlert,
} from 'lucide-vue-next';
import OkrStatusBadge from '@/components/okr/OkrStatusBadge.vue';
import { initialsOf } from '@/components/okr/wizard/okrWizard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatByUnit } from '@/lib/okrFormat';

defineProps<{
    tracking: any[];
    contributions: any[];
    currentWeek: number;
    durationWeeks: number;
    canUpdate: boolean;
}>();
const emit = defineEmits<{ configure: [row: any] }>();

/**
 * Formatea un incremento con signo: en pp si es porcentaje o con su unidad.
 * @param value incremento.
 * @param unit unidad del KPI.
 */
function signed(value: number | null, unit: string): string {
    if (value === null || value === undefined) {
        return '—';
    }

    return unit === 'percentage'
        ? `${value > 0 ? '+' : ''}${Number(value).toFixed(2)} pp`
        : `${value > 0 ? '+' : ''}${formatByUnit(value, unit)}`;
}

/**
 * Incremento alcanzado del KR: actual menos base; en flujo semanal la base se
 * prorratea a la última semana con dato real.
 * @param kr resultado clave del gestor.
 * @param currentWeek semana actual del OKR.
 * @param durationWeeks duración del OKR en semanas.
 * @returns el incremento o null sin datos.
 */
function achieved(
    kr: any,
    currentWeek: number,
    durationWeeks: number,
): number | null {
    if (kr.current_value === null || kr.baseline_value === null) {
        return null;
    }

    const weeklyFlow =
        kr.kpi.type === 'cumulative' && (kr.weekly_placement ?? []).length > 0;

    const lastWeek =
        [...(kr.history ?? [])]
            .reverse()
            .find((h: any) => h.actual_value !== null)?.week_number ??
        currentWeek;

    return weeklyFlow
        ? Number(kr.current_value) -
              Number(kr.baseline_value) *
                  Math.min(1, lastWeek / Math.max(1, durationWeeks))
        : Number(kr.current_value) - Number(kr.baseline_value);
}

/**
 * Navega al detalle del OKR individual, opcionalmente abriendo un panel.
 * @param row fila del gestor.
 * @param panel panel a abrir (letter, warning, documents, history).
 */
function goTo(row: any, panel?: string) {
    router.get(row.url + (panel ? `?panel=${panel}` : ''));
}
</script>

<template>
    <section data-tour="okr-gestores" class="app-section">
        <header
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-border px-5 py-3.5"
        >
            <div class="min-w-0">
                <div>
                    <h2 class="app-section-title">Seguimiento por gestor</h2>
                    <p
                        class="mt-0.5 text-[13px] leading-relaxed text-muted-foreground"
                    >
                        Cada gestor con su propia base, meta y colocación (del
                        mismo archivo de la sucursal).
                    </p>
                </div>
            </div>
            <Badge variant="muted" class="tabular-nums"
                >{{ tracking.length }} OKR individual(es)</Badge
            >
        </header>

        <!-- Meta de sucursal vs suma individual por KPI -->
        <div
            v-for="c in contributions"
            :key="c.kpi.id"
            class="app-banner mx-5 mt-4 text-[13px]"
            :class="
                c.distribution_mismatch
                    ? 'app-banner-warning'
                    : 'app-banner-success'
            "
        >
            <strong class="font-medium">{{ c.kpi.name }}:</strong> meta de
            sucursal {{ formatByUnit(c.branch_target, c.kpi.unit) }} · Σ metas
            individuales {{ formatByUnit(c.children_target_sum, c.kpi.unit) }} ·
            Σ real individual
            {{ formatByUnit(c.children_current_sum, c.kpi.unit) }}.
            <template v-if="c.distribution_mismatch">
                No necesitan coincidir: los gestores sin meta individual también
                aportan a la sucursal.</template
            >
        </div>

        <div
            class="app-table-content"
            :class="contributions.length ? 'mt-4 border-t border-border' : ''"
        >
            <table class="app-table min-w-[1080px] text-[13px]">
                <thead>
                    <tr>
                        <th>Gestor</th>
                        <th>Estado OKR</th>
                        <th class="text-right">Línea base</th>
                        <th class="text-right">Meta</th>
                        <th class="text-right">Inc. esperado</th>
                        <th class="text-right">Inc. alcanzado</th>
                        <th class="w-40">Cumplimiento</th>
                        <th>Semáforo</th>
                        <th class="text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="g in tracking" :key="g.id">
                        <!-- La fila completa es clicable con mouse; con teclado el acceso es el
                             nombre del gestor (enlace real) y el menú de acciones. -->
                        <tr
                            class="group cursor-pointer focus-within:bg-hover"
                            @click="goTo(g)"
                        >
                            <td>
                                <div class="flex items-center gap-2.5">
                                    <span
                                        class="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted text-[11px] font-semibold text-muted-foreground ring-1 ring-border"
                                        >{{ initialsOf(g.employee) }}</span
                                    >
                                    <div class="min-w-0">
                                        <Link
                                            :href="g.url"
                                            class="block truncate rounded-sm font-medium text-foreground group-hover:text-primary"
                                            :title="`Ver detalle de ${g.employee}`"
                                            @click.stop
                                            >{{ g.employee }}</Link
                                        >
                                        <p
                                            class="truncate text-xs text-muted-foreground"
                                        >
                                            {{
                                                g.position ??
                                                'Puesto no registrado'
                                            }}<span
                                                v-if="!g.employee_active"
                                                class="ml-1.5 rounded-sm bg-muted px-1 font-medium"
                                                >Baja</span
                                            >
                                        </p>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <OkrStatusBadge
                                    kind="lifecycle"
                                    :value="g.lifecycle_status"
                                />
                            </td>
                            <template v-if="g.key_results.length">
                                <td class="text-right tabular-nums">
                                    {{
                                        formatByUnit(
                                            g.key_results[0].baseline_value,
                                            g.key_results[0].kpi.unit,
                                        )
                                    }}
                                </td>
                                <td
                                    class="text-right font-semibold text-primary tabular-nums"
                                >
                                    {{
                                        formatByUnit(
                                            g.key_results[0].target_value,
                                            g.key_results[0].kpi.unit,
                                        )
                                    }}<span
                                        v-if="g.key_results.length > 1"
                                        class="block text-[11px] font-normal text-muted-foreground"
                                        >+{{
                                            g.key_results.length - 1
                                        }}
                                        KR</span
                                    >
                                </td>
                                <td class="text-right tabular-nums">
                                    {{
                                        signed(
                                            g.key_results[0].increment_target,
                                            g.key_results[0].kpi.unit,
                                        )
                                    }}
                                </td>
                                <td
                                    class="text-right font-medium"
                                    :class="
                                        (achieved(
                                            g.key_results[0],
                                            currentWeek,
                                            durationWeeks,
                                        ) ?? 0) >= 0
                                            ? 'text-success'
                                            : 'text-danger'
                                    "
                                >
                                    {{
                                        signed(
                                            achieved(
                                                g.key_results[0],
                                                currentWeek,
                                                durationWeeks,
                                            ),
                                            g.key_results[0].kpi.unit,
                                        )
                                    }}
                                </td>
                                <td>
                                    <div class="flex items-center gap-2">
                                        <div
                                            class="relative h-1.5 flex-1 overflow-hidden rounded-full bg-muted"
                                        >
                                            <div
                                                class="absolute inset-y-0 left-0 rounded-full bg-primary"
                                                :style="{
                                                    width: `${Math.max(0, Math.min(100, g.compliance ?? 0))}%`,
                                                }"
                                            />
                                        </div>
                                        <span
                                            class="w-10 text-right font-medium"
                                            >{{
                                                g.lifecycle_status === 'draft'
                                                    ? '—'
                                                    : `${Math.round(g.compliance ?? 0)}%`
                                            }}</span
                                        >
                                    </div>
                                </td>
                                <td>
                                    <OkrStatusBadge
                                        v-if="g.health_status"
                                        kind="health"
                                        :value="g.health_status"
                                    /><Badge v-else variant="muted"
                                        >Pendiente</Badge
                                    >
                                </td>
                            </template>
                            <td v-else colspan="6" class="px-2 py-3">
                                <Badge variant="warning"
                                    ><AlertTriangle aria-hidden="true" /> Sin
                                    Key Results — configúralos para poder
                                    activarlo</Badge
                                >
                            </td>
                            <td class="text-right" @click.stop>
                                <div
                                    class="flex items-center justify-end gap-1.5"
                                >
                                    <Button
                                        v-if="
                                            !g.key_results.length &&
                                            canUpdate &&
                                            g.lifecycle_status === 'draft'
                                        "
                                        size="sm"
                                        @click="emit('configure', g)"
                                        ><Settings2 aria-hidden="true" />
                                        Configurar KR</Button
                                    >
                                    <span
                                        v-if="g.letter"
                                        class="hidden rounded-sm border border-success-border bg-success-soft px-1.5 py-0.5 text-xs font-medium text-success xl:inline"
                                        :title="g.letter.folio"
                                        >Carta
                                        {{
                                            g.letter.is_signed
                                                ? 'firmada'
                                                : 'emitida'
                                        }}</span
                                    >
                                    <span
                                        v-if="g.warnings_count"
                                        class="rounded-sm border border-danger-border bg-danger-soft px-1.5 py-0.5 text-xs font-medium text-danger"
                                        >{{ g.warnings_count }} warning(s)</span
                                    >
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                class="size-8"
                                                :aria-label="`Acciones de ${g.employee}`"
                                                ><MoreHorizontal class="size-4"
                                            /></Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            align="end"
                                            class="w-56"
                                        >
                                            <DropdownMenuItem @click="goTo(g)"
                                                ><Eye class="size-4" /> Ver
                                                detalle</DropdownMenuItem
                                            >
                                            <DropdownMenuItem
                                                v-if="
                                                    canUpdate &&
                                                    g.lifecycle_status ===
                                                        'draft'
                                                "
                                                @click="emit('configure', g)"
                                                ><Settings2 class="size-4" />
                                                {{
                                                    g.key_results.length
                                                        ? 'Editar metas'
                                                        : 'Configurar KR'
                                                }}</DropdownMenuItem
                                            >
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                @click="goTo(g, 'letter')"
                                                ><FileSignature
                                                    class="size-4"
                                                />
                                                Revisar Carta
                                                Compromiso</DropdownMenuItem
                                            >
                                            <DropdownMenuItem
                                                @click="goTo(g, 'warning')"
                                                ><ShieldAlert class="size-4" />
                                                Warnings</DropdownMenuItem
                                            >
                                            <DropdownMenuItem
                                                @click="goTo(g, 'documents')"
                                                ><FolderOpen class="size-4" />
                                                Evidencias</DropdownMenuItem
                                            >
                                            <DropdownMenuItem
                                                @click="goTo(g, 'history')"
                                                ><History class="size-4" />
                                                Histórico
                                                semanal</DropdownMenuItem
                                            >
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                    <Link
                                        :href="g.url"
                                        class="hidden text-muted-foreground transition-transform duration-150 group-hover:translate-x-0.5 sm:inline"
                                        tabindex="-1"
                                        aria-hidden="true"
                                        ><ChevronRight class="size-4"
                                    /></Link>
                                </div>
                            </td>
                        </tr>
                        <!-- Pendientes para activar el OKR individual -->
                        <tr
                            v-if="g.issues?.length && g.key_results.length"
                            class="bg-warning-soft hover:bg-warning-soft"
                        >
                            <td
                                colspan="9"
                                class="h-auto py-2 text-xs text-warning"
                            >
                                <AlertTriangle class="mr-1 inline size-3.5" />
                                Para activarlo falta: {{ g.issues.join(' · ') }}
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>
</template>
