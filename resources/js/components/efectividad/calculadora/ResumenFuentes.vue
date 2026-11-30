<script setup lang="ts">
/**
 * ResumenFuentes — resumen de los archivos cargados en la calculadora:
 * archivos rechazados, cobertura del historial de ingresos, sucursales y rutas
 * detectadas, y la lista de archivos (tipo, fechas, registros, tamaño) con
 * botón para quitar cada uno.
 *
 * Se usa en pages/EfectividadCobranza/Index, dentro del paso 2.
 *
 * Props:
 * - resumen: carteras, ingresos y sucursales detectadas en la sesión.
 * - rechazados: archivos que no se pudieron usar, con el motivo.
 * - ocupado: hay una operación en curso (deshabilita los botones de quitar).
 * - inicioPeriodo: primer día del periodo del corte elegido.
 * - tamanos: tamaño en bytes de cada archivo subido en esta pantalla, por nombre
 *   (opcional; el servidor no lo devuelve).
 *
 * Emits:
 * - quitar: se pidió quitar un archivo (id del archivo).
 */
import {
    CircleAlert,
    History,
    Receipt,
    Trash2,
    Wallet,
    XCircle,
} from 'lucide-vue-next';
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { Rechazado, ResumenFuentes } from './types';
import { fmtFecha } from './types';

const props = defineProps<{
    resumen: ResumenFuentes;
    rechazados: Rechazado[];
    ocupado: boolean;
    /** Primer día del periodo del corte elegido (para saber si hay ingresos previos). */
    inicioPeriodo?: string | null;
    /** Tamaño (bytes) de cada archivo subido, por nombre. */
    tamanos?: Record<string, number>;
}>();

defineEmits<{ quitar: [string] }>();

/** Archivos cargados: primero las carteras, después los ingresos. */
const archivos = computed(() => [
    ...props.resumen.carteras,
    ...props.resumen.ingresos,
]);

/**
 * Cobertura de ingresos. El motor de cálculo reconoce anticipos y registra NO-CARTERA desde su
 * historial acumulado (_HIST_INGRESOS); aquí ese historial es la suma de los Excel de
 * Ingresos Cobranza cargados (una fecha la aporta un solo archivo: el más reciente).
 */
const historial = computed(() => {
    const ing = props.resumen.ingresos;

    if (!ing.length) {
        return null;
    }

    const desde = ing.map((i) => i.desde ?? '').sort()[0];
    const hasta = ing
        .map((i) => i.hasta ?? '')
        .sort()
        .reverse()[0];
    const inicioSemana = props.inicioPeriodo ?? null;

    return {
        desde,
        hasta,
        previo: inicioSemana ? desde < inicioSemana : false,
        archivos: ing.length,
    };
});

/** Formatea un conteo con separadores es-MX; '—' si no hay valor. */
const n = (v: number | null | undefined) =>
    v === null || v === undefined ? '—' : v.toLocaleString('es-MX');

/** Tamaño legible del archivo (KB o MB); null si no se conoce. */
function tamano(nombre: string): string | null {
    const bytes = props.tamanos?.[nombre];

    if (bytes === undefined) {
        return null;
    }

    return bytes < 1024 * 1024
        ? `${Math.max(1, Math.round(bytes / 1024)).toLocaleString('es-MX')} KB`
        : `${(bytes / (1024 * 1024)).toLocaleString('es-MX', { maximumFractionDigits: 1 })} MB`;
}
</script>

<template>
    <div class="space-y-4">
        <!-- Archivos rechazados -->
        <div
            v-if="rechazados.length"
            class="app-banner app-banner-danger"
            role="alert"
        >
            <CircleAlert aria-hidden="true" />
            <div class="min-w-0">
                <p class="font-medium">
                    {{
                        rechazados.length === 1
                            ? 'Un archivo no se pudo usar'
                            : `${rechazados.length} archivos no se pudieron usar`
                    }}
                </p>
                <ul class="mt-1 space-y-1">
                    <li
                        v-for="r in rechazados"
                        :key="r.nombre"
                        class="flex gap-2"
                    >
                        <XCircle
                            class="mt-0.5 size-3.5 shrink-0 text-danger"
                            aria-hidden="true"
                        />
                        <span class="min-w-0 break-words"
                            ><b class="font-medium">{{ r.nombre }}</b> —
                            {{ r.error }}</span
                        >
                    </li>
                </ul>
            </div>
        </div>

        <!-- Cobertura del historial de ingresos (verde si incluye semanas previas) -->
        <div
            v-if="historial"
            class="app-banner"
            :class="
                historial.previo ? 'app-banner-success' : 'app-banner-warning'
            "
        >
            <History aria-hidden="true" />
            <div class="min-w-0">
                <p class="font-medium">
                    Ingresos cargados: del {{ fmtFecha(historial.desde) }} al
                    {{ fmtFecha(historial.hasta) }} ({{
                        historial.archivos
                    }}
                    archivo{{ historial.archivos === 1 ? '' : 's' }})
                </p>
                <p class="mt-0.5 text-muted-foreground">
                    <template v-if="historial.previo">
                        Incluye ingresos anteriores a la semana: se reconocen
                        anticipos y se auditan los pagos de contratos sin
                        cartera.
                    </template>
                    <template v-else>
                        Solo hay ingresos de la semana. Para reconocer anticipos
                        y auditar los pagos de contratos sin cartera
                        (NO-CARTERA), agrega también el Excel de Ingresos
                        Cobranza de las semanas anteriores. Si un día aparece en
                        dos archivos, se usa el más reciente: no se duplican
                        movimientos.
                    </template>
                </p>
            </div>
        </div>

        <!-- Sucursales y rutas detectadas (aviso si no están en el catálogo) -->
        <div v-if="resumen.sucursales?.length">
            <h3 class="text-[13px] font-medium text-foreground">
                Sucursales detectadas
            </h3>
            <ul
                class="mt-2 grid gap-x-6 gap-y-2 sm:grid-cols-2 lg:grid-cols-3"
                aria-label="Sucursales y rutas detectadas"
            >
                <li
                    v-for="s in resumen.sucursales"
                    :key="s.sucursal"
                    class="min-w-0"
                >
                    <p
                        class="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm font-medium text-foreground"
                    >
                        {{
                            s.en_catalogo
                                ? `Sucursal ${s.sucursal}`
                                : s.sucursal
                        }}
                        <span class="font-normal text-muted-foreground"
                            >· {{ s.rutas.length }} ruta{{
                                s.rutas.length === 1 ? '' : 's'
                            }}</span
                        >
                        <Badge v-if="!s.en_catalogo" variant="warning"
                            >Fuera del catálogo</Badge
                        >
                    </p>
                    <p class="text-xs break-words text-muted-foreground">
                        {{ s.rutas.join(', ') }}
                    </p>
                </li>
            </ul>
        </div>

        <!-- Lista de archivos cargados -->
        <div v-if="archivos.length">
            <h3 class="text-[13px] font-medium text-foreground">
                Archivos cargados
                <span class="font-normal text-muted-foreground tabular-nums"
                    >· {{ archivos.length }}</span
                >
            </h3>
            <ul class="mt-2 divide-y divide-border border-y border-border">
                <li
                    v-for="a in archivos"
                    :key="a.id"
                    class="flex min-h-12 items-center gap-3 py-2"
                >
                    <span
                        class="grid size-8 shrink-0 place-items-center rounded-md bg-muted text-muted-foreground"
                        aria-hidden="true"
                    >
                        <Receipt v-if="a.tipo === 'ingresos'" class="size-4" />
                        <Wallet v-else class="size-4" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate text-sm text-foreground"
                            :title="a.nombre"
                        >
                            {{ a.nombre }}
                        </p>
                        <p
                            class="flex flex-wrap items-center gap-x-1.5 text-xs text-muted-foreground tabular-nums"
                        >
                            <span>{{
                                a.tipo === 'cartera' ? 'Cartera' : 'Ingresos'
                            }}</span>
                            <span aria-hidden="true">·</span>
                            <span class="whitespace-nowrap">{{
                                a.tipo === 'cartera'
                                    ? fmtFecha(a.fecha)
                                    : `${fmtFecha(a.desde)} – ${fmtFecha(a.hasta)}`
                            }}</span>
                            <span aria-hidden="true">·</span>
                            <span class="whitespace-nowrap"
                                >{{ n(a.resumen.registros) }} registros</span
                            >
                            <template v-if="tamano(a.nombre)">
                                <span aria-hidden="true">·</span>
                                <span class="whitespace-nowrap">{{
                                    tamano(a.nombre)
                                }}</span>
                            </template>
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        class="shrink-0 text-muted-foreground hover:text-danger"
                        :disabled="ocupado"
                        :aria-label="`Quitar ${a.nombre}`"
                        :title="`Quitar ${a.nombre}`"
                        @click="$emit('quitar', a.id)"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                    </Button>
                </li>
            </ul>
        </div>
    </div>
</template>
