/**
 * Identidad visual de cada etapa del flujo Histórico general: un ícono por etapa,
 * compartido por el stepper (WorkflowStepper) y por el encabezado de cada etapa
 * (SectionHeader), para que el usuario reconozca la etapa por su forma.
 */
import {
    Database,
    Download,
    Eye,
    FileCog,
    FolderUp,
    ReceiptText,
    SlidersHorizontal,
    TriangleAlert,
} from 'lucide-vue-next';
import type { Component } from 'vue';

/** Ícono por clave de etapa (las mismas claves que useHistoricWorkflow). */
export const STEP_ICONS: Record<string, Component> = {
    files: FolderUp,
    load: Database,
    incidents: TriangleAlert,
    config: SlidersHorizontal,
    expenses: ReceiptText,
    generate: FileCog,
    preview: Eye,
    exports: Download,
};
