/**
 * Colores con significado en todo el módulo: el OPEX (dinero que sale) en tonos
 * rosa, de más oscuro (rubro mayor) a más claro; el EBITDA en cian; resultados en verde.
 */
/**
 * OPEX_TONES: clases Tailwind (claro/oscuro) para las categorías del OPEX,
 * ordenadas de la de mayor importe (índice 0) a la menor.
 */
export const OPEX_TONES = [
    'bg-danger',
    'bg-danger/80',
    'bg-danger/60',
    'bg-danger/40',
    'bg-danger/25',
];

/** Tono de una categoría según su lugar por importe (0 = la mayor). */
/**
 * @param rank posición de la categoría al ordenar por importe absoluto (0 = mayor);
 *   se recorta al rango válido, así que las categorías de la sexta en adelante
 *   comparten el tono más claro.
 * @returns clases de fondo para la categoría.
 */
export function opexTone(rank: number): string {
    return OPEX_TONES[Math.min(Math.max(rank, 0), OPEX_TONES.length - 1)];
}
