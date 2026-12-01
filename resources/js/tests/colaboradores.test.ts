import { describe, expect, it } from 'vitest';
import {
    formatPeopleDate,
    peopleBacksBaja,
    peopleBajaNote,
} from '../components/asignaciones/people';
import type { RosterMovementItem } from '../types/asignaciones';

// Colaboradores: evidencia de People (solo informativa) para confirmar bajas.

/** Persona mínima del roster para las pruebas. */
const item = (people: RosterMovementItem['people']): RosterMovementItem => ({
    id: 1,
    employee_id: 1,
    employee_name: 'PERSONA PRUEBA',
    people,
});

describe('evidencia de People', () => {
    it('formatea la fecha de baja como dd/mm/aaaa y tolera vacíos', () => {
        expect(formatPeopleDate('2026-05-10')).toBe('10/05/2026');
        expect(formatPeopleDate('2026-05-10T00:00:00-06:00')).toBe(
            '10/05/2026',
        );
        expect(formatPeopleDate(null)).toBeNull();
        expect(formatPeopleDate('sin fecha')).toBeNull();
    });

    it('solo respalda la baja cuando People la registra', () => {
        expect(peopleBacksBaja(item({ via: 'nombre', is_baja: true }))).toBe(
            true,
        );
        expect(peopleBacksBaja(item({ via: 'nombre', is_baja: false }))).toBe(
            false,
        );
        expect(peopleBacksBaja(item(null))).toBe(false);
    });

    it('sugiere un motivo con la fecha de People', () => {
        expect(
            peopleBajaNote(
                item({ via: 'clave', is_baja: true, baja_date: '2026-05-10' }),
            ),
        ).toBe('People registra la baja con fecha 10/05/2026.');
        expect(peopleBajaNote(item({ via: 'clave', is_baja: true }))).toBe(
            'People registra a la persona como baja.',
        );
    });
});
