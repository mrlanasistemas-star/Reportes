/**
 * Utilidades del Análisis de Pareto: formato por unidad, opciones de la gráfica
 * clásica (barras ordenadas + línea acumulada + referencia del 80 % + marca del
 * corte) y composición del PNG descargable con su encabezado de contexto.
 *
 * Puras salvo `composeChartPng` (usa canvas del navegador).
 */
import { money, moneyCompact, num } from '@/lib/format';
import type { Pareto, ParetoUnit } from '@/types/pareto';

/** Valor completo según la unidad ($1,234.56 o 1,234). */
export function formatParetoValue(unit: ParetoUnit, v: number): string {
    return unit === 'money' ? money(v) : num(v);
}

/** Valor compacto para ejes ($1.2M o 1,234). */
export function formatParetoCompact(unit: ParetoUnit, v: number): string {
    return unit === 'money' ? moneyCompact(v) : num(Math.round(v));
}

/**
 * Porcentaje para mostrar: dos decimales como máximo, solo cuando los hay
 * («20 %», «88.89 %»). El corte NUNCA se decide con este valor redondeado.
 */
export function formatShare(v: number): string {
    const rounded = Math.round(v * 100) / 100;

    return `${rounded.toLocaleString('es-MX', { maximumFractionDigits: 2 })} %`;
}

export type ParetoChartColors = {
    /** Grupo que alcanza el 80 % (verde corporativo). */
    group: string;
    /** Resto (azul corporativo). */
    rest: string;
    /** Línea de participación acumulada. */
    line: string;
    /** Referencias (80 % y corte). */
    reference: string;
    /** Texto de las etiquetas de referencia. */
    referenceText: string;
};

export type ParetoChartInput = {
    pareto: Pareto;
    unit: ParetoUnit;
    seriesName: string;
    colors: ParetoChartColors;
    threshold?: number;
    /** Nombre de la categoría del corte en la etiqueta («Corte»). */
    cutLabel?: string;
    /** Clic en una barra (posición 0-based en items). */
    onSelect?: (index: number) => void;
    chartId?: string;
};

/** Recorta nombres largos del eje X sin perder el completo del tooltip. */
export function shortLabel(label: string, max = 16): string {
    return label.length > max ? `${label.slice(0, max - 1)}…` : label;
}

/**
 * Opciones de ApexCharts del diagrama de Pareto (pásalas después por
 * `themedChartOptions`). Barras: valor de cada categoría, ordenadas de mayor a
 * menor, con el grupo del 80 % en verde y el resto en azul. Línea: acumulado
 * en el eje derecho de 0 a 100 %. Línea horizontal en el 80 % y vertical en la
 * categoría del corte.
 */
export function buildParetoChartOptions(
    input: ParetoChartInput,
): Record<string, any> {
    const { pareto, unit, colors } = input;
    const threshold = input.threshold ?? 80;
    const items = pareto.items;
    const cut =
        pareto.cut_position !== null ? items[pareto.cut_position - 1] : null;

    return {
        chart: {
            id: input.chartId,
            type: 'line',
            toolbar: { show: false },
            zoom: { enabled: false },
            parentHeightOffset: 0,
            events: input.onSelect
                ? {
                      dataPointSelection: (
                          _e: unknown,
                          _ctx: unknown,
                          cfg: { dataPointIndex: number },
                      ) => {
                          if (cfg.dataPointIndex >= 0) {
                              input.onSelect?.(cfg.dataPointIndex);
                          }
                      },
                  }
                : {},
        },
        // Las barras usan el color de cada punto (fillColor); `colors` solo
        // da el color de la línea y la leyenda.
        colors: [colors.group, colors.line],
        stroke: { width: [0, 2.5], curve: 'straight' },
        markers: { size: [0, 3.5], strokeWidth: 2, hover: { size: 5 } },
        plotOptions: {
            bar: {
                columnWidth: items.length > 20 ? '78%' : '58%',
                borderRadius: 3,
                borderRadiusApplication: 'end',
            },
        },
        dataLabels: { enabled: false },
        legend: { show: false },
        grid: {
            strokeDashArray: 0,
            xaxis: { lines: { show: false } },
            padding: { left: 8, right: 8 },
        },
        states: {
            hover: { filter: { type: 'darken', value: 0.92 } },
            active: { filter: { type: 'none' } },
        },
        xaxis: {
            // Ambas series llevan {x, y} (las barras necesitan fillColor por punto):
            // eje de categorías explícito para que ApexCharts no intente leer fechas.
            type: 'category',
            tickPlacement: 'on',
            labels: {
                rotate: -45,
                rotateAlways: items.length > 8,
                hideOverlappingLabels: false,
                trim: false,
                style: { fontSize: '10.5px' },
            },
            axisTicks: { show: false },
            tooltip: { enabled: false },
        },
        yaxis: [
            {
                seriesName: input.seriesName,
                min: 0,
                forceNiceScale: true,
                labels: {
                    formatter: (v: number) => formatParetoCompact(unit, v),
                    style: { fontSize: '10.5px' },
                },
            },
            {
                seriesName: '% acumulado',
                opposite: true,
                min: 0,
                max: 100,
                tickAmount: 5,
                labels: {
                    formatter: (v: number) => `${Math.round(v)} %`,
                    style: { fontSize: '10.5px' },
                },
            },
        ],
        annotations: {
            yaxis: [
                {
                    y: threshold,
                    yAxisIndex: 1,
                    borderColor: colors.reference,
                    strokeDashArray: 4,
                    label: {
                        text: `${threshold} %`,
                        position: 'left',
                        textAnchor: 'start',
                        borderWidth: 0,
                        offsetX: 4,
                        style: {
                            background: 'transparent',
                            color: colors.referenceText,
                            fontSize: '10.5px',
                            fontWeight: 600,
                        },
                    },
                },
            ],
            xaxis: cut
                ? [
                      {
                          x: shortLabel(cut.label),
                          borderColor: colors.reference,
                          strokeDashArray: 4,
                          label: {
                              text: input.cutLabel ?? 'Corte',
                              orientation: 'horizontal',
                              borderWidth: 0,
                              offsetY: -6,
                              style: {
                                  background: 'transparent',
                                  color: colors.referenceText,
                                  fontSize: '10.5px',
                                  fontWeight: 600,
                              },
                          },
                      },
                  ]
                : [],
        },
        tooltip: {
            shared: true,
            intersect: false,
            followCursor: false,
            x: {
                formatter: (_v: unknown, o: { dataPointIndex: number }) => {
                    const item = items[o?.dataPointIndex ?? -1];

                    return item ? `${item.position}. ${item.label}` : '';
                },
            },
            y: {
                formatter: (
                    v: number,
                    o: { seriesIndex: number; dataPointIndex: number },
                ) => {
                    const item = items[o?.dataPointIndex ?? -1];

                    if (!item) {
                        return '';
                    }

                    return o.seriesIndex === 0
                        ? `${formatParetoValue(unit, item.value)} · ${formatShare(item.share)}`
                        : formatShare(item.cumulative);
                },
            },
        },
    };
}

/** Series de la gráfica: barras con color por punto y la línea acumulada. */
export function buildParetoSeries(
    pareto: Pareto,
    seriesName: string,
    colors: Pick<ParetoChartColors, 'group' | 'rest'>,
): any[] {
    return [
        {
            name: seriesName,
            type: 'column',
            data: pareto.items.map((i) => ({
                x: shortLabel(i.label),
                y: i.value,
                fillColor: i.in_group ? colors.group : colors.rest,
            })),
        },
        {
            name: '% acumulado',
            type: 'line',
            data: pareto.items.map((i) => ({
                x: shortLabel(i.label),
                y: Number(i.cumulative.toFixed(4)),
            })),
        },
    ];
}

/** Logo corporativo MR LANA (servido desde public/). */
const LOGO_SRC = '/logo-mr-lana.png';

/** Carga una imagen; resuelve `null` si falla (no debe romper la descarga). */
function loadImage(src: string): Promise<HTMLImageElement | null> {
    return new Promise((resolve) => {
        const el = new Image();
        el.onload = () => resolve(el);
        el.onerror = () => resolve(null);
        el.src = src;
    });
}

/**
 * PNG final: encabezado de marca (logo MR LANA grande, franja de color, título
 * y contexto de filtros/periodo/universo) sobre el fondo de la tarjeta, una
 * línea divisoria y la gráfica debajo. Devuelve un data URL.
 */
export async function composeChartPng(
    chartUri: string,
    header: { title: string; lines: string[] },
    theme: {
        background: string;
        foreground: string;
        muted: string;
        accent: string;
        border: string;
    },
): Promise<string> {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
        const el = new Image();
        el.onload = () => resolve(el);
        el.onerror = () => reject(new Error('No se pudo leer la gráfica.'));
        el.src = chartUri;
    });

    const logo = await loadImage(LOGO_SRC);

    const scale = img.naturalWidth > 1600 ? 2 : 1;
    const pad = 28 * scale;
    const accentW = 6 * scale;
    const contentX = accentW + pad;
    const logoH = 44 * scale;
    const gapLogoTitle = 20 * scale;
    const titleSize = 21 * scale;
    const gapTitleLines = 12 * scale;
    const lineSize = 13 * scale;
    const lineStep = lineSize + 8 * scale;

    const hasLogo = !!(logo && logo.naturalWidth > 0 && logo.naturalHeight > 0);
    const headerHeight =
        pad +
        (hasLogo ? logoH + gapLogoTitle : 0) +
        titleSize +
        gapTitleLines +
        Math.max(0, header.lines.length) * lineStep +
        pad;

    const canvas = document.createElement('canvas');
    canvas.width = img.naturalWidth;
    canvas.height = img.naturalHeight + headerHeight + pad;
    const ctx = canvas.getContext('2d');

    if (!ctx) {
        return chartUri;
    }

    const family =
        "'Instrument Sans', ui-sans-serif, system-ui, -apple-system, sans-serif";

    // Fondo de la tarjeta.
    ctx.fillStyle = theme.background;
    ctx.fillRect(0, 0, canvas.width, canvas.height);

    // Franja de color de marca a la izquierda del encabezado.
    ctx.fillStyle = theme.accent;
    ctx.fillRect(0, 0, accentW, headerHeight);

    let cursorY = pad;

    // Logo MR LANA grande, arriba a la izquierda, sin deformarlo.
    if (hasLogo) {
        const logoW = (logo!.naturalWidth / logo!.naturalHeight) * logoH;
        const maxW = canvas.width - contentX - pad;
        const drawW = Math.min(logoW, maxW);
        const drawH = (logo!.naturalHeight / logo!.naturalWidth) * drawW;
        ctx.drawImage(logo!, contentX, cursorY, drawW, drawH);
        cursorY += logoH + gapLogoTitle;
    }

    // Título.
    ctx.textBaseline = 'top';
    ctx.fillStyle = theme.foreground;
    ctx.font = `700 ${titleSize}px ${family}`;
    ctx.fillText(header.title, contentX, cursorY);
    cursorY += titleSize + gapTitleLines;

    // Líneas de contexto.
    ctx.fillStyle = theme.muted;
    ctx.font = `400 ${lineSize}px ${family}`;
    header.lines.forEach((line, i) => {
        ctx.fillText(line, contentX, cursorY + i * lineStep);
    });

    // Línea divisoria entre encabezado y gráfica.
    ctx.strokeStyle = theme.border;
    ctx.lineWidth = Math.max(1, scale);
    ctx.beginPath();
    ctx.moveTo(contentX, headerHeight - 0.5);
    ctx.lineTo(canvas.width - pad, headerHeight - 0.5);
    ctx.stroke();

    ctx.drawImage(img, 0, headerHeight);

    return canvas.toDataURL('image/png');
}
