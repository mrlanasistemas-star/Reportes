// Tipos y utilidades del módulo Roles y permisos (prioridad 8/9).
import { LayoutGrid } from 'lucide-vue-next';
import type { LucideIcon } from 'lucide-vue-next';
import { mainNavItems } from '@/config/mainNav';

/** Usuario asignado a un rol (lo que muestra la tarjeta del rol). */
export type RoleUser = {
    id: number;
    name: string;
    email: string;
    blocked: boolean;
};

/**
 * Rol tal como lo envía el backend a la pantalla Roles y permisos: nivel
 * base, módulos y acciones concedidas, usuarios asignados, resumen legible,
 * si puede editarse/eliminarse y las URL (route()) para hacerlo.
 */
export type RoleInfo = {
    key: string;
    name: string;
    description: string | null;
    base_level: 'admin' | 'gerencial' | 'colaborador';
    is_system: boolean;
    modules: string[];
    actions: Record<string, string[]>;
    users: RoleUser[];
    summary: string;
    can_edit: boolean;
    can_delete: boolean;
    update_url: string | null;
    destroy_url: string | null;
};

/** Módulo del catálogo que se puede conceder a un rol. */
export type ModuleOption = { key: string; label: string; description: string };
/** Columna de la matriz de permisos en la que se agrupa una acción. */
export type ActionColumn =
    | 'consultar'
    | 'crear'
    | 'editar'
    | 'eliminar'
    | 'exportar'
    | 'autorizar';
/** `requires`: acciones del mismo módulo que esta necesita (ActionPermissionService::REQUIRES). */
export type ActionOption = {
    module: string;
    action: string;
    label: string;
    column: ActionColumn;
    description: string;
    requires?: string[];
};
/** Módulos y acciones que el usuario actual tiene permitido conceder. */
export type Grantable = {
    modules: string[];
    actions: Record<string, string[]>;
};

/** Columnas de la matriz: "Ver" es el acceso al módulo; el resto son acciones. */
export const MATRIX_COLUMNS: { key: 'ver' | ActionColumn; label: string }[] = [
    { key: 'ver', label: 'Ver' },
    { key: 'consultar', label: 'Consultar' },
    { key: 'crear', label: 'Crear' },
    { key: 'editar', label: 'Editar' },
    { key: 'eliminar', label: 'Eliminar' },
    { key: 'exportar', label: 'Exportar' },
    { key: 'autorizar', label: 'Autorizar' },
];

/** Niveles base seleccionables para un rol personalizado, con su explicación. */
export const BASE_LEVELS = [
    {
        key: 'gerencial',
        label: 'Gerencial',
        hint: 'Ve y gestiona los OKR de toda la operación.',
    },
    {
        key: 'colaborador',
        label: 'Colaborador',
        hint: 'Solo ve lo propio (su OKR, sus documentos) y, sin alcance asignado, la sucursal de su colaborador.',
    },
] as const;

/** Aclaraciones por módulo que se muestran en su tarjeta de permisos. */
const BRANCH_SCOPE_NOTE =
    '«Ver su sucursal» = solo la información de su sucursal (la del alcance en Usuarios o, si no tiene uno, la de su colaborador vinculado). «Ver todas las sucursales» = todas las de su alcance en Usuarios. Sin ninguna de las dos, el rol no puede abrir el módulo.';

export const MODULE_NOTES: Record<string, string> = {
    dashboard: BRANCH_SCOPE_NOTE,
    reportes:
        '«Ver reportes de todos» muestra los reportes generados por cualquier usuario, pero siempre dentro del alcance por sucursal de cada usuario (se asigna en Usuarios): con alcance general ve todos, incluidos los generales/consolidados; con sucursales específicas, solo los de esas sucursales. «Ver su sucursal» limita además radiografías, comparativos y exportes a su sucursal; el consolidado general requiere «Ver todas las sucursales».',
    efectividad:
        'Con solo «Ver su sucursal», el resultado y los exportes muestran únicamente las rutas de su sucursal. «Ver todas las sucursales» = todas las de su alcance en Usuarios.',
    okr: 'Con solo «Ver su sucursal», solo consulta, asigna y da seguimiento (colocación, evidencias) a OKR de su sucursal. Sus OKR propios siempre los ve.',
    colaboradores:
        'Con solo «Ver su sucursal», solo consulta y asigna a colaboradores de su sucursal. El cruce automático (todas las sucursales) requiere «Ver todas las sucursales» y alcance general.',
    rentabilidad:
        'Gerentes de sucursal → solo «Ver su sucursal»: ven todos los periodos, pero únicamente a los colaboradores de su sucursal (la sucursal sale del alcance asignado en Usuarios o, si no tiene uno, de la sucursal de su colaborador vinculado). Administración, gerencia regional y dirección comercial → «Ver todas las sucursales» (siempre dentro de su alcance en Usuarios).',
    pareto: 'Con solo «Ver su sucursal», el Pareto por sucursal muestra únicamente la suya y abre directo el desglose por gestor de su sucursal. «Ver todas las sucursales» = todas las de su alcance en Usuarios, con el desglose por gestor de cada una.',
    categorias:
        'Configuración de toda la empresa: con el módulo consulta las reglas; con “Editar categorías” puede cambiarlas.',
    mesa_control:
        'Área central (sin alcance por sucursal): con el módulo ve el panel de Gerencia y el tablero de cualquier analista, leídos de Chat Manager. Pensado para administración y dirección comercial.',
};

/** Acciones que se pre-marcan al dar acceso a un módulo (sin ellas el módulo abre vacío). */
export const DEFAULT_ON_ENABLE: Record<string, string[]> = {
    dashboard: ['ver_sucursal'],
    reportes: ['ver_propios', 'ver_sucursal'],
    rentabilidad: ['ver_sucursal'],
    pareto: ['ver_sucursal'],
    efectividad: ['ver_sucursal'],
    okr: ['ver_sucursal'],
    colaboradores: ['ver_sucursal'],
};

/** Acciones que `action` requiere, transitivas (sin incluirla). */
export function requiredBy(
    catalog: ActionOption[],
    module: string,
    action: string,
): string[] {
    const out = new Set<string>();
    const pending = [action];

    while (pending.length) {
        const current = pending.pop() as string;
        const def = catalog.find(
            (a) => a.module === module && a.action === current,
        );

        for (const req of def?.requires ?? []) {
            if (!out.has(req)) {
                out.add(req);
                pending.push(req);
            }
        }
    }

    return [...out];
}

/** Acciones que dependen (directa o indirectamente) de `action`. */
export function dependentsOf(
    catalog: ActionOption[],
    module: string,
    action: string,
): string[] {
    return actionsIn(catalog, module)
        .filter((a) => requiredBy(catalog, module, a.action).includes(action))
        .map((a) => a.action);
}

/** Etiqueta legible de una acción del catálogo (o su clave si no existe). */
export function actionLabel(
    catalog: ActionOption[],
    module: string,
    action: string,
): string {
    return (
        catalog.find((a) => a.module === module && a.action === action)
            ?.label ?? action
    );
}

/**
 * Marca/desmarca una acción respetando dependencias: al marcar se agregan las
 * requeridas; al desmarcar se quitan las que dependen de ella. Devuelve la
 * lista nueva y lo que se agregó/quitó además de la acción pedida (para avisar).
 */
export function toggleWithDependencies(
    catalog: ActionOption[],
    module: string,
    current: string[],
    action: string,
): { next: string[]; added: string[]; removed: string[] } {
    const order = actionsIn(catalog, module).map((a) => a.action);
    const sort = (list: Iterable<string>) =>
        order.filter((a) => new Set(list).has(a));

    if (current.includes(action)) {
        const removed = dependentsOf(catalog, module, action).filter((a) =>
            current.includes(a),
        );
        const drop = new Set([action, ...removed]);

        return {
            next: sort(current.filter((a) => !drop.has(a))),
            added: [],
            removed,
        };
    }

    const added = requiredBy(catalog, module, action).filter(
        (a) => !current.includes(a),
    );

    return { next: sort([...current, action, ...added]), added, removed: [] };
}

/** Acciones del catálogo de un módulo, opcionalmente filtradas por columna de la matriz. */
export function actionsIn(
    catalog: ActionOption[],
    module: string,
    column?: ActionColumn,
): ActionOption[] {
    return catalog.filter(
        (a) => a.module === module && (!column || a.column === column),
    );
}

/** Cuenta solo acciones de módulos habilitados (lo mismo que guarda el backend). */
export function countActions(
    modules: string[],
    actions: Record<string, string[]>,
): number {
    return modules.reduce((n, m) => n + (actions[m]?.length ?? 0), 0);
}

/** Ícono de un módulo: el mismo que usa el menú lateral (config/mainNav). */
export function moduleIcon(module: string): LucideIcon {
    return mainNavItems.find((i) => i.module === module)?.icon ?? LayoutGrid;
}

/** «1 módulo» / «3 módulos» (sustantivo en singular o plural según n). */
export function plural(n: number, one: string, many: string): string {
    return `${n} ${n === 1 ? one : many}`;
}
