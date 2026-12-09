<script setup lang="ts">
/**
 * SchemePreviewDialog — reparto de la gente con un esquema YA guardado (botón
 * «Ver reparto» de su tarjeta). Solo consulta; sirve también a quien no puede
 * editar.
 */
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type {
    CategoryPeriod,
    EmployeeScheme,
    SchemePayload,
} from '@/types/categorias';
import SchemePreview from './SchemePreview.vue';

const props = defineProps<{
    scheme: EmployeeScheme | null;
    periods: CategoryPeriod[];
}>();
const open = defineModel<boolean>('open', { required: true });

const payload = computed<SchemePayload | null>(() =>
    props.scheme
        ? {
              name: props.scheme.name,
              description: props.scheme.description ?? '',
              positions: props.scheme.positions,
              is_active: props.scheme.is_active,
              levels: props.scheme.levels.map((l) => ({
                  label: l.label,
                  color: l.color,
                  conditions: l.conditions ?? [],
              })),
          }
        : null,
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-w-[calc(100%-1rem)] gap-4 p-4 sm:max-w-xl sm:p-6"
        >
            <DialogHeader class="pr-8 text-left">
                <DialogTitle class="text-base"
                    >Reparto con «{{ scheme?.name }}»</DialogTitle
                >
                <DialogDescription class="text-xs">
                    Cuántas personas caen en cada nivel con las reglas
                    guardadas.
                </DialogDescription>
            </DialogHeader>
            <SchemePreview
                v-if="open && scheme && payload"
                :key="scheme.id"
                :payload="payload"
                :scheme-id="scheme.id"
                :periods="periods"
                auto
            />
        </DialogContent>
    </Dialog>
</template>
