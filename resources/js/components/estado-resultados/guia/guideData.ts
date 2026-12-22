/**
 * guideData — contenido estático de la página «¿Cómo se calcula el Estado de
 * Resultados?» (Pages/EstadoResultados/Guia). Reproduce las dos infografías
 * aprobadas (docs/estado-resultados/*.jpeg) más lo propio de este sistema:
 * retiros de Dirección General y socios después de la Utilidad neta.
 *
 * Solo texto: no participa en ningún cálculo real del reporte.
 */
import type { LucideIcon } from 'lucide-vue-next';
import {
    Banknote,
    BarChart3,
    Coins,
    Database,
    FileSpreadsheet,
    HandCoins,
    HardHat,
    ReceiptText,
    Trophy,
    UserRound,
    Users,
    Wallet,
} from 'lucide-vue-next';

/**
 * Variante visual de una fila de la cascada:
 * - step: paso numerado (algo que se suma o se resta).
 * - result: subtotal intermedio (EBIT, EBT).
 * - highlight: subtotal clave con degradado (EBITDA, Utilidad neta).
 * - final: resultado propio del sistema después de retiros.
 */
export type GuideTone = 'step' | 'result' | 'highlight' | 'final';

/** Claves de los importes del ejemplo práctico (también del ejemplo editable). */
export type ExampleKey =
    | 'ingresos'
    | 'opex'
    | 'depreciacion'
    | 'financiero'
    | 'isr'
    | 'retiros';

/** Una fila de la cascada. */
export type GuideRow = {
    id: string;
    /** Número del paso (1..6) o null para los «=». */
    badge: number | null;
    tone: GuideTone;
    icon: LucideIcon;
    title: string;
    /** Fórmula en negritas (solo subtotales). */
    formula?: string;
    /** Explicación corta. */
    description: string;
    /** Nota de la columna derecha. */
    note: string;
    /** Importe del ejemplo que se captura (pasos) o se calcula (subtotales). */
    exampleKey?: ExampleKey;
    /** Solo para el sistema (no está en la infografía original). */
    systemOnly?: boolean;
};

export const CASCADE: GuideRow[] = [
    {
        id: 'ingresos',
        badge: 1,
        tone: 'step',
        icon: Coins,
        title: 'Ingresos operativos',
        description:
            'Intereses cobrados + IVA (criterio gerencial) + comisiones + otros ingresos operativos.',
        note: 'Base de ingresos del negocio.',
        exampleKey: 'ingresos',
    },
    {
        id: 'opex',
        badge: 2,
        tone: 'step',
        icon: Users,
        title: 'OPEX / Gastos operativos',
        description:
            'Nómina + administración + rentas y servicios + venta y operación + corporativos + software de uso o renta (ej. Whaticket) + apoyo de motocicletas a vendedores + otros gastos operativos.',
        note: 'Estos gastos sí afectan EBITDA.',
        exampleKey: 'opex',
    },
    {
        id: 'ebitda',
        badge: null,
        tone: 'highlight',
        icon: BarChart3,
        title: 'EBITDA',
        formula: 'EBITDA = Ingresos operativos − OPEX',
        description:
            'Utilidad operativa antes de depreciación, amortización contable, intereses e ISR.',
        note: 'Mide la rentabilidad operativa del negocio.',
    },
    {
        id: 'depreciacion',
        badge: 3,
        tone: 'step',
        icon: BarChart3,
        title: 'Depreciación y amortización contable',
        description:
            'Depreciación de activos propios + amortización de sistemas propios capitalizados.',
        note: 'No afectan EBITDA, pero sí afectan EBIT.',
        exampleKey: 'depreciacion',
    },
    {
        id: 'ebit',
        badge: null,
        tone: 'result',
        icon: BarChart3,
        title: 'EBIT',
        formula: 'EBIT = EBITDA − Depreciación y amortización contable',
        description:
            'Utilidad operativa después del efecto contable de los activos.',
        note: 'Aquí ya entra la amortización contable de sistemas propios.',
    },
    {
        id: 'financiero',
        badge: 4,
        tone: 'step',
        icon: Database,
        title: 'Resultado financiero y no operativo',
        description:
            'Intereses BBVA / LEROM + otros gastos financieros ± otros resultados no operativos.',
        note: 'Los intereses afectan EBT, no EBITDA ni EBIT.',
        exampleKey: 'financiero',
    },
    {
        id: 'ebt',
        badge: null,
        tone: 'result',
        icon: BarChart3,
        title: 'EBT',
        formula: 'EBT = EBIT − Resultado financiero neto',
        description: 'Utilidad antes de impuestos.',
        note: 'Resultado antes del efecto fiscal.',
    },
    {
        id: 'isr',
        badge: 5,
        tone: 'step',
        icon: ReceiptText,
        title: 'ISR',
        description: 'Impuesto sobre la renta.',
        note: 'Impuesto del periodo.',
        exampleKey: 'isr',
    },
    {
        id: 'utilidad',
        badge: null,
        tone: 'highlight',
        icon: Trophy,
        title: 'Utilidad neta',
        formula: 'Utilidad neta = EBT − ISR',
        description: 'Resultado final del periodo.',
        note: 'Rentabilidad final del negocio.',
    },
    {
        id: 'retiros',
        badge: 6,
        tone: 'step',
        icon: HandCoins,
        title: 'Retiros DG y préstamos a otras marcas',
        description:
            'Lo que Dirección General o los socios se llevan del flujo: retiros personales, gastos de Dirección General y su remuneración.',
        note: 'Se restan después de la Utilidad neta: no tocan EBITDA.',
        exampleKey: 'retiros',
        systemOnly: true,
    },
    {
        id: 'despues-retiros',
        badge: null,
        tone: 'final',
        icon: Wallet,
        title: 'Resultado después de retiros',
        formula: 'Resultado después de retiros = Utilidad neta − Retiros',
        description:
            'Lo que queda en el negocio después de lo que se llevó Dirección General y los socios.',
        note: 'Propio de este sistema: separa la operación de los retiros.',
        systemOnly: true,
    },
];

/** Importes de la infografía «Ejemplo práctico» (retiros en 0: no venían ahí). */
export const EXAMPLE_DEFAULTS: Record<ExampleKey, number> = {
    ingresos: 1_000_000,
    opex: 600_000,
    depreciacion: 30_000,
    financiero: 30_000,
    isr: 100_000,
    retiros: 0,
};

/** Subtotales calculados a partir de los importes capturados. */
export function computeExample(v: Record<ExampleKey, number>) {
    const ebitda = v.ingresos - v.opex;
    const ebit = ebitda - v.depreciacion;
    const ebt = ebit - v.financiero;
    const utilidad = ebt - v.isr;
    const despuesRetiros = utilidad - v.retiros;

    return { ebitda, ebit, ebt, utilidad, 'despues-retiros': despuesRetiros };
}

/** Formato de pesos sin centavos ($1,000,000). */
export function money(value: number): string {
    const sign = value < 0 ? '−' : '';

    return `${sign}$${Math.abs(Math.round(value)).toLocaleString('es-MX')}`;
}

/** Lo que NO va dentro del Estado de Resultados. */
export const OUTSIDE: Array<{ icon: LucideIcon; title: string; text: string }> =
    [
        {
            icon: HardHat,
            title: 'CAPEX',
            text: 'Inversión en activos y sistemas propios al momento de la compra. Después entra poco a poco como depreciación o amortización.',
        },
        {
            icon: Banknote,
            title: 'Pago de capital de deuda',
            text: 'Lo que se abona al préstamo. Solo los intereses y comisiones entran (paso 4).',
        },
        {
            icon: UserRound,
            title: 'Gastos personales de socios / CEO',
            text: 'No son gasto del negocio. En este sistema se restan DESPUÉS de la Utilidad neta, como retiros.',
        },
        {
            icon: FileSpreadsheet,
            title: 'Se controla en flujo y balance',
            text: 'Movimientos de efectivo y saldos (préstamos, aportaciones, traspasos) se ven en flujo de efectivo y balance.',
        },
    ];

/** Claves de clasificación (infografía «Arquitectura»). */
export const KEYS: Array<{ strong: string; rest: string }> = [
    { strong: 'OPEX', rest: 'sí afecta EBITDA.' },
    { strong: 'CAPEX', rest: 'no afecta EBITDA al momento de la compra.' },
    {
        strong: 'Depreciación y amortización contable',
        rest: 'afectan EBIT.',
    },
    { strong: 'Intereses', rest: 'afectan EBT.' },
    {
        strong: 'Capital de deuda',
        rest: 'no entra al Estado de Resultados.',
    },
];

/** Los 3 tipos de retiro de Dirección General. */
export const DG_TYPES: Array<{
    key: string;
    title: string;
    text: string;
    examples: string;
}> = [
    {
        key: 'personal_socios',
        title: 'Gastos DG',
        text: 'Dinero que Dirección General o los socios toman del flujo para algo personal o como retorno de su inversión.',
        examples:
            'Ej. transferencia a su cuenta personal, pago de un gasto personal.',
    },
    {
        key: 'prestamo_marcas',
        title: 'Préstamos a otras marcas',
        text: 'Dinero que Mr. Lana le presta o le paga a otra marca del grupo. Se resta después de la utilidad neta, indicando la marca y en qué se usó.',
        examples: 'Ej. pago a Kinich, registro de marca de Finish Legacy.',
    },
    {
        key: 'dg_operativo',
        title: 'Gastos DG (asignado antes como gasto de Dirección General)',
        text: 'Gastos que hace Dirección General en su función. Antes se metían como OPEX; se decidió sacarlos del EBITDA.',
        examples:
            'Ej. viáticos, comidas, gasolina, compras de Dirección General.',
    },
    {
        key: 'dg_remuneracion',
        title: 'Gastos DG (asignado antes como remuneración)',
        text: 'Lo que se le paga a Dirección General como sueldo, honorarios o remuneración.',
        examples: 'Ej. sueldo o honorarios de Dirección General.',
    },
];
