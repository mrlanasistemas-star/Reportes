<script setup lang="ts">
/**
 * SchemeEditorDialog — alta o edición de un esquema de categorías de
 * colaboradores: nombre, puestos a los que aplica (el «General» no lleva),
 * niveles en orden con sus condiciones y la prueba «así quedaría tu gente».
 *
 * Props: open (v-model:open), scheme (null = nuevo) y los catálogos.
 * Emits: saved(message) cuando el servidor guardó el esquema.
 */
import { AlertCircle, Plus } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { useCategoryActions } from '@/composables/useCategoryActions';
import { useSchemeEditor } from '@/composables/useSchemeEditor';
import type {
    CategoryMetric,
    CategoryOperatorOption,
    CategoryPeriod,
    CategoryPosition,
    EmployeeScheme,
    LevelDraft,
    SchemeErrors,
} from '@/types/categorias';
import { MAX_LEVELS, MAX_SCHEME_NAME } from './categorias';
import LevelEditor from './LevelEditor.vue';
import PositionPicker from './PositionPicker.vue';
import SchemePreview from './SchemePreview.vue';

const props = defineProps<{
    scheme: EmployeeScheme | null;
    metrics: CategoryMetric[];
    operators: CategoryOperatorOption[];
    positions: CategoryPosition[];
    periods: CategoryPeriod[];
}>();
const emit = defineEmits<{ saved: [message: string | null] }>();
const open = defineModel<boolean>('open', { required: true });

const { saveScheme } = useCategoryActions();
const editor = useSchemeEditor(() => props.scheme);
const { draft, errors, isDefault, payload, canAddLevel, canRemoveLevel } =
    editor;

const saving = ref(false);
/** Falla que no es de un campo (red, sesión, servidor). */
const generalError = ref<string | null>(null);
/** Cambia en cada apertura para reiniciar la prueba. */
const session = ref(0);

const title = computed(() =>
    props.scheme ? `Editar «${props.scheme.name}»` : 'Nuevo esquema por puesto',
);
const errorCount = computed(() => Object.keys(errors.value).length);

async function submit(): Promise<void> {
    generalError.value = null;

    if (!editor.validate() || saving.value) {
        return;
    }

    saving.value = true;
    const res = await saveScheme(payload.value, props.scheme?.id ?? null);
    saving.value = false;

    if (res.ok) {
        open.value = false;
        emit('saved', res.message);

        return;
    }

    if (Object.keys(res.errors).length) {
        editor.setServerErrors(res.errors);
    } else {
        generalError.value =
            'No se pudo guardar. Revisa tu conexión e inténtalo de nuevo.';
    }
}

function onPreviewInvalid(serverErrors: SchemeErrors): void {
    editor.setServerErrors(serverErrors);
}

// Al abrir se parte siempre del esquema guardado (o de uno en blanco).
watch(
    open,
    (isOpen) => {
        if (isOpen) {
            editor.reset();
            generalError.value = null;
            session.value++;
        }
    },
    { immediate: true },
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[calc(100dvh-1rem)] max-w-[calc(100%-1rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl"
            @interact-outside="(e: Event) => e.preventDefault()"
        >
            <DialogHeader
                class="border-b border-border px-4 py-4 pr-12 text-left sm:px-6"
            >
                <DialogTitle class="text-base">{{ title }}</DialogTitle>
                <DialogDescription class="text-xs">
                    <template v-if="isDefault">
                        Aplica a todos los colaboradores cuyo puesto no tiene un
                        esquema propio.
                    </template>
                    <template v-else>
                        Las personas con estos puestos se evalúan con sus
                        propias reglas, no con el esquema General.
                    </template>
                </DialogDescription>
            </DialogHeader>

            <form
                id="cat-scheme-form"
                class="flex min-h-0 flex-1 flex-col gap-6 overflow-y-auto overscroll-contain px-4 py-5 sm:px-6"
                novalidate
                @submit.prevent="submit"
            >
                <!-- Datos generales -->
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="flex flex-col gap-1.5">
                        <span class="text-xs font-semibold text-foreground"
                            >Nombre del esquema</span
                        >
                        <Input
                            v-model="draft.name"
                            :maxlength="MAX_SCHEME_NAME"
                            placeholder="P. ej. Gerentes de sucursal"
                            :aria-invalid="!!errors.name"
                        />
                        <span
                            v-if="errors.name"
                            class="text-xs text-danger"
                            role="alert"
                            >{{ errors.name }}</span
                        >
                    </label>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-xs font-semibold text-foreground"
                            >Descripción
                            <span class="font-normal text-muted-foreground"
                                >(opcional)</span
                            ></span
                        >
                        <Input
                            v-model="draft.description"
                            maxlength="500"
                            placeholder="Para qué sirve o a quién evalúa"
                        />
                    </label>
                </div>

                <!-- Puestos -->
                <fieldset v-if="!isDefault" class="flex flex-col gap-2">
                    <legend class="text-xs font-semibold text-foreground">
                        Puestos a los que aplica
                    </legend>
                    <p class="text-xs text-muted-foreground">
                        Un puesto solo puede estar en un esquema.
                    </p>
                    <PositionPicker
                        v-model="draft.positions"
                        :positions="positions"
                        :scheme-id="scheme?.id ?? null"
                        :error="errors.positions"
                    />
                    <label
                        class="mt-1 flex items-start gap-3 rounded-lg border border-border px-3 py-2.5"
                    >
                        <Switch v-model="draft.is_active" class="mt-0.5" />
                        <span class="min-w-0">
                            <span
                                class="block text-sm font-medium text-foreground"
                                >Esquema activo</span
                            >
                            <span class="block text-xs text-muted-foreground"
                                >Si lo apagas, sus puestos se evalúan con el
                                esquema General hasta que lo vuelvas a
                                encender.</span
                            >
                        </span>
                    </label>
                </fieldset>

                <!-- Niveles -->
                <fieldset class="flex flex-col gap-3">
                    <legend class="text-xs font-semibold text-foreground">
                        Niveles
                    </legend>
                    <p class="text-xs text-muted-foreground">
                        Se revisan de arriba hacia abajo y gana el primero que
                        se cumple. Usa las flechas para cambiar el orden.
                    </p>
                    <ol class="flex flex-col gap-3">
                        <LevelEditor
                            v-for="(level, i) in draft.levels"
                            :key="level.uid"
                            :level="level"
                            :index="i"
                            :total="draft.levels.length"
                            :metrics="metrics"
                            :operators="operators"
                            :can-remove="canRemoveLevel"
                            :label-error="errors[`levels.${i}.label`]"
                            :conditions-error="errors[`levels.${i}.conditions`]"
                            @update:level="
                                (v: LevelDraft) => editor.updateLevel(i, v)
                            "
                            @move="(dir: -1 | 1) => editor.moveLevel(i, dir)"
                            @remove="editor.removeLevel(i)"
                        />
                    </ol>
                    <p
                        v-if="errors.levels"
                        class="text-xs text-danger"
                        role="alert"
                    >
                        {{ errors.levels }}
                    </p>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            :disabled="!canAddLevel"
                            @click="editor.addLevel"
                        >
                            <Plus aria-hidden="true" /> Agregar nivel
                        </Button>
                        <p class="text-xs text-muted-foreground">
                            {{
                                canAddLevel
                                    ? 'El nivel nuevo entra justo antes de «el resto».'
                                    : `Un esquema admite máximo ${MAX_LEVELS} niveles.`
                            }}
                        </p>
                    </div>
                </fieldset>

                <SchemePreview
                    :key="session"
                    :payload="payload"
                    :scheme-id="scheme?.id ?? null"
                    :periods="periods"
                    :validate="editor.validate"
                    @invalid="onPreviewInvalid"
                />
            </form>

            <div
                class="flex flex-col gap-2 border-t border-border bg-card px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6"
            >
                <p
                    v-if="generalError || errorCount"
                    class="flex items-start gap-1.5 text-xs text-danger"
                    role="alert"
                >
                    <AlertCircle
                        class="mt-px size-3.5 shrink-0"
                        aria-hidden="true"
                    />
                    {{
                        generalError ??
                        (errorCount === 1
                            ? 'Falta corregir un dato marcado en rojo.'
                            : `Faltan corregir ${errorCount} datos marcados en rojo.`)
                    }}
                </p>
                <span v-else aria-hidden="true" />
                <div class="flex flex-col-reverse gap-2 sm:flex-row">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="saving"
                        @click="open = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="submit"
                        form="cat-scheme-form"
                        :disabled="saving"
                    >
                        <Spinner v-if="saving" />
                        {{
                            saving
                                ? 'Guardando…'
                                : scheme
                                  ? 'Guardar cambios'
                                  : 'Crear esquema'
                        }}
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
