<script setup lang="ts">
/**
 * UserSummaryCards — franja de indicadores del módulo Usuarios: cuántos hay en
 * cada estado de acceso e invitación (una sola superficie, AppKpiStrip).
 *
 * Se usa en pages/usuarios/Index (pestaña Resumen).
 *
 * Props:
 * - users: usuarios sobre los que se cuenta.
 */
import { computed } from 'vue';
import AppKpi from '@/components/app/AppKpi.vue';
import AppKpiStrip from '@/components/app/AppKpiStrip.vue';
import type { UserRow } from './users';

const props = defineProps<{ users: UserRow[] }>();

/** Conteos por estado. */
const counts = computed(() => {
    const u = props.users;

    return {
        total: u.length,
        admins: u.filter((x) => x.role === 'admin').length,
        enabled: u.filter((x) => x.access === 'enabled').length,
        pending: u.filter((x) => x.access === 'pending').length,
        failed: u.filter((x) => x.invitation.status === 'failed').length,
        blocked: u.filter((x) => x.access === 'blocked').length,
    };
});
</script>

<template>
    <AppKpiStrip :columns="5">
        <AppKpi
            label="Usuarios"
            :value="counts.total"
            :meta="`${counts.admins} administrador(es)`"
            emphasis
        />
        <AppKpi
            label="Acceso habilitado"
            :value="counts.enabled"
            meta="Usan los módulos de su rol"
        />
        <AppKpi
            label="Pendientes de activación"
            :value="counts.pending"
            :tone="counts.pending > 0 ? 'warning' : 'default'"
            meta="Esperan que alguien los active"
        />
        <AppKpi
            label="Invitaciones con error"
            :value="counts.failed"
            :tone="counts.failed > 0 ? 'danger' : 'default'"
            meta="Reintenta el envío en la lista"
        />
        <AppKpi
            label="Cuentas bloqueadas"
            :value="counts.blocked"
            meta="No pueden iniciar sesión"
        />
    </AppKpiStrip>
</template>
