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
};
