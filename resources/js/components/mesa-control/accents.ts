/**
 * Acentos de Mesa de Control sobre los tokens semánticos de DESIGN.md (claro y
 * oscuro): el chip del icono de cada indicador y el trazo de los anillos. No
 * hay HEX sueltos: success / danger / warning / info / muted.
 */
export type McAccent = 'success' | 'danger' | 'warning' | 'info' | 'muted';

const CHIP: Record<McAccent, string> = {
    success: 'bg-success-soft text-success',
    danger: 'bg-danger-soft text-danger',
    warning: 'bg-warning-soft text-warning',
    info: 'bg-info-soft text-info',
    muted: 'bg-muted text-muted-foreground',
};

const STROKE: Record<McAccent, string> = {
    success: 'text-success',
    danger: 'text-danger',
    warning: 'text-warning',
    info: 'text-info',
    muted: 'text-muted-foreground/50',
};

/** Chip del icono: fondo suave, icono con el color del acento. */
export function accentChip(accent: McAccent): string {
    return CHIP[accent];
}

/** Color del trazo de un anillo (currentColor). */
export function accentStroke(accent: McAccent): string {
    return STROKE[accent];
}
