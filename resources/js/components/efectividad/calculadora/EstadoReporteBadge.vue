<script setup lang="ts">
/**
 * EstadoReporteBadge — insignia "Reporte conciliado" (verde) o "Reporte
 * preliminar" (ámbar) según el estado de la auditoría del cálculo.
 *
 * Se usa en ControlTrazabilidad y ResultadoHero. Al pasar el cursor muestra
 * el texto explicativo del estado.
 *
 * Props:
 * - auditoria: control del cálculo (se usan `estado` y `estado_texto`).
 */
import { ShieldAlert, ShieldCheck } from 'lucide-vue-next';
import { Badge } from '@/components/ui/badge';
import type { Auditoria } from './types';

defineProps<{ auditoria: Auditoria }>();
</script>

<template>
    <Badge
        :variant="auditoria.estado === 'CONCILIADO' ? 'success' : 'warning'"
        :title="auditoria.estado_texto"
    >
        <ShieldCheck
            v-if="auditoria.estado === 'CONCILIADO'"
            aria-hidden="true"
        />
        <ShieldAlert v-else aria-hidden="true" />
        {{
            auditoria.estado === 'CONCILIADO'
                ? 'Reporte conciliado'
                : 'Reporte preliminar'
        }}
    </Badge>
</template>
