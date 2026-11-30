// Tipos y utilidades del módulo Usuarios (prioridad 8/10).
/** Estado de acceso del usuario: habilitado, pendiente de activación o bloqueado. */
export type AccessState = 'enabled' | 'pending' | 'blocked';
/** Estado del correo de invitación (aceptado = lo recibió el servidor de correo). */
export type InvitationStatus = 'pending' | 'accepted' | 'failed';

/** Estado e historial de envío de la invitación por correo de un usuario. */
export type Invitation = {
    status: InvitationStatus;
    sent_at: string | null;
    error: string | null;
    attempts: number;
    last_attempt_at: string | null;
};

/**
 * Usuario tal como lo lista la pantalla Usuarios: rol, acceso, invitación,
 * colaborador vinculado, alcance por sucursal, URL de cada acción (generadas
 * por el backend) y permisos `can` del usuario actual sobre esta fila.
 */
export type UserRow = {
    id: number;
    name: string;
    email: string;
    role: string;
    role_name: string;
    access: AccessState;
    access_enabled_at: string | null;
    disabled_at: string | null;
    last_login_at: string | null;
    created_at: string | null;
    invitation: Invitation;
    objectives_count: number;
    employee_id: number | null;
    employee_name: string | null;
    employee_is_active: boolean | null;
    current_branch: string | null;
    /** Fase 6.4 — alcance por sucursal (DataScopeService::describe). */
    data_scope: UserDataScope;
    is_self: boolean;
    is_last_admin: boolean;
    urls: {
        enable_access: string;
        disable_access: string;
        toggle_disabled: string;
        reset_password: string;
        resend_invitation: string;
        update_role: string;
        link_employee: string;
        update_branch_scope: string;
    };
    can: {
        manage_access: boolean;
        reset_password: boolean;
        invite: boolean;
        change_role: boolean;
        link_employee: boolean;
        change_branch_scope: boolean;
    };
};

/** Modo elegible de alcance: todas las sucursales o sucursales específicas. */
export type BranchScopeMode = 'all' | 'branches';
/** Sucursal seleccionable en el alcance. */
export type BranchOption = { id: number; name: string };
/** Alcance por sucursal vigente del usuario, con su etiqueta legible. */
export type UserDataScope = {
    mode: 'admin' | 'all' | 'branches' | 'legacy';
    general: boolean;
    branch_ids: number[];
    label: string;
};

/** Rol que se ofrece al crear un usuario o cambiarle el rol (assignable/grantable indican si se puede elegir). */
export type UserRoleOption = {
    key: string;
    name: string;
    description: string | null;
    base_level: string;
    is_system: boolean;
    modules_count: number;
    assignable: boolean;
    grantable: boolean;
};

/** Colaborador (identidad canónica) que se puede vincular a un usuario. */
export type LinkableEmployee = {
    id: number;
    full_name: string;
    /** Número de empleado / clave (NOI o código de directorio). */
    employee_code: string | null;
    position: string | null;
    is_active: boolean;
    current_branch: string | null;
    linked_user_id: number | null;
    /** Nº de registros históricos que esta identidad canónica consolida. */
    records: number;
};

/** Registro de la bitácora de cambios de usuarios y roles. */
export type AuditEntry = {
    id: number;
    type: 'user' | 'role';
    action: string;
    label: string;
    actor: string;
    target: string;
    old_value: string | null;
    new_value: string | null;
    detail: string | null;
    at: string;
};

/** Variante de Badge (components/ui/badge) que usa cada estado. */
export type StatusVariant = 'success' | 'warning' | 'danger' | 'info' | 'muted';

/** Etiqueta, explicación y variante de Badge de cada estado de acceso. */
export const ACCESS_META: Record<
    AccessState,
    { label: string; hint: string; variant: StatusVariant }
> = {
    enabled: {
        label: 'Habilitado',
        hint: 'Puede iniciar sesión y usar los módulos de su rol.',
        variant: 'success',
    },
    pending: {
        label: 'Pendiente de activación',
        hint: 'Puede iniciar sesión, pero el módulo OKR queda bloqueado hasta que se active su acceso.',
        variant: 'warning',
    },
    blocked: {
        label: 'Bloqueado',
        hint: 'No puede iniciar sesión en ningún módulo.',
        variant: 'danger',
    },
};

/**
 * Etiqueta, variante y aclaración de cada estado de invitación. En la tabla
 * se muestra como ícono; `label` y `hint` van en su tooltip.
 */
export const INVITATION_META: Record<
    InvitationStatus,
    { label: string; hint: string; variant: StatusVariant }
> = {
    pending: {
        label: 'Invitación pendiente',
        hint: 'Aún no se envía el correo de bienvenida.',
        variant: 'muted',
    },
    accepted: {
        label: 'Aceptada por el servidor de correo',
        hint: 'El servidor tomó el mensaje para enviarlo; no confirma que la persona lo haya recibido.',
        variant: 'info',
    },
    failed: {
        label: 'Error de envío',
        hint: 'El correo no salió. Reintenta el envío (se genera una contraseña temporal nueva).',
        variant: 'danger',
    },
};

/** Iniciales (hasta 2) de un nombre para el avatar; "?" si no hay nombre. */
export function initialsOf(name: string): string {
    return (
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((p) => p[0]?.toUpperCase() ?? '')
            .join('') || '?'
    );
}

/** El actor tiene al menos una acción permitida sobre el usuario. */
export function hasAnyAction(u: UserRow): boolean {
    const c = u.can;

    return (
        c.manage_access ||
        c.reset_password ||
        c.change_role ||
        c.link_employee ||
        c.invite ||
        c.change_branch_scope
    );
}

/** Explica por qué no hay acciones sobre un usuario (cuenta propia, único admin o permisos). */
export function noActionsHint(u: UserRow): string {
    if (u.is_self) {
        return 'Tu propia cuenta se administra en Configuración.';
    }

    return u.is_last_admin
        ? 'Es el único administrador habilitado.'
        : 'Tu rol no permite modificar este usuario.';
}

/**
 * Formatea una fecha/hora del backend en es-MX (p. ej. "05 nov 2026, 10:30").
 * Devuelve "—" si viene vacía y el texto original si no es una fecha válida.
 */
export function formatDateTime(value: string | null): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value.replace(' ', 'T'));

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString('es-MX', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/** Formato relativo en es-MX: «hace 5 minutos», «ayer», «hace 3 días». */
const RELATIVE = new Intl.RelativeTimeFormat('es-MX', { numeric: 'auto' });
const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['week', 604_800],
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
];

/**
 * Tiempo relativo de una fecha del backend respecto a `now` («hace 3 días»).
 * Devuelve "—" si viene vacía y el texto original si no es una fecha válida.
 */
export function relativeTime(value: string | null, now = Date.now()): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value.replace(' ', 'T'));

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    const seconds = Math.round((date.getTime() - now) / 1000);

    for (const [unit, size] of UNITS) {
        if (Math.abs(seconds) >= size) {
            return RELATIVE.format(Math.trunc(seconds / size), unit);
        }
    }

    return 'hace un momento';
}

/** Escapa caracteres HTML para insertar texto seguro en el html de SweetAlert2. */
export function escapeHtml(v: string): string {
    return v.replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c] as string,
    );
}

/** Contraseña aleatoria legible (sin caracteres ambiguos) para el botón "Generar". */
export function generatePassword(length = 14): string {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    const bytes = new Uint32Array(length);
    crypto.getRandomValues(bytes);

    return Array.from(bytes, (b) => chars[b % chars.length]).join('');
}
