<script setup lang="ts">
/**
 * ArchivosDropzone — zona para arrastrar o seleccionar los Excel de la calculadora
 * (carteras «Saldos por Cliente» e «Ingresos Cobranza»).
 *
 * Se usa en pages/EfectividadCobranza/Index. Estados: reposo, cursor encima,
 * arrastrando archivos (borde de marca) y subiendo ("Leyendo archivo X de Y"
 * con barra de avance; bloquea nuevas selecciones). La lista de archivos ya
 * cargados la pinta ResumenFuentes.
 *
 * Props:
 * - subiendo: hay una carga en curso (deshabilita la zona).
 * - progreso: archivo actual, total y nombre del que se está leyendo.
 * - maxMb: tamaño máximo permitido por archivo, en MB (solo informativo).
 *
 * Emits:
 * - archivos: lista de archivos elegidos o soltados.
 */
import { FileSpreadsheet, Loader2, Upload } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';

const props = defineProps<{
    subiendo: boolean;
    progreso: { actual: number; total: number; nombre: string } | null;
    maxMb: number;
}>();

const emit = defineEmits<{ archivos: [File[]] }>();

/**
 * Contador de dragenter/dragleave: los hijos de la zona disparan sus propios
 * eventos, así que solo se apaga el resaltado cuando el cursor sale de verdad.
 */
const profundidad = ref(0);
/** true mientras se arrastran archivos sobre la zona (resalta el borde). */
const arrastrando = computed(() => profundidad.value > 0);
/** Referencia al <input type="file"> oculto. */
const input = ref<HTMLInputElement | null>(null);

/** Avance de la subida en porcentaje (archivos terminados / total). */
const avance = computed(() =>
    props.progreso
        ? Math.round(((props.progreso.actual - 1) / props.progreso.total) * 100)
        : 0,
);

/** Abre el selector de archivos (si no hay una subida en curso). */
function abrir() {
    if (!props.subiendo) {
        input.value?.click();
    }
}

/**
 * Emite los archivos recibidos (si hay) y limpia el input para permitir
 * volver a elegir el mismo archivo.
 * @param lista archivos del input o del arrastre
 */
function recibir(lista: FileList | null | undefined) {
    const archivos = Array.from(lista ?? []);

    if (archivos.length) {
        emit('archivos', archivos);
    }

    if (input.value) {
        input.value.value = '';
    }
}

/** Entra un arrastre a la zona (o a uno de sus hijos). */
function entrar() {
    if (!props.subiendo) {
        profundidad.value++;
    }
}

/** Sale un arrastre de la zona (o de uno de sus hijos). */
function salir() {
    profundidad.value = Math.max(0, profundidad.value - 1);
}

/** Maneja el drop: quita el resaltado y procesa los archivos soltados. */
function soltar(e: DragEvent) {
    profundidad.value = 0;

    if (!props.subiendo) {
        recibir(e.dataTransfer?.files);
    }
}
</script>

<template>
    <div
        :aria-busy="subiendo ? 'true' : undefined"
        class="flex flex-col items-center gap-4 rounded-lg border border-dashed px-5 py-6 text-center transition-colors duration-150 sm:flex-row sm:text-left"
        :class="[
            arrastrando ? 'border-primary bg-selected' : 'border-input bg-card',
            subiendo
                ? 'cursor-progress'
                : 'cursor-pointer hover:border-foreground/25 hover:bg-hover',
        ]"
        @click="abrir"
        @dragenter.prevent="entrar"
        @dragover.prevent
        @dragleave.prevent="salir"
        @drop.prevent="soltar"
    >
        <!-- Selector de archivos oculto; se abre con el botón o con clic en la zona -->
        <input
            ref="input"
            type="file"
            multiple
            accept=".xlsx,.xlsm,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            class="hidden"
            @change="recibir(($event.target as HTMLInputElement).files)"
        />

        <span
            class="grid size-10 shrink-0 place-items-center rounded-lg border bg-card transition-colors duration-150"
            :class="
                arrastrando || subiendo
                    ? 'border-primary/40 text-primary'
                    : 'text-muted-foreground'
            "
            aria-hidden="true"
        >
            <Loader2 v-if="subiendo" class="size-5 animate-spin" />
            <Upload v-else class="size-5" />
        </span>

        <!-- Estado de carga: archivo actual y barra de avance -->
        <div
            v-if="subiendo && progreso"
            class="w-full min-w-0 flex-1 space-y-2"
            role="status"
            aria-live="polite"
        >
            <div>
                <p class="text-sm font-medium text-foreground">
                    Leyendo archivo {{ progreso.actual }} de
                    {{ progreso.total }}…
                </p>
                <p
                    class="truncate text-xs text-muted-foreground"
                    :title="progreso.nombre"
                >
                    {{ progreso.nombre }}
                </p>
            </div>
            <div
                class="h-1 w-full max-w-md overflow-hidden rounded-full bg-muted max-sm:mx-auto"
                role="progressbar"
                :aria-valuenow="avance"
                aria-valuemin="0"
                aria-valuemax="100"
                aria-label="Avance de la carga"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-300 ease-out"
                    :style="{ width: `${avance}%` }"
                />
            </div>
        </div>

        <!-- Estado inicial: instrucciones de qué archivos subir -->
        <template v-else>
            <div class="min-w-0 flex-1">
                <p class="text-sm font-medium text-foreground">
                    {{
                        arrastrando
                            ? 'Suelta los archivos para cargarlos'
                            : 'Arrastra aquí tus archivos o selecciónalos'
                    }}
                </p>
                <p class="mt-1 text-xs leading-relaxed text-muted-foreground">
                    Puedes elegir todos a la vez: las carteras «Saldos por
                    Cliente», el «Ingresos Cobranza» de la semana y, si lo
                    tienes, el «Ingresos Cobranza» histórico (semanas
                    anteriores). Las fechas se leen del contenido, no del
                    nombre.
                </p>
                <p
                    class="mt-1.5 inline-flex items-center gap-1.5 text-xs text-muted-foreground"
                >
                    <FileSpreadsheet class="size-3.5" aria-hidden="true" />
                    Excel .xlsx · máximo {{ maxMb }} MB por archivo
                </p>
            </div>
            <Button
                variant="outline"
                class="shrink-0"
                :disabled="subiendo"
                @click.stop="abrir"
            >
                <Upload class="size-4" aria-hidden="true" />
                Seleccionar archivos
            </Button>
        </template>
    </div>
</template>
