import type { RosterMovementItem } from '@/types/asignaciones';

/**
 * Ayudas de la evidencia de MR LANA PEOPLE en Colaboradores. People solo
 * informa: una baja cuenta en la rotación únicamente cuando se concilia.
 */

/**
 * Fecha AAAA-MM-DD (o ISO) como dd/mm/aaaa; null si no hay fecha válida.
 * @param value fecha de People
 */
export function formatPeopleDate(value?: string | null): string | null {
    const match = value?.match(/^(\d{4})-(\d{2})-(\d{2})/);

    return match ? `${match[3]}/${match[2]}/${match[1]}` : null;
}

/**
 * ¿People ya registra la baja de esta persona? (respalda confirmarla).
 * @param item persona del roster
 */
export function peopleBacksBaja(item: RosterMovementItem): boolean {
    return item.people?.is_baja === true;
}

/**
 * Motivo sugerido al confirmar una baja respaldada por People (el usuario
 * puede editarlo antes de enviar).
 * @param item persona del roster
 */
export function peopleBajaNote(item: RosterMovementItem): string {
    const date = formatPeopleDate(item.people?.baja_date);

    return date
        ? `People registra la baja con fecha ${date}.`
        : 'People registra a la persona como baja.';
}
