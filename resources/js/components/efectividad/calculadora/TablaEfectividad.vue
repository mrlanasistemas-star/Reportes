<script setup lang="ts">
/**
 * TablaEfectividad — tabla de efectividad de cobranza agrupada por
 * Sucursal → Ruta → Promotor, con columnas por tramo (Sano, Vigente con
 * atraso, Vencida), cobranza total, % de efectividad y mora.
 *
 * Se usa en ResultadoEfectividad, dentro de su sección (sin borde propio).
 * Encabezados y primera columna fijos al desplazarse; el GRAN TOTAL queda fijo
 * abajo. Los porcentajes sin base (Sano por cobrar en cero) se muestran
 * atenuados como "—". La efectividad lleva color de semáforo y su nivel en
 * texto para lectores de pantalla.
 *
 * Props:
 * - filas: filas de promotores, subtotales y gran total, en el orden del cálculo.
 */
import { computed } from 'vue';
import type { FilaEfectividad } from './types';
import {
    colorMora,
    fmtMoney,
    fmtPct,
    nivelSemaforo,
    semaforo,
    TEXTO_SEMAFORO,
    tienePct,
} from './types';

const props = defineProps<{ filas: FilaEfectividad[] }>();

/** Campos numéricos de una fila que se pintan como columnas. */
type CampoNumerico =
    | 'sano_pc'
    | 'sano_cob'
    | 'sano_pct'
    | 'atraso_pc'
    | 'atraso_cob'
    | 'atraso_pct'
    | 'vencido_pc'
    | 'vencido_cob'
    | 'vencido_pct'
    | 'cobranza_total'
    | 'pct_total'
    | 'mora';

/** Definición de una columna: campo, tipo de formato y si inicia grupo. */
type Columna = {
    campo: CampoNumerico;
    tipo: 'money' | 'pct' | 'efectividad' | 'mora';
    /** Primera columna de su grupo (lleva separador a la izquierda). */
    inicio?: boolean;
};

/** Grupos de la primera fila de encabezados, con su ancho (colspan). */
const GRUPOS = [
    { titulo: 'Sano', span: 3 },
    { titulo: 'Vigente con atraso', span: 3 },
    { titulo: 'Vencida', span: 3 },
    { titulo: 'Cobranza total', span: 2 },
];

/** Segunda fila de encabezados (Mora no aparece: ocupa dos filas). */
const SUBENCABEZADOS = [
    'Por cobrar',
    'Cobrado',
    '% Aporte',
    'Por cobrar',
    'Cobrado',
    '% Aporte',
    'Por cobrar',
    'Cobrado',
    '% Aporte',
    'Cobrado',
    '% Efectividad',
];

/** Columnas numéricas en el orden en que se muestran. */
const COLUMNAS: Columna[] = [
    { campo: 'sano_pc', tipo: 'money', inicio: true },
    { campo: 'sano_cob', tipo: 'money' },
    { campo: 'sano_pct', tipo: 'pct' },
    { campo: 'atraso_pc', tipo: 'money', inicio: true },
    { campo: 'atraso_cob', tipo: 'money' },
    { campo: 'atraso_pct', tipo: 'pct' },
    { campo: 'vencido_pc', tipo: 'money', inicio: true },
    { campo: 'vencido_cob', tipo: 'money' },
    { campo: 'vencido_pct', tipo: 'pct' },
    { campo: 'cobranza_total', tipo: 'money', inicio: true },
    { campo: 'pct_total', tipo: 'efectividad' },
    { campo: 'mora', tipo: 'mora', inicio: true },
];

/** Columnas totales de la tabla (numéricas + Ruta / Promotor), para los colspan. */
const TOTAL_COLUMNAS = COLUMNAS.length + 1;

/** Filas con encabezados intercalados: Sucursal → Ruta → promotores. */
const renglones = computed(() => {
    const out: Array<{
        k: string;
        sucursal?: string;
        oficina?: string;
        fila?: FilaEfectividad;
    }> = [];
    let sucursalActual: string | null | undefined;
    let actual: string | null = null;
    props.filas.forEach((f, i) => {
        if (
            f.tipo === 'promotor' &&
            f.sucursal &&
            f.sucursal !== sucursalActual
        ) {
            sucursalActual = f.sucursal;
            actual = null;
            out.push({ k: `s${i}`, sucursal: f.sucursal });
        }

        if (f.tipo === 'promotor' && f.oficina !== actual) {
            actual = f.oficina;
            out.push({ k: `o${i}`, oficina: f.oficina_titulo ?? '' });
        }

        out.push({ k: `f${i}`, fila: f });
    });

    return out;
});

/** Valor crudo de una columna en una fila. */
const valor = (f: FilaEfectividad, c: Columna) => f[c.campo];

/** Texto de la celda: porcentaje (o "—" sin base) o importe en pesos. */
function texto(f: FilaEfectividad, c: Columna): string {
    const v = valor(f, c);

    return c.tipo === 'pct' || c.tipo === 'efectividad'
        ? fmtPct(v)
        : fmtMoney(v ?? 0);
}

/**
 * Clases de una celda: separador de grupo, atenuado sin base, semáforo en la
 * efectividad, color de mora e importes negativos en rojo (no en el GRAN TOTAL).
 */
function claseCelda(f: FilaEfectividad, c: Columna): string {
    const v = valor(f, c);
    const clases: string[] = [];
    const granTotal = f.tipo === 'gran_total';

    if (c.inicio) {
        clases.push('border-l border-l-border');
    }

    if (c.tipo === 'pct' || c.tipo === 'efectividad') {
        if (!tienePct(v)) {
            clases.push('text-muted-foreground');
        } else if (c.tipo === 'efectividad') {
            clases.push('font-semibold');

            if (!granTotal) {
                clases.push(semaforo(f));
            }
        }
    } else if (c.tipo === 'mora') {
        if (!granTotal) {
            clases.push(colorMora(v ?? 0));
        }
    } else if ((v ?? 0) < 0 && !granTotal) {
        clases.push('text-danger');
    }

    return clases.join(' ');
}

/** Tooltip de la celda: explica el "—" cuando el porcentaje no tiene base. */
function titulo(f: FilaEfectividad, c: Columna): string | undefined {
    return (c.tipo === 'pct' || c.tipo === 'efectividad') &&
        !tienePct(valor(f, c))
        ? 'Sin base: Sano por cobrar en cero'
        : undefined;
}

/** Peso de letra y fondo de la fila según su tipo (promotor, subtotales, gran total). */
function claseFila(f: FilaEfectividad): string {
    switch (f.tipo) {
        case 'subtotal':
            return 'font-medium hover:bg-transparent';
        case 'subtotal_sucursal':
            return 'bg-muted font-semibold hover:bg-muted';
        case 'gran_total':
            return 'font-semibold hover:bg-transparent';
        default:
            return 'group';
    }
}

/**
 * Fondo opaco de las celdas fijas (primera columna y GRAN TOTAL): igual al de
 * su fila (también el peso de letra: un <th> es negrita por defecto). En promotores el hover se pinta con una sombra interior para no
 * volver transparente la celda fija (bg-hover es translúcido en oscuro).
 */
function fondoFijo(f: FilaEfectividad): string {
    switch (f.tipo) {
        case 'subtotal_sucursal':
        case 'gran_total':
            return 'bg-muted font-semibold';
        case 'subtotal':
            return 'bg-card font-medium';
        default:
            return 'bg-card font-normal group-hover:shadow-[inset_0_0_0_999px_var(--hover)]';
    }
}

/** Texto para lectores de pantalla con el nivel del semáforo (el color no es la única señal). */
function nivelTexto(f: FilaEfectividad, c: Columna): string | null {
    if (c.tipo !== 'efectividad' || f.tipo === 'gran_total') {
        return null;
    }

    const nivel = nivelSemaforo(f);

    return nivel ? TEXTO_SEMAFORO[nivel] : null;
}
</script>

<template>
    <div
        class="app-table-content max-h-[72vh] overflow-y-auto"
        role="region"
        aria-label="Tabla de efectividad por sucursal, ruta y promotor"
        tabindex="0"
    >
        <table
            class="app-table min-w-[1180px] border-separate border-spacing-0 text-[13px]"
        >
            <!-- Encabezados en dos niveles: grupos por tramo y subcolumnas -->
            <thead>
                <tr>
                    <th
                        rowspan="2"
                        scope="col"
                        class="sticky top-0 left-0 z-30 h-auto min-w-[11rem] border-r bg-muted px-3 text-left sm:min-w-[14rem]"
                    >
                        Ruta / promotor
                    </th>
                    <th
                        v-for="g in GRUPOS"
                        :key="g.titulo"
                        :colspan="g.span"
                        scope="colgroup"
                        class="sticky top-0 z-20 h-9 border-l bg-muted px-3 text-center font-semibold text-foreground"
                    >
                        {{ g.titulo }}
                    </th>
                    <th
                        rowspan="2"
                        scope="col"
                        class="sticky top-0 z-20 h-auto border-l bg-muted px-3 text-right font-semibold text-foreground"
                    >
                        Mora
                    </th>
                </tr>
                <tr>
                    <th
                        v-for="(s, i) in SUBENCABEZADOS"
                        :key="i"
                        scope="col"
                        class="sticky top-9 z-20 h-8 bg-muted px-3 text-right"
                        :class="COLUMNAS[i]?.inicio ? 'border-l' : ''"
                    >
                        {{ s }}
                    </th>
                </tr>
            </thead>
            <!-- Cuerpo: encabezado de sucursal, encabezado de ruta o fila de datos -->
            <tbody>
                <template v-for="r in renglones" :key="r.k">
                    <tr
                        v-if="r.sucursal !== undefined"
                        class="hover:bg-transparent"
                    >
                        <td
                            :colspan="TOTAL_COLUMNAS"
                            class="h-auto bg-card p-0 pt-3"
                        >
                            <div
                                class="sticky left-0 w-max px-3 pb-1.5 text-[13px] font-semibold text-foreground"
                            >
                                Sucursal {{ r.sucursal }}
                            </div>
                        </td>
                    </tr>
                    <tr
                        v-else-if="r.oficina !== undefined"
                        class="hover:bg-transparent"
                    >
                        <td
                            :colspan="TOTAL_COLUMNAS"
                            class="h-auto bg-card p-0"
                        >
                            <div
                                class="sticky left-0 w-max px-3 py-1.5 text-xs text-muted-foreground"
                            >
                                Ruta ·
                                <span class="font-medium text-foreground">{{
                                    r.oficina
                                }}</span>
                            </div>
                        </td>
                    </tr>
                    <tr
                        v-else-if="r.fila"
                        class="text-right"
                        :class="claseFila(r.fila)"
                    >
                        <th
                            scope="row"
                            class="sticky left-0 z-10 h-9 max-w-[18rem] truncate border-r border-b px-3 py-1.5 text-left transition-[box-shadow] duration-150"
                            :class="[
                                fondoFijo(r.fila),
                                r.fila.tipo === 'gran_total'
                                    ? 'bottom-0 z-20 border-t border-t-foreground/20'
                                    : '',
                                r.fila.tipo === 'promotor' ? 'pl-6' : '',
                            ]"
                            :title="r.fila.promotor"
                        >
                            {{ r.fila.promotor }}
                        </th>
                        <td
                            v-for="c in COLUMNAS"
                            :key="c.campo"
                            class="h-9 px-3 py-1.5 whitespace-nowrap"
                            :class="[
                                claseCelda(r.fila, c),
                                r.fila.tipo === 'gran_total'
                                    ? 'sticky bottom-0 z-10 border-t border-t-foreground/20 bg-muted'
                                    : '',
                            ]"
                            :title="titulo(r.fila, c)"
                        >
                            {{ texto(r.fila, c)
                            }}<span
                                v-if="nivelTexto(r.fila, c)"
                                class="sr-only"
                            >
                                ({{ nivelTexto(r.fila, c) }})</span
                            >
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
    </div>
</template>
