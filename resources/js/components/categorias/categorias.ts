// Utilidades del módulo «Categorías»: paleta de colores, formato de valores,
// textos de las condiciones y conversión esquema ↔ borrador del editor.
import type {
    CategoryCondition,
    CategoryMetric,
    CategoryOperator,
    ConditionDraft,
    EmployeeScheme,
    LevelDraft,
    MetricUnit,
    SchemeDraft,
    SchemeErrors,
    SchemePayload,
} from '@/types/categorias';

/** Límites que valida el servidor (CategorySchemeService). */
export const MAX_LEVELS = 8;
export const MAX_CONDITIONS = 4;
export const MAX_LEVEL_NAME = 40;
export const MAX_SCHEME_NAME = 120;

/** Paleta corta para los niveles (incluye los colores de las categorías de sucursal). */
export const LEVEL_COLORS: { hex: string; name: string }[] = [
    { hex: '#0ea5e9', name: 'Azul cielo' },
    { hex: '#8b5cf6', name: 'Violeta' },
    { hex: '#10b981', name: 'Verde' },
    { hex: '#f59e0b', name: 'Ámbar' },
    { hex: '#f43f5e', name: 'Rosa' },
    { hex: '#eab308', name: 'Oro' },
    { hex: '#14b8a6', name: 'Turquesa' },
    { hex: '#f97316', name: 'Naranja' },
    { hex: '#6366f1', name: 'Índigo' },
    { hex: '#64748b', name: 'Gris' },
];

/** Cómo se lee cada comparación. */
export const OPERATOR_WORDS: Record<CategoryOperator, string> = {
    gte: 'igual o mayor a',
    gt: 'mayor a',
    lte: 'igual o menor a',
    lt: 'menor a',
};

const SYMBOLS: Record<CategoryOperator, string> = {
    gte: '≥',
    gt: '>',
    lte: '≤',
    lt: '<',
};

const upTo2 = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 2 });
const upTo1 = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 1 });
const fixed2 = new Intl.NumberFormat('es-MX', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

/** $1,000,000 (centavos solo si los tiene; negativo con el signo antes del $). */
export function moneyPlain(value: number): string {
    const abs = Math.abs(value);
    const text = Number.isInteger(abs) ? upTo2.format(abs) : fixed2.format(abs);

    return `${value < 0 ? '-' : ''}$${text}`;
}

/** Valor con su unidad: $300,000, 8%, 12 meses, 15. */
export function formatMetricValue(value: number, unit: MetricUnit): string {
    if (unit === 'money') {
        return moneyPlain(value);
    }

    if (unit === 'percent') {
        return `${upTo2.format(value)}%`;
    }

    if (unit === 'months') {
        return `${upTo1.format(value)} ${value === 1 ? 'mes' : 'meses'}`;
    }

    return upTo2.format(value);
}

/** «EBITDA ≥ $100,000», «Mora ≤ 5%», «Antigüedad ≥ 12 meses». */
export function describeCondition(
    condition: { metric: string; op: CategoryOperator; value: number },
    metrics: CategoryMetric[],
): string {
    const metric = metrics.find((m) => m.key === condition.metric);

    if (!metric) {
        return '';
    }

    return `${metric.label} ${SYMBOLS[condition.op] ?? '≥'} ${formatMetricValue(condition.value, metric.unit)}`;
}

/** Condiciones de un nivel unidas con «y» (todas deben cumplirse). */
export function describeConditions(
    conditions: CategoryCondition[],
    metrics: CategoryMetric[],
): string {
    return conditions
        .map((c) => describeCondition(c, metrics))
        .filter(Boolean)
        .join(' y ');
}

/** Puesto comparable: mayúsculas, sin acentos, espacios colapsados (igual que el servidor). */
export function normalizePosition(position: string | null | undefined): string {
    return (position ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toUpperCase()
        .replace(/\s+/g, ' ')
        .trim();
}

/** Fondo suave del color de un nivel (se ve bien en claro y en oscuro). */
export function softColor(hex: string, strength = 14): string {
    return `color-mix(in srgb, ${hex} ${strength}%, transparent)`;
}

/** «9 dic 2026». */
export function shortDate(iso: string | null): string | null {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);

    return Number.isNaN(date.getTime())
        ? null
        : new Intl.DateTimeFormat('es-MX', {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          }).format(date);
}

// ── Borrador ─────────────────────────────────────────────────────────────────

let uidSeq = 0;
const uid = () => ++uidSeq;

/** Comparación sugerida para un indicador: «o más» si conviene que suba, «o menos» si no. */
export function suggestedOperator(
    metric: CategoryMetric | undefined,
): CategoryOperator {
    return !metric || metric.higher_is_better ? 'gte' : 'lte';
}

export function newCondition(): ConditionDraft {
    return { uid: uid(), metric: '', op: 'gte', value: '' };
}

export function newLevel(label = '', color = '#64748b'): LevelDraft {
    return { uid: uid(), label, color, conditions: [] };
}

/** Primer color de la paleta que todavía no usa ningún nivel. */
export function nextFreeColor(levels: LevelDraft[]): string {
    const used = new Set(levels.map((l) => l.color.toLowerCase()));

    return (
        LEVEL_COLORS.find((c) => !used.has(c.hex))?.hex ?? LEVEL_COLORS[0].hex
    );
}

/** Borrador de un esquema existente, o uno nuevo con dos niveles de arranque. */
export function toDraft(scheme: EmployeeScheme | null): SchemeDraft {
    if (!scheme) {
        const first = newLevel('', LEVEL_COLORS[2].hex);
        first.conditions.push(newCondition());

        return {
            name: '',
            description: '',
            positions: [],
            is_active: true,
            levels: [first, newLevel('', LEVEL_COLORS[9].hex)],
        };
    }

    return {
        name: scheme.name,
        description: scheme.description ?? '',
        positions: [...scheme.positions],
        is_active: scheme.is_active,
        levels: scheme.levels.map((level) => ({
            uid: uid(),
            label: level.label,
            color: level.color,
            conditions: (level.conditions ?? []).map((c) => ({
                uid: uid(),
                metric: c.metric,
                op: c.op,
                value: String(c.value),
            })),
        })),
    };
}

/**
 * Cuerpo para el servidor. El último nivel va sin condiciones («el resto»).
 * Una condición a medias se envía tal cual (número vacío → null) para que el
 * servidor la señale; el editor la detecta antes con `localErrors`.
 */
export function toPayload(draft: SchemeDraft): SchemePayload {
    const last = draft.levels.length - 1;

    return {
        name: draft.name.trim(),
        description: draft.description.trim(),
        positions: [...draft.positions],
        is_active: draft.is_active,
        levels: draft.levels.map((level, i) => ({
            label: level.label.trim(),
            color: level.color,
            conditions:
                i === last
                    ? []
                    : level.conditions.map((c) => ({
                          metric: c.metric,
                          op: c.op,
                          value: (c.value === ''
                              ? null
                              : Number(c.value)) as number,
                      })),
        })),
    };
}

/**
 * Revisión antes de enviar, con las mismas claves y mensajes que el servidor
 * (name, positions, levels, levels.N.label, levels.N.conditions).
 */
export function localErrors(
    draft: SchemeDraft,
    isDefault: boolean,
): SchemeErrors {
    const errors: SchemeErrors = {};
    const name = draft.name.trim();

    if (name === '' || name.length > MAX_SCHEME_NAME) {
        errors.name = `Ponle un nombre al esquema (máximo ${MAX_SCHEME_NAME} caracteres).`;
    }

    if (!isDefault && draft.positions.length === 0) {
        errors.positions =
            'Elige al menos un puesto al que aplica este esquema.';
    }

    if (draft.levels.length < 2 || draft.levels.length > MAX_LEVELS) {
        errors.levels = `Define entre 2 y ${MAX_LEVELS} niveles (el último es «el resto»).`;
    }

    const seen = new Set<string>();
    const last = draft.levels.length - 1;

    draft.levels.forEach((level, i) => {
        const label = level.label.trim();
        const key = normalizePosition(label);

        if (label === '' || label.length > MAX_LEVEL_NAME) {
            errors[`levels.${i}.label`] =
                `Ponle nombre al nivel ${i + 1} (máximo ${MAX_LEVEL_NAME} caracteres).`;

            return;
        }

        if (seen.has(key)) {
            errors[`levels.${i}.label`] =
                `Hay dos niveles llamados «${label}».`;

            return;
        }

        seen.add(key);

        if (key === 'SIN CARTERA') {
            errors[`levels.${i}.label`] =
                '«Sin cartera» está reservado para quien no tiene esquema; usa otro nombre.';

            return;
        }

        if (i === last) {
            return;
        }

        if (level.conditions.length === 0) {
            errors[`levels.${i}.conditions`] =
                `«${label}» necesita al menos una condición. Solo el último nivel va sin condiciones.`;
        } else if (
            level.conditions.some(
                (c) =>
                    !c.metric ||
                    c.value === '' ||
                    !Number.isFinite(Number(c.value)),
            )
        ) {
            errors[`levels.${i}.conditions`] =
                `Revisa las condiciones de «${label}»: cada una necesita indicador, comparación y un número.`;
        } else if (level.conditions.length > MAX_CONDITIONS) {
            errors[`levels.${i}.conditions`] =
                `«${label}» admite máximo ${MAX_CONDITIONS} condiciones.`;
        }
    });

    return errors;
}
