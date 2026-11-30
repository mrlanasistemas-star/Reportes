<script setup lang="ts">
/**
 * BulkPasswordBar — barra que aparece al seleccionar usuarios en la lista.
 *
 * Se usa en pages/usuarios/Index. Solo se muestra si hay seleccionados.
 *
 * Props:
 * - assignUrl: URL (route()) a la que se envía el POST con `user_ids`.
 *
 * v-model:
 * - selected: ids de los usuarios seleccionados; se vacía al asignar con éxito.
 */
// Barra de acción masiva: asigna contraseña nueva a los usuarios seleccionados.
// El backend genera las contraseñas, cierra sus sesiones y deja listo un Excel
// de descarga ÚNICA (Nombre, Usuario, Contraseña, Correo, Sucursal).
import { router } from '@inertiajs/vue3';
import { KeyRound, Loader2, X } from 'lucide-vue-next';
import { ref } from 'vue';
import { showDialog } from '@/components/feedback/ConfirmDialog';
import { Button } from '@/components/ui/button';

const props = defineProps<{ assignUrl: string }>();
const selected = defineModel<number[]>('selected', { required: true });
/** Indica que la petición de asignación está en curso. */
const processing = ref(false);

/** Pide confirmación y envía los usuarios seleccionados para asignarles contraseña nueva. */
async function assign() {
    const count = selected.value.length;
    const confirm = await showDialog('confirm', {
        icon: 'warning',
        title: `Asignar contraseña nueva a ${count} usuario${count === 1 ? '' : 's'}`,
        html: `<p>Se generará una contraseña nueva para cada uno. <b>Su contraseña actual dejará de funcionar</b> y se cerrarán sus sesiones abiertas.</p>
<p style="margin-top:.6rem">Después podrás descargar <b>una sola vez</b> el Excel con nombre, usuario, contraseña, correo y sucursal.</p>`,
        confirmText: 'Sí, asignar contraseñas',
    });

    if (!confirm.isConfirmed) {
        return;
    }

    processing.value = true;
    router.post(
        props.assignUrl,
        { user_ids: selected.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                selected.value = [];
            },
            onFinish: () => {
                processing.value = false;
            },
        },
    );
}
</script>

<template>
    <Transition
        enter-active-class="transition-[opacity,transform] duration-200 ease-out"
        enter-from-class="opacity-0 -translate-y-1"
        leave-active-class="transition-opacity duration-150 ease-out"
        leave-to-class="opacity-0"
    >
        <div
            v-if="selected.length > 0"
            role="region"
            aria-label="Acciones sobre la selección"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-success-border bg-selected px-4 py-2.5"
        >
            <p class="text-sm font-medium text-foreground tabular-nums">
                {{ selected.length }} usuario{{
                    selected.length === 1 ? '' : 's'
                }}
                seleccionado{{ selected.length === 1 ? '' : 's' }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    :disabled="processing"
                    @click="selected = []"
                >
                    <X aria-hidden="true" /> Quitar selección
                </Button>
                <Button
                    type="button"
                    size="sm"
                    :disabled="processing"
                    @click="assign"
                >
                    <Loader2 v-if="processing" class="animate-spin" />
                    <KeyRound v-else aria-hidden="true" />
                    Asignar contraseñas
                </Button>
            </div>
        </div>
    </Transition>
</template>
