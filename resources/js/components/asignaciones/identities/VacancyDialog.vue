<script setup lang="ts">
/**
 * VacancyDialog — «Fue vacante»: el nombre no es una persona sino un usuario
 * creado para cubrir una ruta. Opcional: quién la cubrió (gestor, subgerente o
 * gerente) y de qué fecha a qué fecha; en esos periodos sus datos cuentan para
 * esa persona. Se pueden agregar varias coberturas (personas distintas en
 * fechas distintas).
 *
 * Modo `coverage`: solo agrega coberturas a una vacante ya registrada.
 * Emite `save` con la nota y las coberturas completas.
 */
import { Plus, Trash2, UserRoundCheck, UserX } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import DateRangeCalendar from './DateRangeCalendar.vue';
import PersonSearch from './PersonSearch.vue';
import type { DateRange, PersonOption } from './types';

const props = defineProps<{
    name: string;
    branch: string | null;
    staff: PersonOption[];
    periods: {
        id: number;
        label: string;
        start_date?: string | null;
        end_date?: string | null;
    }[];
    mode: 'new' | 'coverage';
    saving: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    save: [
        payload: {
            note: string;
            coverages: {
                employee_id: number;
                starts_on: string;
                ends_on: string;
            }[];
        },
    ];
}>();

type Row = { key: number; person: PersonOption | null; range: DateRange };

let seq = 0;
const newRow = (): Row => ({
    key: ++seq,
    person: null,
    range: { start: null, end: null },
});

const covered = ref(false);
const note = ref('');
const rows = ref<Row[]>([newRow()]);
const tried = ref(false);

watch(open, (v) => {
    if (v) {
        covered.value = props.mode === 'coverage';
        note.value = '';
        rows.value = [newRow()];
        tried.value = false;
    }
});

/** Error de una cobertura (o null si está completa). */
const rowError = (r: Row) =>
    !r.person
        ? 'Elige quién la cubrió.'
        : !r.range.start || !r.range.end
          ? 'Elige desde y hasta qué fecha.'
          : null;

const valid = computed(
    () => !covered.value || rows.value.every((r) => !rowError(r)),
);

function submit() {
    tried.value = true;

    if (!valid.value || props.saving) {
        return;
    }

    emit('save', {
        note: note.value.trim(),
        coverages: covered.value
            ? rows.value.map((r) => ({
                  employee_id: r.person!.employee_id as number,
                  starts_on: r.range.start as string,
                  ends_on: r.range.end as string,
              }))
            : [],
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
            <DialogTitle>
                {{ mode === 'new' ? 'Fue vacante' : 'Quién cubrió la vacante' }}
            </DialogTitle>
            <DialogDescription>
                <strong class="text-foreground">{{ name }}</strong>
                <template v-if="branch"> · {{ branch }}</template>
                <span class="mt-1 block">
                    {{
                        mode === 'new'
                            ? 'No es una persona: es un usuario creado para cubrir una ruta sin gestor. En los reportes se verá como «Vacante».'
                            : 'En las fechas que indiques, los ingresos y gastos de la vacante cuentan para esa persona.'
                    }}
                </span>
            </DialogDescription>

            <div class="space-y-5">
                <!-- ¿Alguien la cubrió? -->
                <div
                    v-if="mode === 'new'"
                    class="grid gap-2 sm:grid-cols-2"
                    role="radiogroup"
                    aria-label="¿Alguien cubrió la vacante?"
                >
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="!covered"
                        :class="[
                            'flex items-start gap-3 rounded-xl border p-3 text-left transition',
                            !covered
                                ? 'border-primary bg-primary/5 ring-2 ring-primary/20'
                                : 'border-border hover:border-primary/40',
                        ]"
                        @click="covered = false"
                    >
                        <UserX
                            class="mt-0.5 size-5 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span>
                            <span class="block text-sm font-semibold"
                                >Nadie la cubrió</span
                            >
                            <span class="block text-xs text-muted-foreground"
                                >Sus cifras quedan como «Vacante».</span
                            >
                        </span>
                    </button>
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="covered"
                        :class="[
                            'flex items-start gap-3 rounded-xl border p-3 text-left transition',
                            covered
                                ? 'border-primary bg-primary/5 ring-2 ring-primary/20'
                                : 'border-border hover:border-primary/40',
                        ]"
                        @click="covered = true"
                    >
                        <UserRoundCheck
                            class="mt-0.5 size-5 shrink-0 text-primary"
                            aria-hidden="true"
                        />
                        <span>
                            <span class="block text-sm font-semibold"
                                >Alguien la cubrió</span
                            >
                            <span class="block text-xs text-muted-foreground"
                                >Gestor, subgerente o gerente, por un
                                tiempo.</span
                            >
                        </span>
                    </button>
                </div>

                <!-- Coberturas -->
                <div v-if="covered" class="space-y-4">
                    <div
                        v-for="(r, i) in rows"
                        :key="r.key"
                        class="space-y-3 rounded-xl border border-border p-4"
                    >
                        <div class="flex items-center justify-between">
                            <p class="text-sm font-semibold">
                                Cobertura {{ i + 1 }}
                            </p>
                            <button
                                v-if="rows.length > 1"
                                type="button"
                                class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-danger"
                                :aria-label="`Quitar cobertura ${i + 1}`"
                                @click="rows.splice(i, 1)"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                        <PersonSearch
                            :options="staff"
                            label="¿Quién la cubrió?"
                            placeholder="Busca a la persona por nombre o sucursal…"
                            @select="(p) => (r.person = p)"
                        />
                        <div>
                            <p
                                class="mb-1 text-xs font-medium text-muted-foreground"
                            >
                                ¿De qué fecha a qué fecha?
                            </p>
                            <DateRangeCalendar
                                v-model="r.range"
                                :periods="periods"
                            />
                        </div>
                        <p
                            v-if="tried && rowError(r)"
                            class="text-xs font-medium text-danger"
                            role="alert"
                        >
                            {{ rowError(r) }}
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="rows.push(newRow())"
                    >
                        <Plus aria-hidden="true" />
                        Otra persona la cubrió en otras fechas
                    </Button>
                    <p class="text-xs text-muted-foreground">
                        Se asigna el periodo completo que toque el rango. Si dos
                        personas tocan el mismo periodo, cuenta la que cubrió
                        más días.
                    </p>
                </div>

                <div v-if="mode === 'new'">
                    <label
                        for="vacancy-note"
                        class="mb-1 block text-xs font-medium text-muted-foreground"
                        >Nota (opcional)</label
                    >
                    <textarea
                        id="vacancy-note"
                        v-model="note"
                        rows="2"
                        maxlength="400"
                        class="app-textarea w-full"
                        placeholder="Ej. Ruta sin gestor de agosto a octubre."
                    />
                </div>

                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="saving"
                        @click="open = false"
                        >Cancelar</Button
                    >
                    <Button type="button" :disabled="saving" @click="submit">
                        {{
                            saving
                                ? 'Guardando…'
                                : mode === 'new'
                                  ? 'Guardar vacante'
                                  : 'Guardar cobertura'
                        }}
                    </Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
