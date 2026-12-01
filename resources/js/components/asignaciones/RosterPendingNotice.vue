<script setup lang="ts">
/**
 * RosterPendingNotice — aviso ÚNICO cuando la plantilla del periodo aún no se
 * calcula: explica qué falta y lleva a Carga de archivos (Histórico general)
 * para ejecutar «Actualizar BD». Sustituye los avisos repetidos por sección.
 *
 * Props:
 * - periodLabel: periodo seleccionado.
 */
import { Link } from '@inertiajs/vue3';
import { DatabaseZap } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';

defineProps<{ periodLabel: string | null }>();
</script>

<template>
    <div
        class="app-banner app-banner-warning flex-col sm:flex-row sm:items-center"
        role="status"
    >
        <DatabaseZap aria-hidden="true" />
        <p class="min-w-0 flex-1">
            La plantilla de
            <strong>{{ periodLabel || 'este periodo' }}</strong> aún no está
            calculada: no hay altas ni bajas que mostrar.
        </p>
        <Button as-child size="sm" variant="outline" class="shrink-0">
            <Link href="/historico-general">Ir a Actualizar BD</Link>
        </Button>
    </div>
</template>
