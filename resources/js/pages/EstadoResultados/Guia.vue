<script setup lang="ts">
/**
 * Guía «¿Cómo se calcula el Estado de Resultados?» (EstadoResultadosController::guide).
 *
 * Página de consulta, solo orquesta: reproduce en HTML las dos infografías
 * aprobadas (Arquitectura y Ejemplo práctico, docs/estado-resultados) y agrega
 * lo propio del sistema: retiros de Dirección General y socios, sus 3 tipos y
 * las reglas automáticas del catálogo de conceptos. No lee datos del reporte.
 */
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Calculator, Layers } from 'lucide-vue-next';
import { ref } from 'vue';
import AppPageHeader from '@/components/app/AppPageHeader.vue';
import GuideCascade from '@/components/estado-resultados/guia/GuideCascade.vue';
import GuideDgTypes from '@/components/estado-resultados/guia/GuideDgTypes.vue';
import GuideExample from '@/components/estado-resultados/guia/GuideExample.vue';
import GuideKeys from '@/components/estado-resultados/guia/GuideKeys.vue';
import GuideOutside from '@/components/estado-resultados/guia/GuideOutside.vue';
import GuideRules from '@/components/estado-resultados/guia/GuideRules.vue';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';

/** Layout de la app con la miga de pan del módulo. */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Estado de Resultados', href: '/estado-resultados' },
            {
                title: 'Cómo se calcula',
                href: '/estado-resultados/como-se-calcula',
            },
        ],
    },
});

/** Vista activa: arquitectura (cascada explicada) o ejemplo práctico (con cifras). */
const view = ref<string>('arquitectura');
</script>

<template>
    <Head title="¿Cómo se calcula el Estado de Resultados?" />
    <div class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
        <AppPageHeader
            title="¿Cómo se calcula el Estado de Resultados?"
            subtitle="Qué entra en cada línea del Estado de Resultados, en qué orden se resta y qué se queda fuera."
        >
            <template #actions>
                <Button variant="outline" size="sm" as-child>
                    <Link href="/estado-resultados">
                        <ArrowLeft /> Volver al Estado de Resultados
                    </Link>
                </Button>
            </template>
        </AppPageHeader>

        <!-- Título tipo infografía -->
        <header class="text-center">
            <h2
                class="text-2xl leading-tight font-black tracking-tight uppercase sm:text-4xl"
            >
                <template v-if="view === 'arquitectura'"
                    >Arquitectura del</template
                >
                <template v-else>Ejemplo práctico del</template>
                <span
                    class="block bg-gradient-to-r from-green-500 via-emerald-500 to-cyan-400 bg-clip-text text-transparent sm:inline"
                >
                    Estado de Resultados</span
                >
            </h2>
        </header>

        <Tabs v-model="view" class="gap-5">
            <TabsList class="mx-auto">
                <TabsTrigger value="arquitectura">
                    <Layers /> Arquitectura
                </TabsTrigger>
                <TabsTrigger value="ejemplo">
                    <Calculator /> Ejemplo práctico
                </TabsTrigger>
            </TabsList>
            <TabsContent value="arquitectura">
                <GuideCascade />
            </TabsContent>
            <TabsContent value="ejemplo">
                <GuideExample />
            </TabsContent>
        </Tabs>

        <div class="grid gap-4 lg:grid-cols-2">
            <GuideOutside />
            <GuideKeys />
        </div>
        <GuideDgTypes />
        <GuideRules />
    </div>
</template>
