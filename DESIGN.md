# DESIGN.md — Sistema visual de Reportes MR LANA

Versión 2 · 30-nov-2026 (títulos en el breadcrumb, escala de capas, catálogo de movimiento). Fuente de verdad del aspecto de la aplicación autenticada.
Tokens en `resources/js/styles/theme.css` (valores) y `resources/css/app.css` (mapeo a Tailwind,
clases `.app-*`, movimiento). Componentes compartidos en `resources/js/components/app/*` y
`resources/js/components/ui/*`.

---

## 1. Identidad

**Modo: Operate.** Es una herramienta de análisis financiero que se usa a diario. La interfaz
desaparece detrás de las cifras: la marca vive en los detalles (el verde en la acción y la
selección, la tipografía, las cifras alineadas), no en decoración.

**Dirección: «libro mayor tranquilo».** Lienzo neutro frío, superficies blancas separadas por
líneas finas, jerarquía por tamaño y peso (no por color), un solo acento. Referencias de
_actitud_ (no de copia): Linear (densidad y calma), Stripe/Ramp (cifras como protagonistas),
Raycast (respuesta inmediata).

- **Marca:** verde MR LANA `--primary` (#047857 claro / #34d399 oscuro). Logo oficial sobre placa
  blanca (`AppLogo.vue`, `AppLogoIcon.vue`) para que se lea en claro y oscuro. No se cambia.
- **El verde es para:** botón primario, elemento seleccionado/activo, foco, estado positivo.
  **No** para fondos decorativos, iconos de adorno ni hover genérico.
- **Prohibido:** gradientes morados/índigo, cristal (glassmorphism) decorativo, sombras grandes,
  texto con gradiente, barra de color en un costado de una caja redondeada, etiquetas en
  MAYÚSCULAS con tracking encima de los títulos («eyebrow»), iconos decorativos sin función,
  animaciones constantes (ping, pulsos, brillos en bucle), tarjeta dentro de tarjeta.
  **Excepción — pantallas de carga** (`#fv-route-loading`, `#fv-download-loading`,
  `ErLoadingScreen`): son el momento de marca. Ahí sí hay etiqueta superior, movimiento en bucle
  y logo animado (§10.2), porque comunican que el sistema está trabajando.

## 2. Color

Todos los colores salen de tokens; nunca HEX sueltos en componentes (excepción: series de
gráficas que replican el Excel/PDF, ver §9).

| Token (CSS)            | Utilidad Tailwind             | Claro   | Oscuro      | Uso                                                                      |
| ---------------------- | ----------------------------- | ------- | ----------- | ------------------------------------------------------------------------ |
| `--background`         | `bg-background`               | #f9fafb | #0c0c0d     | Lienzo del panel de contenido                                            |
| `--sidebar-background` | `bg-sidebar`                  | #f1f3f6 | #060607     | Marco (menú lateral) — un paso más oscuro que el lienzo                  |
| `--card`               | `bg-card`                     | #ffffff | #141415     | Superficies: tarjetas, tablas, barras, diálogos                          |
| `--popover`            | `bg-popover`                  | #ffffff | #18181a     | Menús, popovers, selects                                                 |
| `--foreground`         | `text-foreground`             | #0f172a | #f4f4f5     | Texto principal y cifras                                                 |
| `--muted-foreground`   | `text-muted-foreground`       | #5b6577 | #a1a1aa     | Etiquetas, ayudas, metadatos (≥ 4.5:1)                                   |
| `--muted`              | `bg-muted`                    | #f1f3f6 | #1c1c1e     | Encabezado de tabla, esqueletos, chips neutros                           |
| `--hover`              | `bg-hover`                    | #f3f5f8 | blanco 4 %  | Hover de filas, ítems de menú, botones outline/ghost                     |
| `--selected`           | `bg-selected`                 | #e8f5ef | verde 10 %  | Elemento seleccionado / activo con tinte de marca                        |
| `--border`             | `border-border`               | #e4e7ec | blanco 8 %  | Única forma de separar superficies                                       |
| `--input`              | `border-input`                | #d9dee6 | blanco 12 % | Borde de campos                                                          |
| `--ring`               | `ring-ring`                   | #10b981 | #34d399     | Foco visible                                                             |
| `--primary`            | `bg-primary` / `text-primary` | #047857 | #34d399     | Acción principal, selección                                              |
| `--accent`             | `bg-accent`                   | #ecfdf5 | #052e2b     | Tinte de marca heredado (se conserva; en código nuevo usa `bg-selected`) |

**Semánticos** (banners, píldoras, cifras con signo): `success`, `warning`, `danger`, `info`, cada
uno con `-soft` (fondo) y `-border`. Utilidades: `text-success`, `bg-danger-soft`,
`border-warning-border`, etc. En cifras: positivo → `text-success` solo cuando el signo es la
noticia; negativo → `text-danger`. Una cifra neutra va en `text-foreground`.

**Tokens heredados que se conservan** (alias, no borrar): `--secondary`, `--accent`,
`--destructive`, `--brand-accent`, `--sidebar-*`, `--chart-*`, `--shadow-xs…lg`.

## 3. Tipografía

- **Familia única:** Instrument Sans (`font-sans`), también en gráficas (`CHART_FONT_FAMILY`).
- **Cifras:** siempre `tabular-nums` (utilidad de Tailwind; ya incluido en `.app-kpi-value`). Las tablas lo
  heredan globalmente (`table { font-variant-numeric: tabular-nums }`). Formatos de moneda y
  porcentaje NO cambian: se usan los de `lib/format.ts` / `useFormatters`.
- **Escala (rem fijos, ratio ~1.15):**

| Rol                           | Clase                           | Tamaño / peso                   |
| ----------------------------- | ------------------------------- | ------------------------------- |
| Título de vista               | **breadcrumb** (último nivel)   | 14 px, 500, `text-foreground`   |
| Título dentro de una vista    | `.app-title` (heredado)         | 16 → 18 px, 600                 |
| Título de sección (h2)        | `.app-section-title`            | 15 px, 600                      |
| Cifra principal (1 por vista) | `AppKpi emphasis`               | 28 px, 600, tabular             |
| Cifra KPI                     | `.app-kpi-value`                | 20 px, 600, tabular             |
| Cuerpo                        | `text-sm`                       | 14 px, 400                      |
| Etiqueta de campo             | `text-[13px] font-medium`       | 13 px, 500                      |
| Metadato / ayuda              | `text-xs text-muted-foreground` | 12 px                           |
| Encabezado de tabla           | `.app-table thead th`           | 12 px, 500, **tipo de oración** |

- Sin MAYÚSCULAS forzadas en etiquetas ni encabezados de tabla. Los nombres que ya vienen en
  mayúsculas desde los datos (sucursales, colaboradores) se respetan.
- **No hay h1 visible en las páginas** (§13.1): el título vive en el breadcrumb del encabezado.
  `.app-title` queda solo para títulos dentro de una vista (p. ej. el nombre de un periodo en
  una vista previa) y ya no pasa de 18 px. Descripciones: una frase, 13 px (`.app-subtitle`).
- `.app-kicker` sigue existiendo por compatibilidad pero ya no es «eyebrow»: 12 px muted, sin
  mayúsculas. En código nuevo no se usa: el breadcrumb del encabezado ya da el contexto.

## 4. Espaciado y retícula

Base 4 px (escala de Tailwind). Grupos apretados, separación generosa entre bloques.

| Uso                          | Valor                                                                                                |
| ---------------------------- | ---------------------------------------------------------------------------------------------------- |
| Entre controles de una barra | `gap-2` (8 px)                                                                                       |
| Relleno de celda KPI         | `px-4 py-3.5` / `sm:px-5`                                                                            |
| Relleno de sección / tarjeta | `p-5` (20 px); encabezado `px-5 py-3.5`                                                              |
| Celda de tabla               | `px-4`, fila 44 px (`h-11`)                                                                          |
| Entre bloques de una página  | `space-y-5` (20 px)                                                                                  |
| Contenedor de página         | `px-4 py-5 sm:px-6 lg:px-8` dentro del panel; ancho máx. libre en tablas, `max-w-7xl` en formularios |

## 5. Radios (jerarquía, no un mismo radio en todo)

`--radius: 0.625rem` (10 px) genera la escala de Tailwind:

| Nivel                 | Valor  | Utilidad                                    | Elementos                                             |
| --------------------- | ------ | ------------------------------------------- | ----------------------------------------------------- |
| Chip                  | 6 px   | `rounded-sm`                                | Badge, píldora, checkbox grande                       |
| Control               | 8 px   | `rounded-md` / `rounded-(--radius-control)` | Botón, input, select, ítem de menú                    |
| Campo grande / banner | 10 px  | `rounded-lg`                                | `.app-input`, `.app-btn`, banner, popover, dropdown   |
| Superficie            | 14 px  | `rounded-xl`                                | Tarjeta, sección, tabla, franja KPI, barra de filtros |
| Overlay               | 14 px  | `rounded-(--radius-overlay)`                | Diálogo, SweetAlert                                   |
| Cápsula               | 999 px | `rounded-full`                              | Solo avatar, interruptor y FAB                        |

`rounded-2xl` / `rounded-3xl` ya no se usan en código nuevo.

## 6. Elevación

Se declara **una vez**: borde **o** sombra, no ambos amplios.

| Token              | Utilidad              | Uso                                             |
| ------------------ | --------------------- | ----------------------------------------------- |
| —                  | `border`              | Tarjetas, secciones, tablas, franjas (la norma) |
| `--shadow-xs`      | `shadow-soft-xs`      | Controles (botón outline, input) y `.app-card`  |
| `--shadow-md`      | `shadow-soft-md`      | Tooltip, FAB, barra fija al hacer scroll        |
| `--shadow-overlay` | `shadow-soft-overlay` | Dropdown, popover, select, toast                |
| `--shadow-lg`      | `shadow-soft-lg`      | Diálogo, hoja lateral                           |

Sombras siempre con desplazamiento vertical y difuminado suave; nunca halos de color.

### 6.1 Capas (z-index)

Una sola escala, en `app.css` (`:root`). En Tailwind: `z-(--z-sticky)`; en CSS:
`z-index: var(--z-sticky)`. **Nunca un número suelto** (`z-50`, `z-[999]`) en código nuevo.

| Token         | Valor | Qué va ahí                                                                                         |
| ------------- | ----- | -------------------------------------------------------------------------------------------------- |
| `--z-base`    | 0     | Contenido normal                                                                                   |
| `--z-raised`  | 10    | Algo superpuesto dentro de una tarjeta (columna `sticky left-0` de tabla, badge flotante)          |
| `--z-sticky`  | 20    | Barras sticky (`AppToolbar sticky`, encabezados de tabla fijos)                                    |
| `--z-chrome`  | 30    | Menú lateral de escritorio                                                                         |
| `--z-nav`     | 40    | Barra inferior móvil (`MobileBottomNav`)                                                           |
| `--z-modal`   | 50    | `Dialog`, `Sheet`, `ErModal` (velo + panel). Cada diálogo apilado sube +2 (`useModalLayer`)        |
| `--z-popover` | 100   | `SelectContent`, `DropdownMenuContent`, `PopoverContent`, `TooltipContent`, `NavigationMenu`       |
| `--z-toast`   | 1060  | SweetAlert2: `confirmDialog`/`dangerDialog` y `toast` (valor propio de SweetAlert, no se cambia)   |
| `--z-loading` | 9999  | Pantalla de carga de ruta/descarga (`#fv-route-loading`, `#fv-download-loading`, `LoadingOverlay`) |

- **Por qué los flotantes van sobre los diálogos:** un select o menú se abre _desde dentro_ de un
  diálogo u hoja y debe quedar encima (verificado: el select de «Asignar sucursal» queda sobre su
  diálogo, 100 > 53). Al revés no pasa: abrir un diálogo cierra cualquier menú abierto (Reka).
- Las barras sticky (20) nunca tapan un menú abierto (100). SweetAlert (1060) siempre queda sobre
  diálogos y hojas.
- **Colisiones:** `SelectContent`, `PopoverContent`, `DropdownMenuContent`/`SubContent` y
  `TooltipContent` traen `collisionPadding: 8` (Reka voltea o desplaza el panel dejando 8 px al
  borde) y `max-w-[calc(100vw-1rem)]`; los que pueden crecer usan la altura disponible de Reka
  (`max-h-(--reka-…-available-height)`) con scroll interno. `DialogContent` tiene
  `max-h-[calc(100dvh-2rem)] overflow-y-auto`. No los sobrescribas sin motivo.
- Un `position: sticky` dentro de un módulo usa `z-(--z-sticky)`; si algo «queda detrás» de otra
  cosa, sube de **token**, no inventes un número.

## 7. Componentes compartidos

### `components/app`

| Componente                               | Para qué                                                     | Props nuevas (opcionales)                                                     |
| ---------------------------------------- | ------------------------------------------------------------ | ----------------------------------------------------------------------------- |
| `AppPageHeader`                          | Publica el título al breadcrumb; fila compacta meta/acciones | `description` (alias de `subtitle`), `divided`, slots `meta`/`actions`/`icon` |
| `AppAnimatedNumber` **(nuevo)**          | Cifra que cuenta hasta su valor                              | `value`, `format`, `duration`                                                 |
| `v-reveal` (`app/reveal.ts`) **(nuevo)** | Aparición de una sección al hacer scroll                     | valor opcional = retraso en ms                                                |
| `AppToolbar` **(nuevo)**                 | Barra única de filtros/acciones                              | `sticky`, `label`, slot `actions`                                             |
| `AppKpiStrip` + `AppKpi` **(nuevos)**    | Franja de indicadores en una sola superficie                 | `columns`, `bare` / `label`, `value`, `meta`, `tone`, `emphasis`, `loading`   |
| `AppSectionCard`                         | Sección con encabezado                                       | `headerDivider`, slot `footer`                                                |
| `AppStatCard`                            | Indicador suelto (no en filas)                               | `tone`, `interactive`, slot `icon`                                            |
| `AppDataTableShell`                      | Marco de tabla con barra y pie                               | —                                                                             |
| `AppEmptyState`                          | Vacío que dice qué hacer                                     | `bare`, slot `icon`                                                           |

### `components/ui` (shadcn-vue / Reka)

- **Button** — variantes `default` (primario), `outline`, `secondary`, `ghost`, `link`,
  `destructive`, **`soft`** (nueva: tinte de marca). Tamaños `sm` 32 · `default` 36 · `lg` 40.
  Una sola acción `default` por zona.
- **Badge** — variantes `default`, `secondary`, `outline`, `destructive` y nuevas **`success`,
  `warning`, `danger`, `info`, `muted`**. Radio 6 px.
- **Card** — borde + `shadow-soft-xs`, relleno 20 px.
- **Input / SelectTrigger / NativeSelect** — fondo `card`, borde `input`, hover de borde, foco
  con anillo de 3 px al 25 %.
- **DropdownMenu / Select / Popover / Tooltip** — `shadow-soft-overlay`, entrada `.app-pop`
  (resorte corto desde el disparador), hover de ítem neutro (`bg-hover`), capa `--z-popover`,
  `collisionPadding` 8.
- **Dialog / Sheet** — superficie `card`, velo `slate-950/40` (oscuro `black/65`), botón cerrar
  de 28 px con hover.
- **Skeleton** — `bg-muted` con brillo (`.app-skeleton`).

### Feedback

- **Confirmación / avisos:** `components/feedback/ConfirmDialog.ts` (`confirmDialog`,
  `dangerDialog`, …). SweetAlert usa las clases `.app-swal-*` y `.app-btn-*`.
- **Toast:** `useToast` / `Toast.ts` (tarjeta con borde, radio 12 px).
- **Carga de página:** `lib/routeLoadingOverlay.ts` (sin cambios de API), capa `--z-loading`.
  Aparece si la navegación pasa de 600 ms y, una vez visible, dura al menos 450 ms (sin
  parpadeo). Descargas: `lib/downloadOverlay.ts` (150 ms / mínimo 400 ms). Ambas usan la tarjeta
  de marca de `lib/loadingCard.ts` (§10.2).
- **Procesando en un bloque modal:** `components/feedback/LoadingOverlay.vue` (spinner de marca).

### Clases utilitarias `.app-*` (en `app.css`)

`.app-card`, `.app-section`, `.app-input`, `.app-textarea`, `.app-select`, `.app-btn` (+
`-primary/-secondary/-danger`), `.app-table` (+ `-wrap`, `-toolbar`, `-content`), `.app-toolbar`
(+ `-sticky`), `.app-kpi-label/-value/-meta`,
`.app-banner-*`, `.app-pill-*`, `.app-help`, `.app-field-error`, `.app-danger-zone`,
`.app-pressable`, `.app-enter`, `.app-stagger`, `.app-hover-lift`, `.app-card-interactive`,
`.app-skeleton`, `.app-reveal`, `.app-pop`, `.app-kpi-strip`, `.app-crumb-enter`, `.app-list-*`
(TransitionGroup), `.app-tab-indicator`, `.app-live-dot`, `.app-spinner`, `.app-float`,
`.app-fill-x/-y`. Catálogo y uso en §10.1.

## 8. Estados interactivos

| Estado        | Regla                                                                                                                                                        |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Hover         | Cambio de fondo a `bg-hover` o de borde a `border-foreground/15–20`. Sin elevar (excepto `.app-hover-lift` en tarjetas **clicables**, 1 px, solo con ratón). |
| Presionado    | `scale(0.97)` en 120–150 ms (ya en Button, `.app-btn`, `.app-pressable`).                                                                                    |
| Foco          | Anillo visible solo con teclado: `focus-visible` 2 px `--ring` (global) o `ring-[3px] ring-ring/25` en campos. Nunca quitar el foco sin sustituto.           |
| Seleccionado  | `bg-selected` + texto `foreground`; en el menú, superficie blanca con borde fino e icono verde.                                                              |
| Deshabilitado | `opacity-50` + `pointer-events-none`; si no es obvio por qué, `.app-help` debajo.                                                                            |
| Cargando      | Esqueletos con la forma del contenido (`Skeleton`, `AppKpi loading`). Spinner (`.app-spinner`) solo en botones o acciones puntuales.                         |
| Error         | `.app-banner-danger` con qué pasó y cómo seguir + botón «Reintentar» (`Button variant="outline" size="sm"`).                                                 |
| Vacío         | `AppEmptyState` con un mensaje que diga qué hacer («Quita filtros o elige otro periodo»).                                                                    |

## 9. Gráficas (ApexCharts)

- Siempre pasar las options por `themedChartOptions(opts, isDark)` con `useChartDarkMode()`
  (`lib/chart-theme.ts`). Constructores: `horizontalBarOptions`, `columnOptions`, etc.
- Paleta `--chart-1…8` = la del Excel/PDF de la radiografía en claro (no se cambia: los reportes
  impresos deben coincidir), aclarada en oscuro.
- Tipografía Instrument Sans, rejilla sólida tenue solo horizontal, sin etiquetas de datos,
  leyenda 11 px, tooltip con superficie del tema y cifras tabulares (CSS en `app.css`).
- Movimiento: `CHART_ANIMATIONS` — entrada 520 ms con escalonado de 45 ms por punto (las barras
  crecen una tras otra, la dona se dibuja) y transición de 360 ms al cambiar datos
  (filtro/periodo). Con `prefers-reduced-motion` no se animan.

## 10. Motion

Tokens (en `app.css`, capa base):

| Token              | Valor                            | Uso                                                         |
| ------------------ | -------------------------------- | ----------------------------------------------------------- |
| `--duration-press` | 120 ms                           | Respuesta al presionar                                      |
| `--duration-fast`  | 150 ms                           | Hover, menús, tooltips                                      |
| `--duration-base`  | 220 ms                           | Diálogos, transición de página                              |
| `--duration-slow`  | 300 ms                           | Entradas de contenido, hojas laterales                      |
| `--ease-out`       | cubic-bezier(0.22, 1, 0.36, 1)   | Todo lo que entra o responde                                |
| `--ease-in-out`    | cubic-bezier(0.65, 0, 0.35, 1)   | Movimiento en pantalla                                      |
| `--ease-drawer`    | cubic-bezier(0.32, 0.72, 0, 1)   | Sheet / menú móvil                                          |
| `--ease-spring`    | cubic-bezier(0.34, 1.3, 0.64, 1) | Entrada de flotantes y diálogos (`.app-pop`); nunca salidas |
| `--stagger-step`   | 45 ms                            | `.app-stagger` (máx. 10 pasos)                              |

Reglas:

1. Solo `transform` y `opacity` (y color en hovers). Nunca `transition: all`.
2. Salida más rápida que la entrada (menús 150 → 100 ms; diálogos 200 → 150 ms).
3. Nada aparece desde `scale(0)`: mínimo `0.96–0.97` + opacidad.
4. Popovers/menús crecen desde su disparador (`origin-(--reka-…-transform-origin)`); los diálogos
   desde el centro.
5. Acciones de teclado y cosas que se repiten cientos de veces (navegar el menú, escribir) no se
   animan.
6. Sin animaciones en bucle salvo indicadores de algo que **está ocurriendo** (carga, proceso,
   «en vivo») y la flotación ambiental del ícono de `AppEmptyState`. Nunca sobre cifras.
7. `prefers-reduced-motion`: el bloque global de `app.css` reduce todo a ~0 ms; las clases
   `.app-*` además desactivan su movimiento.
8. Transición de página: solo el contenido (`.app-page-enter`, 220 ms, 6 px); menú y encabezado
   nunca parpadean. El título del breadcrumb entra con `.app-crumb-enter` (fade + 4 px).

### 10.1 Catálogo de movimiento (qué usar y dónde)

| Necesito…                                           | Usa                                                              | Notas                                                                                                         |
| --------------------------------------------------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| Entrada al cambiar de módulo                        | nada (lo hace el layout: `.app-page-enter`)                      | No añadas otra entrada a toda la página.                                                                      |
| Rejilla de tarjetas / lista que entra escalonada    | `class="app-stagger"` en el contenedor (hijos directos)          | Solo en el **primer** render; 45 ms por paso, máx. 10. `style="--stagger-offset:120ms"` retrasa la serie.     |
| Un bloque suelto que entra                          | `class="app-enter"` (+ `style="--app-delay:120ms"`)              | Fade + 10 px, 300 ms.                                                                                         |
| Sección bajo el pliegue que aparece al hacer scroll | `v-reveal` (`import { vReveal } from '@/components/app/reveal'`) | Una sola vez; `v-reveal="120"` = retraso. No en lo visible al cargar.                                         |
| Cifra que cuenta                                    | `<AppAnimatedNumber :value="n" :format="money" />`               | Cuenta desde 0 al montar y desde el valor anterior al filtrar; el lector de pantalla recibe el valor final.   |
| Cifra ya formateada que cuenta                      | `<AppAnimatedText :text="money(x)" />`                           | Conserva prefijo/sufijo/decimales; textos que no son cifra simple («P06», fechas) se muestran tal cual.       |
| KPIs de `AppKpiStrip` / `AppStatCard`               | nada (cuentan y entran escalonadas solas)                        | Al montar y al pasar de `loading` a valor. El slot `value` sustituye la animación.                            |
| Carga                                               | `Skeleton` (shimmer `.app-skeleton`)                             | Con la forma del contenido. Un `animate-pulse bg-muted` suelto también recibe el shimmer.                     |
| Algo en proceso / «en vivo»                         | `<span class="app-live-dot text-success" />`                     | Respira + onda; el color sale de `text-*`. Solo mientras de verdad ocurre.                                    |
| Spinner                                             | `<span class="app-spinner size-4 text-primary" />`               | Arco con degradado. Solo en botones o acciones puntuales.                                                     |
| Barra que se llena al aparecer                      | `class="app-fill-x"` en la barra (`app-fill-y` en columnas)      | scaleX/Y desde 0, 700 ms. `ui/progress` ya lo hace solo.                                                      |
| Ícono de estado vacío                               | nada (`AppEmptyState` flota con `.app-float`)                    | 4 px, 4.8 s ida y vuelta; quieto con movimiento reducido.                                                     |
| Tarjeta clicable (entidad navegable)                | `class="app-card-interactive"`                                   | Eleva 1 px + sombra con ratón, escala 0.985 al presionar, cursor. Sustituye a `app-hover-lift app-pressable`. |
| Elemento clicable que no es `<Button>`              | `class="app-pressable"`                                          | scale 0.97 al presionar.                                                                                      |
| Altas/bajas en una lista                            | `<TransitionGroup name="app-list">`                              | Entra fade + escala; el resto se reacomoda (FLIP).                                                            |
| Pestañas con indicador deslizante                   | `useTabIndicator` + `<span class="app-tab-indicator">`           | Ejemplo: `pages/usuarios/Index.vue`. No hay componente `Tabs` en `ui/`.                                       |
| Menú, select, popover, tooltip, diálogo             | nada (ya en `components/ui`: `.app-pop`, `.app-pop-dialog`)      | scale 0.96→1 + opacidad + 4 px desde el lado, resorte 200 ms (diálogo 260 ms); salida 150 ms sin rebote.      |

Prohibido: animar `width/height/top/left/box-shadow`, bucles decorativos, animar en cada
pulsación de tecla y volver a animar contenido que el usuario ya estaba leyendo (un filtro no
vuelve a escalonar la rejilla).

### 10.2 Pantallas de carga

- **Global (navegación y descargas):** tarjeta `lib/loadingCard.ts` + `.fv-route-loading-*` en
  `app.css`. Logo MR LANA que respira dentro de un anillo que gira, onda turquesa en el punto del
  logo, etiqueta «MR LANA · Reportería», título y texto (cambian a los 12 s y a los 60 s), barra
  indeterminada y una línea de estado que rota cada 2.6 s (decorativa, `aria-hidden`).
  Con movimiento reducido: anillo fijo, barra llena atenuada, sin onda.
- **Estado de Resultados:** `ErLoadingScreen` — cascada del ER (ingresos → OPEX → EBITDA) que se
  arma en bucle, pasos del cálculo resaltados por turnos con spinner, barra indeterminada,
  tiempo transcurrido y ayuda según la espera. Aparece a los 120 ms (la consulta suele tardar
  ~0.4 s; con 600 ms casi nunca llegaba a verse).
- No inventes porcentajes: si el servidor no informa avance, el indicador es indeterminado.

## 11. Accesibilidad

- Contraste: texto ≥ 4.5:1 (muted-foreground ya cumple sobre blanco y lienzo), cifras grandes ≥ 3:1.
- Foco visible en todo lo interactivo; orden de tabulación = orden visual.
- Iconos solos llevan `aria-label` o `<span class="sr-only">`; iconos decorativos `aria-hidden`.
- Color nunca es la única señal: una cifra en rojo también lleva signo «−» o texto.
- Barras de herramientas: `role="group"` + `aria-label` (lo hace `AppToolbar`).
- Objetivos táctiles ≥ 40 px en móvil (barra inferior 56 px).

## 12. Responsive y layout

- **Escritorio (≥ md):** menú lateral `inset` (colapsable a iconos) + panel de contenido con
  borde fino y radio 14 px. Encabezado de 48 px con breadcrumb (= título de la vista), ayuda «?»,
  instalar app y notificaciones. En móvil el breadcrumb muestra solo el último nivel.
- **Móvil (< md):** sin menú lateral; barra inferior `MobileBottomNav` (4 accesos + «Más», que
  abre el menú como hoja). El contenido deja 96 px abajo (`pb-24`).
- **Scroll:** desplaza la **ventana**. `AppContent` usa `overflow-x-clip` (no crea contenedor de
  scroll), por eso **`position: sticky` funciona en todo el sitio** (antes no: AppContent tenía
  `overflow-y-auto` sin alto fijo). `useStuckBar` sigue funcionando y sigue siendo útil cuando la
  barra debe medir el ancho del hueco; para casos nuevos basta `AppToolbar sticky` o
  `sticky top-2 z-(--z-sticky)`. El encabezado del layout no es sticky, así que `top-0/top-2` es correcto.
- Tablas anchas: dentro de `.app-table-content` (scroll horizontal propio), nunca scroll
  horizontal de la página (verificado 0 px a 390 px).

---

## 13. Reglas para módulos (receta para los agentes que rediseñan cada pantalla)

Orden de una página de módulo:

```vue
<AppLayout :breadcrumbs="breadcrumbs">
  <div class="space-y-5 px-4 py-5 sm:px-6 lg:px-8">
    <AppPageHeader title="…" description="…">       <!-- 1. título → breadcrumb; fila meta/acciones -->
      <template #meta>…</template>
      <template #actions>…</template>
    </AppPageHeader>
    <AppToolbar sticky>…</AppToolbar>                 <!-- 2. filtros -->
    <AppKpiStrip :columns="4">…</AppKpiStrip>          <!-- 3. KPIs -->
    <AppSectionCard title="…" :padded="false">        <!-- 4. contenido -->
      <table class="app-table">…</table>
    </AppSectionCard>
  </div>
</AppLayout>
```

1. **Título = breadcrumb (no h1 grande).** El encabezado del layout (`AppSidebarHeader`) muestra
   el breadcrumb y su último nivel ES el título de la vista. Cómo se arma:
    - Si la página define `breadcrumbs` (`defineOptions({ layout: { breadcrumbs } })`), se usan y,
      si falta, se antepone el módulo del menú (`config/mainNav.ts`).
    - Si no define ninguno, se deriva del menú por la URL (href más largo) y se agrega el `title`
      de `AppPageHeader` cuando es distinto (p. ej. `OKR › Histórico de OKR`). Rutas fuera del
      menú (p. ej. `/validaciones`) toman solo el título de `AppPageHeader`.
    - `AppPageHeader` ya **no pinta** título ni párrafo: deja un `<h1 class="sr-only">` y una
      fila compacta con `meta` (izquierda, 12 px) y `actions` (derecha). Sin `meta` ni `actions`
      no ocupa espacio. `description`/`subtitle` (una frase) se ve como ayuda «?» junto al
      breadcrumb. `kicker` se ignora. El slot `icon` solo se muestra si es interactivo (enlace
      «Volver»).
    - **No** escribas un `<h1>`/`.app-title` propio arriba de la página ni un párrafo
      introductorio: duplicarían el breadcrumb y gastan altura. Un `data-tour` puesto en
      `AppPageHeader` cae en la fila visible, o en el h1 oculto si no hay meta/acciones: en ese
      caso apunta el recorrido a otro elemento.
    - Acciones: máximo una `default` (primaria), el resto `outline`. Si la vista tiene barra de
      filtros con exportar, el exportar va en la barra. Estado/periodo/fecha de cálculo en `meta`.
2. **Barra de filtros** — `AppToolbar` (una sola por vista, `sticky` si la página es larga).
   Orden: periodo → búsqueda (flex-1) → filtros (popover con contador) → orden/vista → exportar
   (slot `actions`). Controles de 36 px (`Button size="default"`, `Input`, `SelectTrigger`).
   Filtros activos: `Button variant="soft"` o `Badge variant="muted"` con el número. Referencia:
   `pages/DatosDuros/Index.vue` + `components/rentabilidad/*`.
3. **Franja de KPIs** — `AppKpiStrip` + `AppKpi` (NO una tarjeta por cifra, NO icono de
   colores por KPI). Una cifra `emphasis` como máximo. Etiquetas en tipo de oración. `tone` solo
   cuando el color es la noticia (mora alta → `danger`). `loading` mientras carga. Referencia:
   `components/rentabilidad/SummaryBand.vue`.
4. **Tablas** — `<table class="app-table">` dentro de `AppSectionCard :padded="false"` o
   `AppDataTableShell`. Encabezados en tipo de oración; columnas numéricas `text-right` (cifras ya
   tabulares); primera columna = identidad (nombre + metadato `text-xs text-muted-foreground`);
   fila clicable → `cursor-pointer` + chevron al final; sin rayado cebra; totales en `tfoot`
   `font-semibold`. Tabla ancha → `.app-table-content` (scroll propio) y columna 1 `sticky left-0
bg-card`.
5. **Tarjetas** — `AppSectionCard` es la única superficie del bloque: dentro, filas, divisores
   (`divide-y divide-border`) o `AppKpiStrip bare`. Nunca tarjeta con borde dentro de tarjeta.
   Rejillas de tarjetas solo cuando cada tarjeta es una entidad navegable (p. ej. un colaborador),
   con `app-hover-lift` y `app-pressable`.
6. **Estados** —
    - _Carga:_ `Skeleton` con la forma final (filas de tabla, celdas KPI con `loading`).
    - _Vacío:_ `AppEmptyState` (`bare` dentro de una sección) con mensaje accionable y, si aplica,
      botón «Quitar filtros».
    - _Error:_ `<div class="app-banner app-banner-danger">` con icono, qué falló y
      `Button variant="outline" size="sm"` «Reintentar».
    - _Aviso de datos_ (periodo sin cerrar, fuente faltante): `.app-banner-warning` arriba del
      contenido afectado, no en un modal.
7. **Botones** — `Button` siempre (no `<button>` con clases a mano). Primario = `default`;
   secundario = `outline`; terciario/icono = `ghost` (`size="icon-sm"` + `aria-label`); destructivo
   = `destructive` y SIEMPRE con `dangerDialog` antes de ejecutar. Texto = verbo + objeto
   («Exportar Excel», «Guardar regla»).
8. **Badges / estados** — `Badge variant="success|warning|danger|info|muted"` o `.app-pill-*`.
   Radio 6 px, texto corto en tipo de oración.
9. **Diálogos** — `Dialog` solo cuando la tarea necesita foco protegido (crear/editar con
   formulario, confirmar algo irreversible). Detalle de una fila → `Sheet` lateral. Confirmación
   simple → `confirmDialog` / `dangerDialog`.
10. **Gráficas** — `AsyncApexChart` + `themedChartOptions(…, isDark)`; colores de serie de
    `categoryPalette`/`chartColors`; dentro de `AppSectionCard` con título que diga la conclusión
    o la métrica («EBITDA vs OPEX, últimos 3 periodos»).
11. **Movimiento en módulos** — usa el catálogo de §10.1: `.app-stagger` en la rejilla/lista
    principal la PRIMERA vez que carga (no en cada filtro); `v-reveal` en secciones bajo el
    pliegue (gráficas, tablas largas); `app-card-interactive` en tarjetas navegables;
    `AppAnimatedNumber` para cifras protagonistas; `<TransitionGroup name="app-list">` para
    altas/bajas. No inventes keyframes locales en `<style>`.
12. **Clases prohibidas en código nuevo** — `rounded-2xl`, `rounded-3xl`, `shadow-xl`,
    `shadow-2xl`, `backdrop-blur` (salvo barras fijas), `uppercase tracking-*` en etiquetas,
    `bg-gradient-*` decorativo, `transition-all`, `animate-ping`/`animate-pulse` decorativos,
    colores HEX/`slate-*`/`gray-*` sueltos en vez de tokens, `z-50`/`z-[n]` sueltos (usa §6.1),
    `text-2xl` o mayor en títulos de página.

13. **Responsive** — verificar en **390 px** (móvil), **768 px** (tablet) y **1440 px**: - Encabezado: título y acciones se apilan (`sm:flex-row`); botones con `flex-wrap`, nunca
    cortados. Texto largo con `truncate` + `title`, o `min-w-0` en el contenedor flex. - Barra de filtros: los controles hacen `flex-wrap`; la búsqueda ocupa la fila completa en
    móvil (`w-full sm:w-auto sm:flex-1`). Popovers con `max-w-[calc(100vw-2rem)]`. - KPIs: `AppKpiStrip` ya pasa a 2 columnas en móvil; cifras con `truncate` y `title` con el valor
    completo. - Tablas: scroll horizontal SOLO dentro de `.app-table-content`; columnas con
    `whitespace-nowrap` para cifras; en móvil, si la tabla es la vista principal, considerar
    tarjetas-fila (una por entidad) en lugar de 9 columnas. - Diálogos: `max-h-[90vh] overflow-y-auto` y `w-[calc(100%-2rem)]`; en móvil, Sheet desde abajo
    si es un formulario largo. - La página nunca debe tener scroll horizontal (`document.documentElement.scrollWidth ===
innerWidth`). Deja `pb-24` libre para la barra inferior móvil (ya lo pone el layout).
14. **Limpieza** — al terminar un módulo no quedan: código muerto, imports sin uso, clases
    duplicadas o contradictorias en el mismo elemento (`rounded-xl rounded-2xl`), estilos
    `<style>` locales que dupliquen un token o una clase `.app-*`, ni archivos temporales. Si
    reemplazas un estilo global o una clase `.app-*`, verifica con grep (`resources/js`,
    `resources/views`) que nadie más la use antes de borrarla; si alguien la usa, déjala y avisa.

Checklist antes de entregar un módulo: claro + oscuro + 390 px sin scroll horizontal; foco con
teclado visible; estados carga/vacío/error presentes; cifras tabulares y alineadas a la derecha;
`npm run types:check`, `lint:check`, `build` y vitest en verde.
