/** Utilidades del módulo «Datos duros»: normalización de búsqueda, etiquetas y colores. */

/** Minúsculas, sin acentos y con espacios colapsados (búsqueda "orizaba" = "ORIZABA" = "Orizabá"). */
export function normalizeText(value: string | null | undefined): string {
    return (value ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

/** Palabras de búsqueda (todas deben coincidir). */
export function searchTokens(query: string): string[] {
    return normalizeText(query).split(' ').filter(Boolean);
}

/** Una categoría del módulo «Categorías» (nombre y color los define el administrador). */
export type CategoryInfo = {
    key: string;
    label: string;
    color: string;
    scheme: string | null;
    detail: string;
};

/** Clave del personal que cobra nómina sin cartera propia (no cuenta como alerta). */
export const SUPPORT_CATEGORY = 'SIN CARTERA';

/**
 * Respaldo: las seis categorías de siempre. Solo se usa cuando la fila no trae
 * su nombre y color (datos guardados antes de las categorías configurables).
 */
export const CATEGORY_META: Record<
    string,
    { label: string; color: string; min: string }
> = {
    DIAMANTE: { label: 'Diamante', color: '#0ea5e9', min: 'EBITDA ≥ $1M' },
    MASTER: { label: 'Master', color: '#8b5cf6', min: 'EBITDA ≥ $600K' },
    SENIOR: { label: 'Senior', color: '#10b981', min: 'EBITDA ≥ $300K' },
    JUNIOR: { label: 'Junior', color: '#f59e0b', min: 'EBITDA ≥ $100K' },
    MANTENIDO: { label: 'Mantenido', color: '#f43f5e', min: 'EBITDA < $100K' },
    [SUPPORT_CATEGORY]: {
        label: 'Sin cartera',
        color: '#64748b',
        min: 'Cobra nómina pero no genera ingresos propios (gerencia, coordinación, apoyo). Activo según People.',
    },
};

export const CATEGORY_ORDER = [
    'DIAMANTE',
    'MASTER',
    'SENIOR',
    'JUNIOR',
    'MANTENIDO',
    SUPPORT_CATEGORY,
];

/** Leyenda de respaldo (mismas seis categorías) con la forma que entrega el servidor. */
export const FALLBACK_CATEGORIES: CategoryInfo[] = CATEGORY_ORDER.map(
    (key) => ({
        key,
        label: CATEGORY_META[key].label,
        color: CATEGORY_META[key].color,
        scheme: null,
        detail: CATEGORY_META[key].min,
    }),
);

const NEUTRAL_COLOR = '#64748b';
const HEX_COLOR = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i;

/** «SIN CARTERA» → «Sin cartera» (para claves sin nombre conocido). */
function humanize(key: string): string {
    const lower = key.toLowerCase();

    return lower.charAt(0).toUpperCase() + lower.slice(1);
}

/**
 * Nombre y color con que se pinta una categoría: los de la fila si vienen; si
 * no, los del respaldo fijo; y si la clave es desconocida, su nombre legible en
 * un tono neutro. El color siempre sale como hex válido.
 */
export function resolveCategory(
    category: string | null | undefined,
    label?: string | null,
    color?: string | null,
): { key: string; label: string; color: string; hint: string } {
    const key = (category ?? '').toUpperCase().trim();
    const known = CATEGORY_META[key];
    const validColor =
        color && HEX_COLOR.test(color.trim()) ? color.trim() : null;

    return {
        key,
        label:
            label?.trim() ||
            known?.label ||
            (key ? humanize(key) : 'Sin categoría'),
        color: validColor ?? known?.color ?? NEUTRAL_COLOR,
        hint: label ? '' : (known?.min ?? ''),
    };
}

/**
 * Estilo de una etiqueta con el color de la categoría: fondo tenue, borde suave
 * y texto mezclado con el color del texto del tema, para que se lea igual en
 * modo claro y oscuro con cualquier color que elija el administrador.
 */
export function categoryChipStyle(color: string): Record<string, string> {
    return {
        backgroundColor: `color-mix(in srgb, ${color} 14%, transparent)`,
        color: `color-mix(in srgb, ${color} 55%, var(--foreground))`,
        boxShadow: `inset 0 0 0 1px color-mix(in srgb, ${color} 38%, transparent)`,
    };
}

/** «12 mar 2024» a partir de 'YYYY-MM-DD' (sin corrimientos por zona horaria). */
const MONTHS_SHORT = [
    'ene',
    'feb',
    'mar',
    'abr',
    'may',
    'jun',
    'jul',
    'ago',
    'sep',
    'oct',
    'nov',
    'dic',
];

export function shortDate(value: string | null | undefined): string | null {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '');
    const month = m ? MONTHS_SHORT[Number(m[2]) - 1] : undefined;

    return m && month ? `${Number(m[3])} ${month} ${m[1]}` : null;
}

/** Antigüedad de la cartera (mismas llaves que la API v1). */
export const BUCKET_LABELS: Record<string, string> = {
    al_corriente: 'Al corriente',
    mora_1_30: '1–30 días',
    mora_31_60: '31–60 días',
    mora_61_90: '61–90 días',
    mora_91_120: '91–120 días',
    mora_120_plus: '+120 días',
};

export const BUCKET_COLORS: Record<string, string> = {
    al_corriente: 'bg-emerald-500',
    mora_1_30: 'bg-lime-500',
    mora_31_60: 'bg-amber-400',
    mora_61_90: 'bg-orange-500',
    mora_91_120: 'bg-rose-500',
    mora_120_plus: 'bg-rose-700',
};

export const RECOVERY_LABELS: Record<string, string> = {
    capital: 'Capital',
    interest: 'Interés',
    tax: 'Impuesto',
    late_charges: 'Moratorios',
    additional_charges: 'Cargos adicionales',
    surplus: 'Excedente',
    initial_charges: 'Cargos de inicio',
    opening_fee: 'Comisión de apertura',
    crece_insurance_recognized: 'Seguro CRECE',
    other: 'Otros',
};

export const PAYROLL_LABELS: Record<string, string> = {
    sueldo: 'Sueldo',
    comisiones: 'Comisiones',
    bonos: 'Bonos',
    bonos_aceleradores: 'Bonos aceleradores',
    vacaciones: 'Vacaciones',
    prima_vacacional: 'Prima vacacional',
    otras_percepciones: 'Otras percepciones',
};

/** Tono de la mora: verde < 5 %, ámbar < 15 %, rojo ≥ 15 %. */
export function moraTone(
    pct: number | null | undefined,
): 'success' | 'warning' | 'danger' {
    const v = Number(pct ?? 0);

    if (v >= 15) {
        return 'danger';
    }

    return v >= 5 ? 'warning' : 'success';
}
