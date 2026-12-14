/** Periodo mensual para apertura / cierre. */
export type BranchPeriod = {
    id: number;
    label: string;
    start_date: string;
    end_date: string;
};

/** Sucursal del módulo Sucursales. */
export type BranchSetting = {
    id: number;
    name: string;
    is_official: boolean;
    operates_from: string | null;
    operates_until: string | null;
    last_payment: string | null;
    last_placement: string | null;
    /** «No guardar datos»: sus registros se borran (Aguascalientes). */
    excludes_data: boolean;
    /** Registros que aún quedan guardados (solo de las excluidas). */
    stored_rows: number | null;
};

/** Registros guardados de una sucursal, por tipo. */
export type BranchDataPreview = {
    total: number;
    items: { label: string; count: number }[];
};
