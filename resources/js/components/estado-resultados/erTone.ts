/**
 * Tonos de color con significado para las tarjetas y modales del Estado de Resultados
 * (pestaña Validación y detalle de movimiento). Cada tono trae su versión clara y oscura.
 */

/** Tono semántico: verde = cuadra, ámbar = pendiente, rosa = diferencia, etc. */
export type ErTone =
    | 'emerald'
    | 'amber'
    | 'rose'
    | 'sky'
    | 'violet'
    | 'cyan'
    | 'slate';

/** Fondo y color del icono redondeado (encabezado de tarjeta o modal). */
export const TONE_ICON: Record<ErTone, string> = {
    emerald: 'bg-muted text-success ring-border',
    amber: 'bg-warning-soft text-warning ring-warning-border',
    rose: 'bg-danger-soft text-danger ring-danger-border',
    sky: 'bg-muted text-muted-foreground ring-border',
    violet: 'bg-muted text-muted-foreground ring-border',
    cyan: 'bg-muted text-muted-foreground ring-border',
    slate: 'bg-muted text-muted-foreground ring-border',
};

/** Chip suave (texto de color sobre fondo claro). */
export const TONE_CHIP: Record<ErTone, string> = {
    emerald: 'bg-success-soft text-success',
    amber: 'bg-warning-soft text-warning',
    rose: 'bg-danger-soft text-danger',
    sky: 'bg-info-soft text-info',
    violet: 'bg-info-soft text-info',
    cyan: 'bg-info-soft text-info',
    slate: 'bg-muted text-foreground',
};

/** Texto del importe principal según el tono. */
export const TONE_TEXT: Record<ErTone, string> = {
    emerald: 'text-foreground',
    amber: 'text-warning',
    rose: 'text-danger',
    sky: 'text-foreground',
    violet: 'text-foreground',
    cyan: 'text-foreground',
    slate: 'text-foreground',
};
