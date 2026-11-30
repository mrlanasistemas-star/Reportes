import type { RosterMovementStatus } from '@/types/asignaciones';

/** Variante semántica del Badge (components/ui/badge). */
export type RosterBadgeVariant =
    | 'danger'
    | 'warning'
    | 'success'
    | 'info'
    | 'muted';

// Tono por categoría de movimiento laboral (ver App\Services\Roster\RosterMovementStatus).
// Rojo SOLO para baja confirmada; aviso = pendiente de conciliación; neutro = informativo.
/** Variante asignada a cada estado de movimiento del roster. */
const STATUS_VARIANT: Record<RosterMovementStatus, RosterBadgeVariant> = {
    alta_confirmada: 'success',
    reingreso: 'success',
    plantilla_inicial: 'muted',
    activo_confirmado: 'muted',
    cambio_sucursal: 'info',
    sin_actividad_comercial: 'muted',
    retorno_tras_ausencia: 'info',
    baja_confirmada: 'danger',
    posible_baja: 'warning',
    no_localizado: 'warning',
    vigencia_desconocida: 'warning',
    ausencia_justificada: 'muted',
    registro_duplicado: 'warning',
    contradiccion_fuentes: 'warning',
    sin_clasificar: 'warning',
};

/**
 * Variante del Badge de un estado de movimiento laboral.
 * Lo usan RosterMovementCard y RosterOverviewPanel.
 * @param status estado del movimiento; si falta o es desconocido se usa neutro (muted)
 */
export function statusVariant(status?: string | null): RosterBadgeVariant {
    return (
        (status ? STATUS_VARIANT[status as RosterMovementStatus] : undefined) ??
        'muted'
    );
}
