<script setup lang="ts">
/**
 * ConnectPanel — estado «sin conexión con Chat Manager» (faltan la URL o el
 * token en el servidor). Breve: qué falta y quién lo configura.
 */
import { PlugZap } from 'lucide-vue-next';
import AppEmptyState from '@/components/app/AppEmptyState.vue';
</script>

<template>
    <AppEmptyState
        title="Conecta Chat Manager"
        message="Mesa de Control se lee de Chat Manager. Un administrador debe definir CHATMANAGER_API_URL y CHATMANAGER_API_TOKEN (token con permiso control-desk:read) en el servidor."
    >
        <template #icon>
            <PlugZap />
        </template>
    </AppEmptyState>
</template>
