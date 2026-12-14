import {
    BookOpen,
    BookOpenCheck,
    Building2,
    CalendarRange,
    ClipboardCheck,
    BadgeDollarSign,
    ChartColumnBig,
    FileSpreadsheet,
    FolderOpen,
    Landmark,
    LayoutGrid,
    Settings,
    ShieldCheck,
    Tags,
    Target,
    TrendingUp,
    UserCog,
    Users,
} from 'lucide-vue-next';
import { dashboard } from '@/routes';
import type { Auth, NavItem } from '@/types';

// Fuente única de los módulos del sistema — la usan AppSidebar.vue (menú de
// escritorio) y MobileBottomNav.vue (barra inferior en móvil) para que no se
// desincronicen entre sí.
//
// `module` (14-oct-2026) oculta lo que el backend ya rechazaría
// (EnsureModuleAccess): qué módulos ve cada rol se configura en "Usuarios y
// accesos" y llega como auth.modules.
//
// Grupos (01-dic-2026): «Gerencial» = lo que usan los gerentes de sucursal
// (Efectividad, Rentabilidad individual, OKR); «Análisis» = Dashboard, Reportes
// mensuales, Pareto, Estado de Resultados y Mesa de Control. `roles` queda solo para "Usuarios y accesos"
// (admin, Gate 'okr.admin'). Nunca es la autorización real.
export const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        group: 'Análisis',
        href: dashboard(),
        icon: LayoutGrid,
        module: 'dashboard',
    },
    {
        title: 'Carga de archivos',
        shortTitle: 'Carga',
        group: 'Operación',
        href: '/historico-general',
        icon: FolderOpen,
        module: 'carga',
    },
    {
        title: 'Periodos',
        group: 'Operación',
        href: '/periodos',
        icon: CalendarRange,
        module: 'periodos',
    },
    {
        title: 'Colaboradores',
        group: 'Operación',
        href: '/asignaciones-empleado-sucursal',
        icon: Users,
        module: 'colaboradores',
    },
    {
        title: 'Reportes mensuales',
        shortTitle: 'Reportes',
        group: 'Análisis',
        href: '/reportes-mensuales',
        icon: FileSpreadsheet,
        module: 'reportes',
    },
    {
        // Rentabilidad individual (antes «Datos duros», 30-nov-2026): cifras finales
        // por colaborador. Permiso propio en Roles y permisos; el gerente de
        // sucursal solo ve su sucursal (lo filtra el backend).
        title: 'Rentabilidad individual',
        shortTitle: 'Rentabilidad',
        group: 'Gerencial',
        href: '/rentabilidad-individual',
        icon: BadgeDollarSign,
        module: 'rentabilidad',
    },
    {
        // Categorías (09-dic-2026): reglas con las que se asigna la categoría de
        // sucursales (mínimos de EBITDA) y colaboradores (esquemas por puesto).
        // Configuración de toda la empresa; cambiar requiere «Editar categorías».
        title: 'Categorías',
        group: 'Análisis',
        href: '/categorias',
        icon: Tags,
        module: 'categorias',
    },
    {
        // Sucursales (14-dic-2026): cuáles son oficiales y desde/hasta cuándo
        // operan; una sucursal cerrada deja de sumar su cartera residual.
        title: 'Sucursales',
        group: 'Operación',
        href: '/sucursales',
        icon: Building2,
        module: 'sucursales',
    },
    {
        // Análisis de Pareto (30-nov-2026): qué sucursales y gestores concentran el
        // 80 % de cada indicador. Permiso propio; con solo «Ver su sucursal», solo la suya.
        title: 'Análisis de Pareto',
        shortTitle: 'Pareto',
        group: 'Análisis',
        href: '/analisis-pareto',
        icon: ChartColumnBig,
        module: 'pareto',
    },
    {
        title: 'Efectividad de Cobranza',
        shortTitle: 'Efectividad',
        group: 'Gerencial',
        href: '/efectividad-cobranza',
        icon: TrendingUp,
        module: 'efectividad',
    },
    {
        title: 'Estado de Resultados',
        shortTitle: 'Edo. Resultados',
        group: 'Análisis',
        href: '/estado-resultados',
        icon: Landmark,
        module: 'estado_resultados',
    },
    {
        // Guía de consulta (02-dic-2026): cascada Ingresos → OPEX → EBITDA → … →
        // Utilidad neta → retiros, con ejemplo. NavItem no admite subitems: va justo debajo.
        title: 'Cómo se calcula el ER',
        shortTitle: 'Cómo se calcula',
        group: 'Análisis',
        href: '/estado-resultados/como-se-calcula',
        icon: BookOpenCheck,
        module: 'estado_resultados',
    },
    {
        // Mesa de Control (30-nov-2026): panel de Gerencia y tablero por analista leídos
        // de Chat Manager (solo lectura). Módulo propio; sin alcance por sucursal.
        title: 'Mesa de Control',
        shortTitle: 'Mesa de Control',
        group: 'Análisis',
        href: '/mesa-de-control',
        icon: ClipboardCheck,
        module: 'mesa_control',
    },
    {
        title: 'OKR',
        group: 'Gerencial',
        href: '/okr',
        icon: Target,
        module: 'okr',
    },
    {
        title: 'Guía del sistema',
        shortTitle: 'Guía',
        group: 'Ayuda y cuenta',
        href: '/guia-sistema',
        icon: BookOpen,
    },
    {
        title: 'Configuración',
        shortTitle: 'Ajustes',
        group: 'Ayuda y cuenta',
        href: '/settings/profile',
        icon: Settings,
    },
    // Administración (prioridad 8): dos módulos propios, delegables por rol.
    {
        title: 'Usuarios',
        group: 'Administración',
        href: '/usuarios',
        icon: UserCog,
        module: 'usuarios',
    },
    {
        title: 'Roles y permisos',
        shortTitle: 'Roles',
        group: 'Administración',
        href: '/roles',
        icon: ShieldCheck,
        module: 'roles',
    },
];

/** Filtra por módulos permitidos y rol — ver docstring arriba. */
export function visibleMainNavItems(
    auth: Pick<Auth, 'user' | 'modules'> | null | undefined,
): NavItem[] {
    const role = auth?.user?.role;
    const modules = auth?.modules ?? [];

    return mainNavItems.filter(
        (item) =>
            (!item.roles || item.roles.includes(role as never)) &&
            (!item.module || modules.includes(item.module)),
    );
}
