{{-- Botón «Filtros» para teléfono. Va dentro de un contenedor con
     data-tp-mobile-filters: por debajo de 640 px (mobile.css) se pliegan los
     filtros que no sean el primero (o los marcados con data-tp-filter-extra)
     y este botón los despliega (shell.js). En escritorio no se ve. --}}
<button type="button" class="tp-btn tp-btn--ghost tp-mobile-filters-toggle" data-tp-filters-toggle aria-expanded="false">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z" />
    </svg>
    <span data-when-closed>{{ trans('ui.filters') }}</span>
    <span data-when-open hidden>{{ trans('ui.hide_filters') }}</span>
</button>
