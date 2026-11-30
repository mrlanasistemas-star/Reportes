<script setup lang="ts">
/**
 * GuideModuleDetail — «Qué necesita» y «Si algo falta» de un módulo, como dos
 * listas cortas con icono (una idea por renglón).
 *
 * Lo usan GuideModuleDialog (detalle al abrir una tarjeta) y el módulo
 * enfocado de pages/SystemGuide/Index.
 *
 * Props:
 * - module: textos `uses` y `missing` del módulo (tour/modules.ts).
 */
import { CircleCheck, Wrench } from 'lucide-vue-next';
import { useId } from 'vue';
import type { GuideModule } from '@/tour/modules';

defineProps<{ module: Pick<GuideModule, 'uses' | 'missing'> }>();

/** Prefijo único: el detalle puede estar dos veces en pantalla (enfocado + diálogo). */
const uid = useId();
</script>

<template>
    <div class="grid gap-5 sm:grid-cols-2 sm:gap-6">
        <section :aria-labelledby="`${uid}-needs`">
            <h3
                :id="`${uid}-needs`"
                class="text-[13px] font-medium text-muted-foreground"
            >
                Qué necesita
            </h3>
            <ul class="mt-2 space-y-2">
                <li
                    v-for="item in module.uses"
                    :key="item"
                    class="flex gap-2.5 text-sm leading-6 text-foreground"
                >
                    <CircleCheck
                        class="mt-1 size-4 shrink-0 text-primary"
                        aria-hidden="true"
                    />
                    <span>{{ item }}</span>
                </li>
            </ul>
        </section>
        <section :aria-labelledby="`${uid}-missing`">
            <h3
                :id="`${uid}-missing`"
                class="text-[13px] font-medium text-muted-foreground"
            >
                Si algo falta
            </h3>
            <ul class="mt-2 space-y-2">
                <li
                    v-for="item in module.missing"
                    :key="item"
                    class="flex gap-2.5 text-sm leading-6 text-foreground"
                >
                    <Wrench
                        class="mt-1 size-4 shrink-0 text-warning"
                        aria-hidden="true"
                    />
                    <span>{{ item }}</span>
                </li>
            </ul>
        </section>
    </div>
</template>
