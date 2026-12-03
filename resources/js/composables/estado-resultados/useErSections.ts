/**
 * Módulo: arquitectura de navegación del Estado de Resultados (secciones → pestañas).
 *
 * Agrupa las pestañas del módulo en cuatro secciones con nombres de negocio:
 * «Resultado» (leer el mes), «Movimientos» (lo que llegó del banco), «Cierre del mes»
 * (cargar, ajustar y validar) y «Configuración» (catálogo de conceptos). Calcula las
 * insignias de pendientes de cada pestaña y su suma por sección, sin pedir nada al
 * servidor: todo sale del dataset y de la ruta de cierre ya calculados.
 *
 * Las claves de pestaña son las mismas de siempre (`?vista=` y `nav.go(tab, filtro)`
 * siguen funcionando): la sección activa se deduce de la pestaña activa.
 */
import {
    BarChart3,
    BookMarked,
    Calculator,
    ClipboardCheck,
    FolderInput,
    Gauge,
    LineChart,
    ListChecks,
    ListTree,
    Package,
    Percent,
    Receipt,
    Scale,
    ScanSearch,
    Settings2,
    ShieldCheck,
    Shuffle,
    Sigma,
    TrendingUp,
    Wallet,
} from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';
import type { Component, Ref } from 'vue';
import type { ErTab } from '@/components/estado-resultados/ErTabs.vue';
import type { Dataset } from '@/components/estado-resultados/types';
import type { CloseStep } from './useCloseRoute';

/** Claves de las secciones del módulo. */
export type ErSectionKey =
    | 'resultado'
    | 'movimientos'
    | 'cierre'
    | 'configuracion';

/** Sección de navegación primaria con sus pestañas y la suma de pendientes. */
export interface ErSection {
    key: ErSectionKey;
    label: string;
    /** Frase corta de para qué sirve la sección (se ve en pantallas medianas en adelante). */
    hint: string;
    icon: Component;
    tabs: ErTab[];
    /** Pendientes de la sección (suma de insignias de sus pestañas); null si no hay. */
    badge: number | null;
    /** Texto de la insignia para lectores de pantalla. */
    badgeLabel: string | null;
    tone: 'warn' | 'bad' | null;
}

/** Definición fija de cada sección: qué pestañas trae y en qué orden. */
const LAYOUT: Array<{
    key: ErSectionKey;
    label: string;
    hint: string;
    icon: Component;
    tabs: string[];
}> = [
    {
        key: 'resultado',
        label: 'Resultado',
        hint: 'Cuánto ganaste en el mes',
        icon: TrendingUp,
        tabs: ['resumen', 'estado', 'comparativas', 'indicadores'],
    },
    {
        key: 'movimientos',
        label: 'Movimientos',
        hint: 'Lo que pasó por el banco',
        icon: Wallet,
        tabs: ['revision', 'conciliacion', 'fuera'],
    },
    {
        key: 'cierre',
        label: 'Cierre del mes',
        hint: 'Cargar, ajustar y validar',
        icon: ClipboardCheck,
        tabs: [
            'fuentes',
            'ajustes',
            'gastos_financieros',
            'activos',
            'impuestos',
            'validacion',
            'cuadre',
            'control',
        ],
    },
    {
        key: 'configuracion',
        label: 'Configuración',
        hint: 'Reglas y tipos de gasto e ingreso',
        icon: Settings2,
        tabs: ['catalogo'],
    },
];

/**
 * Secciones y pestañas del Estado de Resultados con sus insignias de pendientes.
 * En versiones congeladas (aprobadas o sustituidas) no se muestran insignias.
 * @param opts.dataset Dataset mostrado (null mientras carga).
 * @param opts.isSnapshot La versión mostrada está congelada.
 * @param opts.steps Pasos de la ruta de cierre (para saber si faltan fuentes).
 * @param opts.tab Pestaña activa (de useErNavigation).
 */
export function useErSections(opts: {
    dataset: Ref<Dataset | null>;
    isSnapshot: Ref<boolean>;
    steps: Ref<CloseStep[]>;
    tab: Ref<string>;
}) {
    /** Pestañas del módulo (clave → definición), con insignias del dataset. */
    const tabMap = computed<Record<string, ErTab>>(() => {
        const d = opts.dataset.value;
        // En una versión aprobada o sustituida no hay pendientes que atender: sin insignias.
        const live = !opts.isSnapshot.value;
        const pend = live ? (d?.conciliation.pendientes.count ?? 0) : 0;
        const failed = live ? (d?.checks.filter((c) => !c.ok).length ?? 0) : 0;
        const sourcesStep = opts.steps.value.find((s) => s.key === 'fuentes');
        const noInfo = live
            ? (d?.adjustments.filter(
                  (a) => a.state === 'sin_informacion' && a.affects,
              ).length ?? 0)
            : 0;
        const diffs =
            live && d?.validation
                ? d.validation.unresolved.length +
                  d.validation.failed_checks.length
                : 0;
        const taxes = live ? (d?.taxes?.pending_classification ?? 0) : 0;

        const list: ErTab[] = [
            { key: 'resumen', label: 'Resumen', icon: BarChart3 },
            { key: 'estado', label: 'Estado de resultados', icon: ListTree },
            { key: 'comparativas', label: 'Comparativas', icon: LineChart },
            { key: 'indicadores', label: 'Indicadores', icon: Gauge },
            {
                key: 'revision',
                label: 'Por revisar',
                icon: ListChecks,
                badge: pend || null,
                badgeLabel: `${pend} por revisar`,
                tone: 'warn',
            },
            {
                key: 'conciliacion',
                label: 'Todos los movimientos',
                icon: Scale,
            },
            { key: 'fuera', label: 'Fuera del ER', icon: Shuffle },
            {
                key: 'fuentes',
                label: 'Fuentes',
                icon: FolderInput,
                badge: live && sourcesStep && !sourcesStep.done ? '!' : null,
                badgeLabel: 'faltan fuentes por cargar',
                tone: 'warn',
            },
            {
                key: 'ajustes',
                label: 'Ajustes',
                icon: Calculator,
                badge: noInfo || null,
                badgeLabel: `${noInfo} sin información`,
                tone: 'warn',
            },
            {
                key: 'gastos_financieros',
                label: 'Gastos financieros',
                icon: Percent,
            },
            { key: 'activos', label: 'Activos (D&A)', icon: Package },
            {
                key: 'impuestos',
                label: 'Impuestos',
                icon: Receipt,
                badge: taxes || null,
                badgeLabel: `${taxes} impuestos sin clasificar`,
                tone: 'warn',
            },
            {
                key: 'validacion',
                label: 'Validación',
                icon: ScanSearch,
                badge: diffs || null,
                badgeLabel: `${diffs} diferencias`,
                tone:
                    d?.validation?.status === 'con_diferencias'
                        ? 'bad'
                        : 'warn',
            },
            {
                key: 'cuadre',
                label: 'Cuadre',
                icon: Sigma,
                badge: live && d?.cuadre && !d.cuadre.ok ? '!' : null,
                badgeLabel: 'el cuadre tiene diferencia',
                tone: 'bad',
            },
            {
                key: 'control',
                label: 'Control',
                icon: ShieldCheck,
                badge: failed || null,
                badgeLabel: `${failed} controles no cuadran`,
                tone: 'bad',
            },
            {
                key: 'catalogo',
                label: 'Catálogo de conceptos',
                icon: BookMarked,
            },
        ];

        return Object.fromEntries(list.map((t) => [t.key, t]));
    });

    /** Secciones con sus pestañas e insignia sumada (un «!» cuenta como 1 pendiente). */
    const sections = computed<ErSection[]>(() =>
        LAYOUT.map((s) => {
            const tabs = s.tabs.map((k) => tabMap.value[k]);
            const flagged = tabs.filter((t) => t.badge);
            const badge = flagged.reduce(
                (n, t) => n + (typeof t.badge === 'number' ? t.badge : 1),
                0,
            );

            return {
                key: s.key,
                label: s.label,
                hint: s.hint,
                icon: s.icon,
                tabs,
                badge: badge || null,
                badgeLabel: badge
                    ? flagged.map((t) => t.badgeLabel ?? t.label).join(', ')
                    : null,
                tone: flagged.some((t) => t.tone === 'bad')
                    ? 'bad'
                    : badge
                      ? 'warn'
                      : null,
            };
        }),
    );

    /** Sección a la que pertenece una pestaña (las desconocidas caen en «Resultado»). */
    function sectionOf(tab: string): ErSectionKey {
        return LAYOUT.find((s) => s.tabs.includes(tab))?.key ?? 'resultado';
    }

    /** Sección activa (deducida de la pestaña activa). */
    const activeSection = computed<ErSectionKey>(() =>
        sectionOf(opts.tab.value),
    );
    /** Sección activa completa (con sus pestañas). */
    const current = computed(
        () =>
            sections.value.find((s) => s.key === activeSection.value) ??
            sections.value[0],
    );

    /** Última pestaña visitada de cada sección, para volver a ella al cambiar de sección. */
    const lastTab = reactive<Partial<Record<ErSectionKey, string>>>({});
    // Recuerda la pestaña de cada sección (después de declarar el estado: watch evalúa de inmediato).
    watch(
        opts.tab,
        (t) => {
            lastTab[sectionOf(t)] = t;
        },
        { immediate: true },
    );

    /**
     * Abre una sección en su última pestaña visitada (o en la primera).
     * @param key Sección destino.
     */
    function selectSection(key: ErSectionKey): void {
        if (key === activeSection.value) {
            return;
        }

        const def = LAYOUT.find((s) => s.key === key);
        opts.tab.value = lastTab[key] ?? def?.tabs[0] ?? 'resumen';
    }

    return { sections, current, activeSection, sectionOf, selectSection };
}
