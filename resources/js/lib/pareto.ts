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
    /** Banda clara detrás del grupo del 80 % (opcional). */
    band?: string;
    /** Relleno de los puntos del acumulado (opcional). */
    markerFill?: string;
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
        markers: {
            size: [0, 4],
            strokeWidth: 2,
            strokeColors: colors.line,
            colors: colors.markerFill ? [colors.markerFill] : undefined,
            hover: { size: 6 },
        },
        plotOptions: {
            bar: {
                columnWidth: items.length > 20 ? '78%' : '58%',
                borderRadius: 4,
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
                      ...(colors.band && items.length > 0
                          ? [
                                {
                                    x: shortLabel(items[0].label),
                                    x2: shortLabel(cut.label),
                                    fillColor: colors.band,
                                    opacity: 1,
                                    borderColor: 'transparent',
                                },
                            ]
                          : []),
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

export type ChartComposeTheme = {
    background: string;
    foreground: string;
    muted: string;
    accent: string;
    border: string;
};

/**
 * Lienzo compuesto: encabezado de marca (logo MR LANA grande, franja de color,
 * título y contexto de filtros/periodo/universo) sobre el fondo de la tarjeta,
 * una línea divisoria y la gráfica debajo. Es la ÚNICA fuente de verdad: el PNG
 * y el PDF se derivan de este mismo lienzo, así son idénticos.
 */
export async function composeChartCanvas(
    chartUri: string,
    header: { title: string; lines: string[] },
    theme: ChartComposeTheme,
): Promise<HTMLCanvasElement> {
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
        throw new Error('No se pudo componer la imagen.');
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

    // Acento corto bajo el título (toque moderno de marca).
    const titleW = ctx.measureText(header.title).width;
    ctx.fillStyle = theme.accent;
    ctx.fillRect(
        contentX,
        cursorY + titleSize + 5 * scale,
        Math.min(titleW, 72 * scale),
        3 * scale,
    );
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

    return canvas;
}

/** PNG del lienzo compuesto (encabezado de marca + gráfica). Data URL. */
export async function composeChartPng(
    chartUri: string,
    header: { title: string; lines: string[] },
    theme: ChartComposeTheme,
): Promise<string> {
    const canvas = await composeChartCanvas(chartUri, header, theme);

    return canvas.toDataURL('image/png');
}

/**
 * PDF de una página con EXACTAMENTE el mismo lienzo que el PNG (se incrusta como
 * JPEG de alta calidad). Se arma a mano un PDF mínimo válido, sin dependencias.
 */
export async function composeChartPdf(
    chartUri: string,
    header: { title: string; lines: string[] },
    theme: ChartComposeTheme,
): Promise<Blob> {
    const canvas = await composeChartCanvas(chartUri, header, theme);
    const jpeg = dataUrlToBytes(canvas.toDataURL('image/jpeg', 0.95));

    return imageToPdfBlob(jpeg, canvas.width, canvas.height);
}

/** Bytes crudos de un data URL base64. */
function dataUrlToBytes(dataUrl: string): Uint8Array {
    const base64 = dataUrl.slice(dataUrl.indexOf(',') + 1);
    const binary = atob(base64);
    const bytes = new Uint8Array(binary.length);

    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }

    return bytes;
}

/**
 * PDF mínimo (una página) con un JPEG a página completa. Mapea px→pt a 96 dpi
 * para un tamaño natural. Construido a mano: catálogo, páginas, página, imagen
 * (DCTDecode) y contenido, con su tabla xref.
 */
function imageToPdfBlob(jpeg: Uint8Array, pxW: number, pxH: number): Blob {
    const w = +((pxW * 72) / 96).toFixed(2);
    const h = +((pxH * 72) / 96).toFixed(2);
    const enc = new TextEncoder();
    const chunks: Uint8Array[] = [];
    const offsets: number[] = [];
    let len = 0;

    const add = (data: string | Uint8Array): void => {
        const bytes = typeof data === 'string' ? enc.encode(data) : data;
        chunks.push(bytes);
        len += bytes.length;
    };
    const startObj = (): void => {
        offsets.push(len);
    };

    add('%PDF-1.4\n');

    startObj();
    add('1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');

    startObj();
    add('2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n');

    startObj();
    add(
        `3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${w} ${h}] ` +
            `/Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>\nendobj\n`,
    );

    startObj();
    add(
        `4 0 obj\n<< /Type /XObject /Subtype /Image /Width ${pxW} /Height ${pxH} ` +
            `/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode ` +
            `/Length ${jpeg.length} >>\nstream\n`,
    );
    add(jpeg);
    add('\nendstream\nendobj\n');

    const content = `q\n${w} 0 0 ${h} 0 0 cm\n/Im0 Do\nQ\n`;
    startObj();
    add(
        `5 0 obj\n<< /Length ${content.length} >>\nstream\n${content}endstream\nendobj\n`,
    );

    const xrefStart = len;
    const count = offsets.length + 1; // + objeto libre 0
    let xref = `xref\n0 ${count}\n0000000000 65535 f \n`;
    for (const off of offsets) {
        xref += `${String(off).padStart(10, '0')} 00000 n \n`;
    }
    add(xref);
    add(
        `trailer\n<< /Size ${count} /Root 1 0 R >>\nstartxref\n${xrefStart}\n%%EOF\n`,
    );

    const total = chunks.reduce((n, c) => n + c.length, 0);
    const out = new Uint8Array(total);
    let at = 0;
    for (const c of chunks) {
        out.set(c, at);
        at += c.length;
    }

    return new Blob([out], { type: 'application/pdf' });
}
