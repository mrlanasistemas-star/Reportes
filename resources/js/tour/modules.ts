import {
    Building2,
    BadgeDollarSign,
    BarChart3,
    CalendarRange,
    ChartColumnBig,
    ClipboardCheck,
    FileSpreadsheet,
    Landmark,
    LayoutDashboard,
    Settings,
    ShieldCheck,
    Tags,
    Target,
    Upload,
    Users,
    Wallet,
} from 'lucide-vue-next';
import type { Component } from 'vue';

// Módulos del Centro de ayuda (16-oct-2026): qué guía/recorrido corresponde a
// la pantalla actual. El botón flotante de la derecha usa `paths` para llevarte
// a la guía DEL MÓDULO en el que estás. Orden importa: el prefijo más
// específico primero (/okr/responsibles antes que /okr).
export type GuideModule = {
    id: string;
    tourId: string | null;
    label: string;
    description: string;
    /** Qué necesita el módulo: datos que usa, en frases cortas (detalle del módulo en la guía). */
    uses: string[];
    /** Si algo falta o aparece vacío: qué revisar o hacer, una acción por frase. */
    missing: string[];
    icon: Component;
    tone: string;
    paths: string[];
    /** Paso del manual ilustrado relacionado (ver GuideManual.vue). */
    manualStep?: string;
    topics: string[];
    /** Módulos (auth.modules) que habilitan esta guía; basta uno. Omitido = todos lo ven. */
    access?: string[];
};

export const GUIDE_MODULES: GuideModule[] = [
    {
        id: 'dashboard',
        access: ['dashboard'],
        tourId: 'dashboard',
        label: 'Dashboard',
        icon: LayoutDashboard,
        tone: 'from-emerald-600 to-teal-700',
        description:
            'Resumen ejecutivo: EBITDA, OPEX, colocación, recuperación, cartera y mora del periodo.',
        uses: [
            'Radiografía generada de cada periodo',
            'Nómina, cartera, cobranza, colocación y gastos ya procesados',
        ],
        missing: [
            '¿Falta un periodo o sale en cero? Revisa en Carga de archivos que sus fuentes estén procesadas.',
            'Confirma que el reporte del periodo esté generado.',
        ],
        paths: ['/dashboard'],
        manualStep: 's17',
        topics: ['Periodo', 'Sucursal', 'Exportar'],
    },
    {
        id: 'carga',
        access: ['carga'],
        tourId: 'carga',
        label: 'Carga de archivos',
        icon: Upload,
        tone: 'from-sky-500 to-blue-600',
        description:
            'Sube los archivos fuente del periodo y revisa su validación y procesamiento.',
        uses: [
            'Archivos fuente del mes operativo: nómina, cartera, cobranza, colocación y gastos',
            'Cada archivo se valida contra las columnas autorizadas',
        ],
        missing: [
            '¿Una fuente con error o incidencias? Corrige el archivo y vuelve a subirlo.',
            '¿No ves el periodo? Créalo primero en Periodos.',
        ],
        paths: ['/historico-general'],
        manualStep: 's4',
        topics: ['Fuentes', 'Incidencias', 'Generar reporte'],
    },
    {
        id: 'periodos',
        access: ['periodos'],
        tourId: 'periodos',
        label: 'Periodos',
        icon: CalendarRange,
        tone: 'from-emerald-500 to-teal-600',
        description:
            'Crea y administra los meses operativos que usa todo el sistema.',
        uses: [
            'Semanas base',
            'Meses operativos formados con esas semanas',
            'Bimestres, trimestres y demás se arman solos',
        ],
        missing: [
            '¿No aparece el mes? Genera sus semanas (Paso 1).',
            'Después arma el mes operativo (Paso 2).',
        ],
        paths: ['/periodos'],
        manualStep: 's3',
        topics: ['Alta', 'Cierre'],
    },
    {
        id: 'colaboradores',
        access: ['colaboradores'],
        tourId: 'colaboradores',
        label: 'Colaboradores',
        icon: Users,
        tone: 'from-amber-500 to-orange-600',
        description:
            'Sucursal de cada colaborador por periodo, altas y bajas detectadas en nómina.',
        uses: [
            'Nómina procesada de cada periodo',
            'Catálogo oficial de sucursales y rutas',
        ],
        missing: [
            '¿Falta un colaborador? Verifica que la nómina del periodo esté cargada.',
            '¿Aparece sin sucursal? Asígnale su sucursal.',
        ],
        paths: ['/asignaciones-empleado-sucursal', '/empleados'],
        manualStep: 's16',
        topics: ['Sucursal', 'Altas y bajas'],
    },
    {
        id: 'reportes',
        access: ['reportes'],
        tourId: 'reportes',
        label: 'Reportes mensuales',
        icon: FileSpreadsheet,
        tone: 'from-fuchsia-500 to-pink-600',
        description:
            'Radiografía financiera por periodo, comparativos y exportación a Excel/PDF.',
        uses: [
            'Radiografía generada del periodo',
            'Los comparativos usan la de ambos periodos',
        ],
        missing: [
            '¿Dice «Sin radiografía generada»? Genérala en Carga de archivos, etapa «Generar reporte».',
        ],
        paths: ['/reportes-mensuales'],
        manualStep: 's12',
        topics: ['Comparativos', 'Excel', 'PDF'],
    },
    {
        id: 'rentabilidad',
        access: ['rentabilidad'],
        tourId: null,
        label: 'Rentabilidad individual',
        icon: BadgeDollarSign,
        tone: 'from-emerald-500 to-teal-600',
        description:
            'EBITDA, margen, colocación, recuperación, cartera, mora y nómina de cada colaborador por periodo. El gerente de sucursal ve solo su sucursal.',
        uses: [
            'Radiografía generada de cada periodo (mismas cifras que el Excel de colaboradores)',
            'Puesto y estatus de MR LANA PEOPLE',
        ],
        missing: [
            '¿No aparece un periodo? Genera su radiografía.',
            '¿Dice «sin sucursal asignada»? Pide a un administrador que te asigne tu sucursal en Usuarios.',
        ],
        paths: ['/rentabilidad-individual'],
        topics: ['EBITDA', 'Por sucursal', 'Excel', 'PDF'],
    },
    {
        id: 'pareto',
        access: ['pareto'],
        tourId: null,
        label: 'Análisis de Pareto',
        icon: ChartColumnBig,
        tone: 'from-emerald-600 to-sky-600',
        description:
            'Qué sucursales, y qué gestores de cada sucursal, concentran el 80 % del EBITDA, la recuperación, la colocación, los clientes o el OPEX del periodo.',
        uses: [
            'Radiografía generada del periodo (cifras oficiales por sucursal)',
            'Rentabilidad individual para el desglose por gestor',
        ],
        missing: [
            '¿No aparece un periodo? Genera su radiografía mensual.',
            '¿Clientes no aparece por gestor? La cartera no trae ID de cliente: consúltalo en la vista de sucursales.',
        ],
        paths: ['/analisis-pareto'],
        topics: ['Concentración 80 %', 'Por gestor', 'Excel', 'PNG'],
    },
    {
        id: 'efectividad',
        access: ['efectividad'],
        tourId: 'efectividad',
        label: 'Efectividad de cobranza',
        icon: Wallet,
        tone: 'from-rose-500 to-red-600',
        description:
            'Calcula la efectividad de cobranza por ruta y gestor a partir del archivo de Lendus.',
        uses: [
            'Carteras diarias de Lendus (Saldos por Cliente)',
            'Ingresos Cobranza de Lendus',
            'Los archivos se suben en el momento; no se guardan',
        ],
        missing: [
            '¿Falta un día o una ruta? Confirma que subiste la cartera de ese día en el formato de Lendus.',
        ],
        paths: ['/efectividad-cobranza'],
        topics: ['Archivo Lendus', 'Resultados'],
    },
    {
        id: 'estado_resultados',
        access: ['estado_resultados'],
        tourId: null,
        label: 'Estado de Resultados',
        icon: Landmark,
        tone: 'from-teal-600 to-cyan-600',
        description:
            'Estado de Resultados gerencial: ingresos, OPEX, EBITDA, EBIT, EBT y utilidad neta.',
        uses: [
            'Radiografía del periodo: ingresos, OPEX y nómina de sucursales',
            'ERP de gastos',
            'Los dos estados de cuenta complementarios',
            'Ajustes contables capturados',
        ],
        missing: [
            '¿Un movimiento no suma? Ábrelo en Conciliación.',
            'Su ficha explica si ya está en el ERP, si es transferencia o si requiere revisión.',
        ],
        paths: ['/estado-resultados'],
        topics: ['EBITDA', 'Conciliación', 'Excel', 'PDF'],
    },
    {
        id: 'mesa_control',
        access: ['mesa_control'],
        tourId: null,
        label: 'Mesa de Control',
        icon: ClipboardCheck,
        tone: 'from-teal-600 to-emerald-600',
        description:
            'Solicitudes procesadas, metas, tiempos, calidad y Pareto de las analistas de Mesa de Control, por día, semana, mes o rango.',
        uses: [
            'Chat Manager (API de Mesa de Control), en solo lectura',
            'Metas, jornadas y hallazgos se capturan en Chat Manager',
        ],
        missing: [
            '¿Dice «Conecta Chat Manager»? Un administrador debe configurar la URL y el token de la API.',
            '¿Una cifra dice «No disponible»? Faltan marcas de tiempo o datos en Chat Manager.',
        ],
        paths: ['/mesa-de-control'],
        topics: [
            'Panel de Gerencia',
            'Tablero por analista',
            'Pareto',
            'Excel',
        ],
    },
    {
        id: 'categorias',
        access: ['categorias'],
        tourId: null,
        label: 'Categorías',
        icon: Tags,
        tone: 'from-amber-600 to-orange-600',
        description:
            'Reglas con las que se asigna la categoría de las sucursales (mínimos de EBITDA) y de los colaboradores (por puesto, con sus propios indicadores).',
        uses: [
            'Cifras de Rentabilidad individual del periodo',
            'Puesto, sucursal y antigüedad de MR LANA PEOPLE',
        ],
        missing: [
            '¿Un gerente sale como «Sin cartera»? Su puesto todavía no tiene un esquema propio.',
            '¿Cambiaste los mínimos de sucursal y la radiografía no cambió? Vuelve a generarla.',
        ],
        paths: ['/categorias'],
        topics: ['Sucursales', 'Colaboradores por puesto', 'Vista previa'],
    },
    {
        id: 'sucursales',
        access: ['sucursales'],
        tourId: null,
        label: 'Sucursales',
        icon: Building2,
        tone: 'from-sky-600 to-cyan-600',
        description:
            'Cuáles sucursales son oficiales en el reporte financiero y desde / hasta qué periodo operan. Al cerrar una, su cartera residual deja de sumar en los periodos siguientes.',
        uses: [
            'Último cobro y última colocación de cada sucursal (Lendus)',
            'Periodos de la empresa para la apertura y el cierre',
        ],
        missing: [
            '¿Una sucursal cerrada sigue saliendo? Ponle el periodo de cierre aquí.',
            '¿No aparece una sucursal nueva? Márcala como oficial.',
        ],
        paths: ['/sucursales'],
        topics: ['Oficiales', 'Apertura y cierre'],
    },
    {
        id: 'usuarios',
        access: ['usuarios', 'roles'],
        tourId: 'usuarios',
        label: 'Usuarios y accesos',
        icon: ShieldCheck,
        tone: 'from-slate-600 to-slate-800',
        description: 'Usuarios, roles y permisos por módulo y acción.',
        uses: [
            'Cuentas de usuario',
            'Roles de sistema y personalizados',
            'Módulos y acciones de cada rol',
        ],
        missing: [
            '¿Alguien no ve un módulo? Revisa los permisos de su rol en Roles.',
            '¿No recibió su invitación? Revisa su estado en la tabla de usuarios.',
        ],
        paths: ['/usuarios', '/roles'],
        topics: ['Roles', 'Permisos', 'Correo de bienvenida'],
    },
    {
        id: 'okr',
        access: ['okr'],
        tourId: 'okr',
        label: 'OKR',
        icon: Target,
        tone: 'from-violet-500 to-purple-700',
        description:
            'Objetivos por sucursal y gestor: línea base, metas, seguimiento, Cartas Compromiso y Warnings.',
        uses: [
            'Metas que capturas',
            'Reportería del periodo',
            'Colocación semanal que subes por sucursal',
        ],
        missing: [
            '¿Un avance sale en cero o «sin dato»? Sube la colocación de la semana.',
            'También puedes usar «Recalcular con Reportería» en el detalle del OKR.',
        ],
        paths: ['/okr'],
        topics: [
            'Línea base',
            'Metas por gestor',
            'Carta Compromiso',
            'Warnings',
        ],
    },
    {
        id: 'configuracion',
        tourId: 'configuracion',
        label: 'Configuración',
        icon: Settings,
        tone: 'from-zinc-500 to-zinc-700',
        description:
            'Tu perfil, contraseña, verificación en dos pasos y apariencia.',
        uses: [
            'Tu cuenta: nombre, correo y contraseña',
            'Verificación en dos pasos y apariencia',
        ],
        missing: ['¿No puedes cambiar un dato? Pide ayuda a un administrador.'],
        paths: ['/settings'],
        topics: ['Perfil', 'Seguridad'],
    },
    {
        id: 'general',
        access: ['carga', 'reportes'],
        tourId: null,
        label: 'Flujo general',
        icon: BarChart3,
        tone: 'from-cyan-500 to-sky-600',
        description: 'De la carga de archivos al reporte final, paso a paso.',
        uses: ['Periodos', 'Archivos fuente', 'Radiografía generada'],
        missing: [
            'Sigue el orden: Periodos → Carga de archivos → Generar reporte → Reportes mensuales.',
        ],
        paths: [],
        manualStep: 's2',
        topics: ['Inicio rápido'],
    },
];

export function moduleForPath(pathname: string): GuideModule | null {
    return (
        GUIDE_MODULES.find((m) =>
            m.paths.some((p) => pathname === p || pathname.startsWith(p + '/')),
        ) ?? null
    );
}

export function moduleById(id: string | null | undefined): GuideModule | null {
    return GUIDE_MODULES.find((m) => m.id === id) ?? null;
}

/**
 * Fase 8.13 (15-oct-2026): la guía solo ofrece módulos que el rol del usuario
 * puede abrir — nunca un recorrido sobre una pantalla que le responderá 403.
 */
export function guideModulesFor(
    allowed: readonly string[] | null | undefined,
): GuideModule[] {
    const list = allowed ?? [];

    return GUIDE_MODULES.filter(
        (m) => !m.access || m.access.some((key) => list.includes(key)),
    );
}

/** Recorrido de bienvenida: el Dashboard si lo tiene; si no, el primer módulo permitido. */
export function welcomeTourFor(
    allowed: readonly string[] | null | undefined,
): string | null {
    return guideModulesFor(allowed).find((m) => m.tourId)?.tourId ?? null;
}
