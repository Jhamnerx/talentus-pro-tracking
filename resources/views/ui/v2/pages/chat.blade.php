@extends('ui.v2.layout')

@section('title', $pageTitle ?? trans('front.chat'))
@section('rail-active', 'chat')

@push('head')
    <link rel="stylesheet" href="{{ asset_resource('assets/ui/v2/css/chat.css') }}">
@endpush

@section('workspace-class', 'tp-workspace--full')

@section('workspace')
    <div class="tp-chat" id="tp-chat-page"
        data-conversations-url="{{ route('ui.v2.api.chat.conversations') }}"
        data-open-url="{{ url('/ui/v2/api/chat/open') . '/{id}' }}"
        data-messages-url="{{ url('/ui/v2/api/chat') . '/{id}/messages' }}"
        data-send-url="{{ url('/ui/v2/api/chat') . '/{id}/send' }}">

        {{-- Columna izquierda: lista de dispositivos con no-leídos --}}
        <aside class="tp-chat__list">
            <header class="tp-chat__list-head">
                <h2 class="tp-chat__title">{{ trans('front.chat') }}</h2>
                <span class="tp-search">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7" /><path d="M21 21l-4.35-4.35" /></svg>
                    <input aria-label="{{ trans('ui.search_vehicle') }}" type="search" id="tp-chat-search" placeholder="{{ trans('ui.search_vehicle') }}" autocomplete="off">
                </span>
            </header>
            <ul class="tp-chat__convs" id="tp-chat-convs">
                <li class="tp-chat__empty">{{ trans('ui.loading_ellipsis') }}</li>
            </ul>
        </aside>

        {{-- Columna derecha: conversación --}}
        <section class="tp-chat__thread" id="tp-chat-thread">
            <div class="tp-chat__placeholder" id="tp-chat-placeholder">
                <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4"
                    stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
                </svg>
                <p>{{ trans('ui.select_vehicle_for_chat') }}</p>
            </div>

            <div class="tp-chat__conv" id="tp-chat-conv" hidden>
                <header class="tp-chat__conv-head">
                    {{-- Solo en móvil: vuelve a la lista de conversaciones --}}
                    <button type="button" class="tp-chat__back" id="tp-chat-back" aria-label="{{ trans('front.back') }}">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6" /></svg>
                    </button>
                    <span class="tp-chat__conv-name" id="tp-chat-conv-name">—</span>
                </header>
                <div class="tp-chat__messages" id="tp-chat-messages"></div>
                <form class="tp-chat__composer" id="tp-chat-composer">
                    <input aria-label="{{ trans('ui.write_a_message') }}" type="text" id="tp-chat-input" placeholder="{{ trans('ui.write_a_message') }}" autocomplete="off">
                    <button type="submit" class="tp-btn tp-btn--primary tp-btn--icon" aria-label="{{ trans('front.send') }}">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4Z" /><path d="M22 2 11 13" /></svg>
                    </button>
                </form>
            </div>
        </section>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset_resource('assets/ui/v2/js/tp-chat.js') }}" defer></script>
@endpush
