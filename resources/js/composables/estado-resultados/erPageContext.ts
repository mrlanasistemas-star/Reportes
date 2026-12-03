/**
 * Módulo: contexto compartido de la página Estado de Resultados.
 *
 * La página (pages/EstadoResultados/Index) arma el estado (dataset, navegación,
 * acciones de escritura, permisos) y lo provee una sola vez; los paneles de cada
 * sección (components/estado-resultados/secciones/*) lo inyectan en lugar de recibir
 * decenas de props. No pide nada al servidor: sólo comparte lo que la página ya tiene.
 */
import { inject } from 'vue';
import type { ComputedRef, InjectionKey, Ref } from 'vue';
import type { CompPair } from '@/components/estado-resultados/comparativas';
import type { RuleDraft } from '@/components/estado-resultados/conceptCatalog';
import type { MovementFilter } from '@/components/estado-resultados/movementFilters';
import type {
    Movement,
    Permissions,
    TreatmentMeta,
    UploadRules,
} from '@/components/estado-resultados/types';
import type { useErActions } from './useErActions';
import type { useErDataset } from './useErDataset';
import type { useErNavigation } from './useErNavigation';

/** Tabla de movimientos montada (sólo se usa para limpiar su selección). */
export interface ClearableTable {
    clearSelection: () => void;
}

/** Todo lo que los paneles de sección necesitan de la página. */
export interface ErPageContext {
    data: ReturnType<typeof useErDataset>;
    nav: ReturnType<typeof useErNavigation>;
    actions: ReturnType<typeof useErActions>;
    can: Permissions;
    treatments: TreatmentMeta[];
    uploadRules?: UploadRules;
    periods: Array<{
        id: number;
        code: string;
        label: string;
        start: string;
        end: string;
    }>;
    /** Prefijo de la app para armar URLs. */
    base: Ref<string>;
    /** Motivo de solo lectura (versión congelada), o null. */
    lockReason: ComputedRef<string | null>;
    /** Permisos efectivos (en solo lectura nadie modifica). */
    canWrite: ComputedRef<{
        cargar: boolean;
        clasificar: boolean;
        ajustes: boolean;
    }>;
    /** Revisión de los datos (clave de caché de comparativas y paneles que cargan aparte). */
    compRev: ComputedRef<string | null>;
    /** Comparativa contra el periodo anterior para las tarjetas KPI. */
    kpiPair: ComputedRef<CompPair | null>;
    kpiLoading: Ref<boolean>;
    /** Nota de movimientos ocultos por permisos. */
    hiddenNote: ComputedRef<string | null>;
    /** URL de la bitácora de intentos de carga (null sin permiso). */
    attemptsUrl: ComputedRef<string | null>;
    /** Regla del catálogo precargada (desde un movimiento o «Clasificar»). */
    catalogPrefill: Ref<Partial<RuleDraft> | null>;
    /** Tabla de movimientos montada (la registra el panel de Movimientos). */
    table: Ref<ClearableTable | null>;
    toneOf: (treatment: string) => string;
    resolve: (key: string) => MovementFilter | null;
    /** Acciones de página: abren hojas y diálogos globales. */
    openDetail: (m: Movement) => void;
    openClassify: (fingerprints: string[], initial?: string | null) => void;
    openConsider: (fingerprints: string[]) => void;
    accept: (fingerprints: string[], ask: boolean) => Promise<void>;
    openByFingerprint: (fp: string) => void;
    createRuleFrom: (m: Movement) => void;
    openCatalogWith: (draft: Partial<RuleDraft>) => void;
}

/** Clave de inyección del contexto de la página. */
export const ER_PAGE: InjectionKey<ErPageContext> = Symbol('er:page');

/** Inyecta el contexto de la página (falla claro si se usa fuera de ella). */
export function useErPage(): ErPageContext {
    const ctx = inject(ER_PAGE);

    if (!ctx) {
        throw new Error(
            'useErPage() sólo funciona dentro de la página Estado de Resultados.',
        );
    }

    return ctx;
}
