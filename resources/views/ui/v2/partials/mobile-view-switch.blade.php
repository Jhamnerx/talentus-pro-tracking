{{-- Conmutador Lista | Mapa para teléfono. Va como hijo de un contenedor con
     data-tp-views: por debajo de 768 px (mobile.css) se ve solo uno de los dos
     paneles (data-tp-view-pane="list|map") y este conmutador elige cuál
     (shell.js; al pasar al mapa dispara resize para que Leaflet se recoloque).
     En escritorio no se ve. --}}
<div class="tp-mobile-viewswitch" role="tablist" aria-label="{{ trans('ui.map_view') }} / {{ trans('ui.list_view') }}">
    <button type="button" role="tab" data-tp-view="list" aria-selected="true">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
            stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01" />
        </svg>
        {{ trans('ui.list_view') }}
    </button>
    <button type="button" role="tab" data-tp-view="map" aria-selected="false">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
            stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m3 6 6-3 6 3 6-3v15l-6 3-6-3-6 3z" />
            <path d="M9 3v15M15 6v15" />
        </svg>
        {{ trans('ui.map_view') }}
    </button>
</div>
