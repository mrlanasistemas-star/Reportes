import {
    AlertTriangle,
    Ban,
    Building2,
    CalendarPlus,
    Download,
    Eye,
    FileSpreadsheet,
    FileText,
    FolderOpen,
    GitCompareArrows,
    History,
    Layers3,
    Lightbulb,
    ListChecks,
    Percent,
    PiggyBank,
    Play,
    Sliders,
    Sparkles,
    TrendingDown,
    TrendingUp,
    Upload,
    UserRound,
    Users,
} from 'lucide-vue-next';
import type { Component } from 'vue';

/**
 * Contenido del manual paso a paso de la Guía del sistema (GuideManual.vue).
 *
 * Cada paso se escribe en piezas cortas para que se lea de un vistazo:
 * - lead: una o dos frases de qué es y para qué sirve.
 * - points: ideas sueltas (viñetas).
 * - howTo: instrucciones numeradas, en orden.
 * - buttons: botones de la pantalla y qué hace cada uno.
 * - cards: conceptos con icono (flujo, KPIs).
 * - groups: listas de términos con su explicación (tipos y alcances).
 * - problems: problema → solución.
 * - tips: recomendaciones.
 * - example: líneas de un ejemplo literal.
 * - note: aclaración final.
 * - mockup: hay una ilustración de la pantalla (GuideManualMockup.vue).
 *
 * En los textos, **así** se marca una palabra en negritas (nombre de botón o
 * de pantalla).
 */
export type ManualStep = {
    id: string;
    label: string;
    icon: Component;
    /** Etapa del flujo a la que pertenece (agrupa el índice). */
    phase: string;
    lead?: string;
    points?: string[];
    howTo?: string[];
    buttons?: { name: string; desc: string }[];
    cards?: { icon: Component; title: string; text: string }[];
    groups?: { title: string; items: { term: string; text: string }[] }[];
    problems?: { title: string; fix: string }[];
    tips?: string[];
    example?: string[];
    note?: string;
    mockup?: boolean;
};

export const MANUAL_STEPS: ManualStep[] = [
    {
        id: 's1',
        label: 'Bienvenida',
        icon: Sparkles,
        phase: 'Empezar',
        lead: 'Este sistema arma, mes con mes, el reporte financiero completo del negocio, en general y por cada sucursal.',
        points: [
            'Cuánto se recuperó de cartera.',
            'Cuánto se colocó en créditos nuevos.',
            'Cuánto se gastó y cuánto se pagó de nómina.',
            'Cuál fue la utilidad del negocio.',
        ],
        note: 'Este manual va en orden: crear el periodo, cargar archivos, revisar, generar el reporte y consultarlo. Usa **Siguiente** para avanzar o elige un paso en el índice.',
    },
    {
        id: 's2',
        label: 'Flujo general',
        icon: Layers3,
        phase: 'Empezar',
        lead: 'Todo el trabajo del mes sigue cuatro pasos.',
        cards: [
            {
                icon: CalendarPlus,
                title: 'Crear periodo',
                text: 'Das de alta el mes, bimestre o trimestre que vas a trabajar.',
            },
            {
                icon: Upload,
                title: 'Cargar archivos',
                text: 'Subes los archivos fuente de ese periodo.',
            },
            {
                icon: Sliders,
                title: 'Configurar y generar',
                text: 'Eliges tipo y alcance, y generas el reporte.',
            },
            {
                icon: Eye,
                title: 'Revisar y descargar',
                text: 'Consultas la vista previa y descargas Excel o PDF.',
            },
        ],
        note: 'El reporte generado queda guardado: lo consultas y descargas cuantas veces quieras desde **Reportes mensuales**, sin volver a generarlo.',
    },
    {
        id: 's3',
        label: 'Alta de periodo',
        icon: CalendarPlus,
        phase: 'Preparar datos',
        lead: 'Primero se crea el periodo que se va a trabajar. Define las fechas y semanas que tomará en cuenta la radiografía.',
        howTo: [
            'Entra al módulo **Periodos**.',
            'Presiona el botón para crear un nuevo periodo.',
            'Elige el tipo: mensual, bimestral o trimestral.',
            'Elige el mes (o el bimestre o trimestre).',
            'Revisa las fechas de inicio y fin.',
            'Confirma que las semanas que abarca sean las correctas.',
            'Guarda el periodo.',
            'Verifica que aparezca en la lista como creado.',
        ],
        mockup: true,
    },
    {
        id: 's4',
        label: 'Carga de archivos',
        icon: Upload,
        phase: 'Preparar datos',
        lead: 'Con el periodo mensual creado, se cargan sus archivos fuente: nómina, cobranza, colocación, cartera y gastos. Hay una tarjeta por cada archivo que pide el periodo.',
        howTo: [
            'Entra al periodo mensual que vas a trabajar.',
            'Revisa la lista de archivos que pide el sistema.',
            'Selecciona o arrastra cada archivo a su tarjeta.',
            'Verifica que quede marcado como cargado.',
        ],
        buttons: [
            {
                name: 'Seleccionar archivo',
                desc: 'Abre el explorador de tu computadora.',
            },
            {
                name: 'Arrastrar archivo',
                desc: 'Suelta el archivo directamente sobre la tarjeta.',
            },
            {
                name: 'Reemplazar archivo',
                desc: 'Sustituye el archivo cargado por uno nuevo.',
            },
            {
                name: 'Eliminar archivo',
                desc: 'Borra el archivo cargado (pide confirmación).',
            },
        ],
        mockup: true,
    },
    {
        id: 's5',
        label: 'Carga de registros',
        icon: History,
        phase: 'Preparar datos',
        lead: 'Después de subir los archivos, el sistema lee su información y la prepara para el reporte.',
        points: [
            'Puedes cerrar la ventana mientras procesa.',
            'Al terminar te dice si todo salió bien o si hay algo que revisar.',
        ],
        howTo: [
            'Con los archivos cargados, presiona **Cargar registros**.',
            'Espera a que el estado pase de **Procesando** a **Completado**.',
            'Si algo falla, usa **Reintentar carga**.',
        ],
        buttons: [
            {
                name: 'Cargar registros',
                desc: 'Procesa los archivos cargados.',
            },
            {
                name: 'Reintentar carga',
                desc: 'Vuelve a intentar si algo falló.',
            },
            { name: 'Refrescar', desc: 'Consulta el estado más reciente.' },
        ],
        mockup: true,
    },
    {
        id: 's6',
        label: 'Incidencias',
        icon: AlertTriangle,
        phase: 'Preparar datos',
        lead: 'Una incidencia es un aviso: el sistema encontró algo que no pudo resolver solo.',
        points: [
            'Ejemplos: una persona sin sucursal o un gasto sin identificar.',
            'No todas bloquean el reporte, pero conviene revisarlas antes de generar.',
        ],
        howTo: [
            'Abre el panel de incidencias del periodo.',
            'Si hay personas sin sucursal, asígnalas ahí mismo.',
            'Si hay gastos sin asignar, indica su sucursal o colaborador.',
            'Usa **Ver detalle** para entender qué encontró el sistema.',
            'Marca la incidencia como resuelta al corregirla.',
            'Usa **Refrescar** para confirmar que ya no aparece.',
        ],
        buttons: [
            { name: 'Ver detalle', desc: 'Muestra la incidencia completa.' },
            { name: 'Resolver', desc: 'Aplica la corrección indicada.' },
            { name: 'Refrescar', desc: 'Actualiza la lista de incidencias.' },
        ],
    },
    {
        id: 's7',
        label: 'Configurar reporte',
        icon: Sliders,
        phase: 'Generar',
        lead: 'Elige el tipo de reporte y qué tanto vas a revisar (alcance).',
        groups: [
            {
                title: 'Tipos de reporte',
                items: [
                    {
                        term: 'Radiografía simple',
                        text: 'un periodo individual.',
                    },
                    {
                        term: 'Comparativo mes vs mes',
                        text: 'un mes contra otro.',
                    },
                    {
                        term: 'Comparativo bimestre vs bimestre',
                        text: 'dos bimestres.',
                    },
                    {
                        term: 'Comparativo trimestre vs trimestre',
                        text: 'dos trimestres.',
                    },
                ],
            },
            {
                title: 'Alcances',
                items: [
                    { term: 'General', text: 'todas las sucursales juntas.' },
                    {
                        term: 'Por sucursal',
                        text: 'una sucursal específica.',
                    },
                    {
                        term: 'Por empleado / gestor',
                        text: 'el desempeño de una persona.',
                    },
                ],
            },
        ],
        mockup: true,
    },
    {
        id: 's8',
        label: 'Generar reporte',
        icon: Play,
        phase: 'Generar',
        howTo: [
            'Revisa que la configuración elegida sea la correcta.',
            'Presiona **Generar reporte**.',
            'Espera la confirmación. Puedes cerrar la ventana: te avisamos por correo.',
            'Al terminar se habilitan **Vista previa**, **Excel** y **PDF**.',
        ],
        points: [
            'Estados: **En cola** → **Procesando** → **Generado**.',
            'Si algo realmente falla verás **Error** con el motivo.',
            'Si el reporte terminó bien, siempre dice «Generado».',
        ],
        mockup: true,
    },
    {
        id: 's9',
        label: 'Vista previa',
        icon: Eye,
        phase: 'Generar',
        lead: 'Muestra el reporte completo dentro del sistema, en pestañas. Cada pestaña tiene sus propios filtros.',
        points: [
            'Resumen general y sucursales.',
            'Ingresos, gastos y nómina.',
            'Cartera y mora.',
            'Rotación de personal y EBITDA.',
        ],
        mockup: true,
    },
    {
        id: 's10',
        label: 'Exportar Excel / PDF',
        icon: Download,
        phase: 'Generar',
        lead: 'Desde la vista previa o desde Reportes generados descargas el reporte completo.',
        buttons: [
            {
                name: 'Excel',
                desc: 'Para analizar el detalle, filtrar o revisar hoja por hoja.',
            },
            {
                name: 'PDF',
                desc: 'Para compartir o imprimir un resumen ejecutivo ya formateado.',
            },
        ],
    },
    {
        id: 's11',
        label: 'Reportes generados',
        icon: FolderOpen,
        phase: 'Generar',
        lead: 'Lista todos los reportes que ya generaste. Solo sirve para consultarlos.',
        howTo: [
            'Busca un reporte por nombre o periodo.',
            'Filtra por estado si quieres ver solo generados, con error, etc.',
            'Presiona **Ver** para abrir la vista previa.',
            'Presiona **Excel** o **PDF** para descargarlo.',
        ],
        mockup: true,
    },
    {
        id: 's12',
        label: 'Reportes mensuales',
        icon: FileSpreadsheet,
        phase: 'Consultar',
        lead: 'Un reporte mensual es la radiografía de un solo mes.',
        points: [
            'Es el punto de partida de todo lo demás.',
            'Los bimestres y trimestres se arman con los meses ya generados.',
        ],
    },
    {
        id: 's13',
        label: 'Bimestres y trimestres',
        icon: Layers3,
        phase: 'Consultar',
        lead: 'Se arman solos con sus meses operativos.',
        points: [
            'Antes deben existir los reportes mensuales de todos sus meses.',
            'Si falta alguno, el sistema te dice cuál.',
            'El reporte muestra el rango completo y qué meses abarca:',
        ],
        example: [
            'Trimestre 2 - 2026',
            'Abril 2026 + Mayo 2026 + Junio 2026',
            'Rango: 2026-03-30 → 2026-06-21',
        ],
    },
    {
        id: 's14',
        label: 'Comparativos',
        icon: GitCompareArrows,
        phase: 'Consultar',
        lead: 'Pone lado a lado dos periodos del mismo tipo (mes, bimestre o trimestre) para ver cuánto creció o bajó cada indicador.',
        points: ['Verde: la métrica subió.', 'Rojo: la métrica bajó.'],
        mockup: true,
    },
    {
        id: 's15',
        label: 'Por sucursal',
        icon: Building2,
        phase: 'Consultar',
        lead: 'Con el alcance **Por sucursal** el reporte trae solo la información de esa sucursal, sin mezclarla con las demás.',
        points: [
            'Recuperación y colocación.',
            'Cartera y mora.',
            'Gastos, nómina y utilidad.',
        ],
    },
    {
        id: 's16',
        label: 'Por empleado / gestor',
        icon: UserRound,
        phase: 'Consultar',
        lead: 'Con el alcance **Por empleado / gestor** el reporte trae solo la información de esa persona, para revisar su desempeño individual.',
        points: [
            'Recuperación y colocación.',
            'Cartera asignada.',
            'Utilidad generada.',
        ],
    },
    {
        id: 's17',
        label: 'Interpretar KPIs',
        icon: TrendingUp,
        phase: 'Entender',
        lead: 'Qué significa cada indicador del reporte.',
        cards: [
            {
                icon: TrendingUp,
                title: 'Recuperación',
                text: 'Dinero real cobrado a los clientes en el periodo.',
            },
            {
                icon: PiggyBank,
                title: 'Colocación',
                text: 'Monto total desembolsado en créditos nuevos.',
            },
            {
                icon: FileSpreadsheet,
                title: 'Valor cartera',
                text: 'Saldo de los créditos activos al cierre del periodo.',
            },
            {
                icon: TrendingDown,
                title: 'Cartera vencida',
                text: 'Parte de la cartera atrasada en sus pagos.',
            },
            {
                icon: Percent,
                title: 'Mora %',
                text: 'Cartera vencida entre valor cartera. Entre más bajo, mejor.',
            },
            {
                icon: FileText,
                title: 'OPEX',
                text: 'Gastos operativos del negocio, sin nómina.',
            },
            {
                icon: Users,
                title: 'Nómina y Capital Humano',
                text: 'Todo el gasto relacionado al pago de personal.',
            },
            {
                icon: TrendingUp,
                title: 'EBITDA',
                text: 'La utilidad real del negocio en el periodo.',
            },
            {
                icon: Percent,
                title: 'Margen EBITDA',
                text: 'Qué porcentaje de los ingresos se vuelve utilidad.',
            },
            {
                icon: ListChecks,
                title: 'Préstamo activo',
                text: 'Créditos o contratos vigentes en el periodo.',
            },
            {
                icon: Users,
                title: 'Percepciones',
                text: 'Lo pagado al personal antes de descuentos.',
            },
            {
                icon: Users,
                title: 'Deducciones',
                text: 'Descuentos aplicados a la nómina, solo informativos.',
            },
            {
                icon: PiggyBank,
                title: 'Neto pagado',
                text: 'Lo que efectivamente recibió el personal.',
            },
            {
                icon: UserRound,
                title: 'Rotación de personal',
                text: 'Cuánto personal entra y sale de la empresa en el periodo.',
            },
        ],
    },
    {
        id: 's18',
        label: 'Errores comunes',
        icon: Ban,
        phase: 'Entender',
        problems: [
            {
                title: '«Faltan reportes mensuales» al generar un bimestre o trimestre',
                fix: 'Genera primero el reporte del mes o meses que indica el mensaje; después el consolidado se habilita solo.',
            },
            {
                title: 'Un archivo queda en incidencia',
                fix: 'Abre el detalle de la incidencia y sigue la acción sugerida. Casi siempre se resuelve indicando el dato faltante.',
            },
            {
                title: 'El reporte tarda en generarse',
                fix: 'Es normal: una radiografía mensual puede tardar varios minutos. Puedes cerrar la ventana; te avisamos por correo.',
            },
        ],
    },
    {
        id: 's19',
        label: 'Buenas prácticas',
        icon: Lightbulb,
        phase: 'Entender',
        tips: [
            'Carga todos los archivos del mes antes de generar el reporte.',
            'Revisa las incidencias antes de generar.',
            'Genera los reportes mensuales antes de un bimestre o trimestre.',
            'Abre **Ver resultado** antes de compartir un reporte, para confirmar las cifras.',
            'Si algo se ve raro, compáralo contra el mes anterior con un comparativo.',
        ],
        note: '¿Dudas que esta guía no resuelve? Descarga la versión en PDF para consultarla sin conexión o contacta al equipo responsable del sistema.',
    },
];

/** Etapas del manual en orden, con los pasos de cada una (índice agrupado). */
export const MANUAL_PHASES: { name: string; steps: ManualStep[] }[] =
    MANUAL_STEPS.reduce<{ name: string; steps: ManualStep[] }[]>(
        (acc, step) => {
            const last = acc[acc.length - 1];

            if (last && last.name === step.phase) {
                last.steps.push(step);
            } else {
                acc.push({ name: step.phase, steps: [step] });
            }

            return acc;
        },
        [],
    );

/**
 * Parte un texto con **negritas** en segmentos para pintarlo sin v-html.
 *
 * @param text Texto con marcas `**…**`.
 */
export function richText(text: string): { text: string; bold: boolean }[] {
    return text
        .split('**')
        .map((part, i) => ({ text: part, bold: i % 2 === 1 }))
        .filter((part) => part.text !== '');
}
