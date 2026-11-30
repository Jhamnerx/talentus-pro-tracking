@php
    $etiquetas = [
        'ok'              => ['default', trans('admin.status_ok')],
        'curso'           => ['info', trans('admin.status_curso')],
        'aviso'           => ['warning', trans('admin.status_aviso')],
        'critico'         => ['danger', trans('admin.status_critico')],
        'sin_transmision' => ['default', trans('admin.status_sin_transmision')],
        'con_rechazos'    => ['warning', trans('admin.status_con_rechazos')],
    ];
    $colaEtiqueta = [
        'corriendo'    => 'success',
        'inactiva'     => 'success',
        'detenida'     => 'danger',
        'atascada'     => 'danger',
        'reintentando' => 'warning',
        'sin_worker'   => 'default',
        'sin_datos'    => 'default',
    ];
@endphp

{{-- 0. Última actualización --}}
@if ($calculado)
    <p style="margin: 0 2px 8px; color: #6b7280;">{{ trans('front.last_update') }}: {{ $calculado }}</p>
@endif

{{-- 1. Alertas --}}
@foreach ($alertas as $a)
    <div class="alert alert-{{ $a['nivel'] }}" style="margin-bottom: 6px; padding: 8px 12px;">{{ $a['texto'] }}</div>
@endforeach

{{-- 2. Integraciones --}}
<h5><strong>{{ trans('admin.integration') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('admin.integration')) !!}
                {!! tableHeader(trans('front.objects')) !!}
                {!! tableHeader(trans('admin.status_ok')) !!}
                {!! tableHeader(trans('admin.status_curso')) !!}
                {!! tableHeader(trans('admin.status_aviso')) !!}
                {!! tableHeader(trans('admin.status_critico')) !!}
                {!! tableHeader(trans('admin.status_sin_transmision')) !!}
                {!! tableHeader(trans('admin.queue') . ' (' . mb_strtolower(trans('admin.queue_waiting')) . ')') !!}
                {!! tableHeader(trans('admin.workers')) !!}
                {!! tableHeader(trans('admin.pending_frames')) !!}
                {!! tableHeader(trans('admin.last_success')) !!}
                {!! tableHeader(trans('admin.sent_today')) !!}
                {!! tableHeader(trans('admin.discarded_today')) !!}
                {!! tableHeader(trans('admin.errors_today')) !!}
                {!! tableHeader('') !!}
            </tr>
        </thead>
        <tbody>
            @forelse ($resumen as $r)
                <tr>
                    <td><strong>{{ $r['service_name'] }}</strong> <small class="text-muted">{{ $r['integration'] }}</small></td>
                    <td>{{ $r['devices'] }}</td>
                    <td>{{ $r['ok'] + $r['con_rechazos'] }}</td>
                    <td>{{ $r['curso'] }}</td>
                    <td>@if ($r['aviso'])<span class="label label-warning">{{ $r['aviso'] }}</span>@else 0 @endif</td>
                    <td>@if ($r['critico'])<span class="label label-danger">{{ $r['critico'] }}</span>@else 0 @endif</td>
                    <td>{{ $r['sin_transmision'] }}</td>
                    @php $q = $colaPorIntegracion[$r['integration']] ?? null; @endphp
                    <td>@if ($q && isset($q['waiting'])){{ $q['queue'] }}: {{ number_format($q['waiting']) }}@else — @endif</td>
                    <td>
                        @if ($q)
                            <span class="label label-{{ $colaEtiqueta[$q['status']] ?? 'default' }}" title="{{ trans('admin.workers') }}: {{ $q['workers'] ?? '—' }}">
                                {{ trans('admin.queue_' . $q['status']) }}
                            </span>
                        @else — @endif
                    </td>
                    <td>{{ number_format($r['pending']) }}</td>
                    <td>{{ $r['last_success'] ?: '—' }}</td>
                    <td>{{ number_format($r['sent']) }}</td>
                    <td>@if ($r['discarded'])<span class="label label-warning" title="{{ $r['last_discard'] }}">{{ number_format($r['discarded']) }}</span>@else 0 @endif</td>
                    <td>@if ($r['errors'])<span class="label label-danger" title="{{ $r['last_error'] }}">{{ number_format($r['errors']) }}</span>@else 0 @endif</td>
                    <td>
                        <a href="{{ route('admin.objects.logs', ['service_name' => $r['service_name']]) }}" target="_blank">
                            {{ trans('admin.view_logs') }}
                        </a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="15">{{ trans('admin.no_integrations_active') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- 3. Colas --}}
<h5><strong>{{ trans('admin.integrations_queues') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('admin.queue')) !!}
                {!! tableHeader(trans('admin.workers')) !!}
                {!! tableHeader(trans('admin.queue_waiting')) !!}
                {!! tableHeader(trans('admin.queue_running')) !!}
                {!! tableHeader(trans('admin.queue_delayed')) !!}
                {!! tableHeader(trans('admin.queue_last_ok')) !!}
                {!! tableHeader(trans('admin.queue_processed_1h')) !!}
                {!! tableHeader(trans('admin.queue_failed_24h')) !!}
                {!! tableHeader(trans('front.status')) !!}
            </tr>
        </thead>
        <tbody>
            @foreach ($colas as $c)
                <tr>
                    <td>{{ $c['queue'] }}</td>
                    <td>{{ $c['workers'] ?? '—' }}</td>
                    <td>{{ $c['waiting'] ?? '—' }}</td>
                    <td>{{ $c['reserved'] ?? '—' }}</td>
                    <td>{{ $c['delayed'] ?? '—' }}</td>
                    <td>{{ ! empty($c['last_ok_at']) ? Formatter::time()->human($c['last_ok_at']) : '—' }}</td>
                    <td>{{ $c['processed_1h'] ?? '—' }}</td>
                    <td>
                        @if (! empty($c['failed_24h']))
                            <a href="javascript:" data-toggle-failed="{{ $c['queue'] }}">{{ $c['failed_24h'] }}</a>
                        @else
                            0
                        @endif
                    </td>
                    <td>
                        <span class="label label-{{ $colaEtiqueta[$c['status']] ?? 'default' }}">
                            {{ trans('admin.queue_' . $c['status']) }}
                        </span>
                    </td>
                </tr>
                @foreach ($fallidos[$c['queue']] ?? [] as $f)
                    <tr data-failed="{{ $c['queue'] }}" style="display: none;" class="text-muted">
                        <td colspan="2">↳ {{ $f['job'] }}</td>
                        <td colspan="2">{{ $f['failed_at'] }}</td>
                        <td colspan="5"><small>{{ $f['error'] }}</small></td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>

{{-- 4. Vehículos --}}
<h5><strong>{{ trans('admin.integrations_vehicles') }}</strong></h5>
<div class="table-responsive">
    <table class="table table-list">
        <thead>
            <tr>
                {!! tableHeader(trans('validation.attributes.name')) !!}
                {!! tableHeader(trans('validation.attributes.plate_number')) !!}
                {!! tableHeader(trans('admin.integration')) !!}
                {!! tableHeader(trans('admin.pending_frames')) !!}
                {!! tableHeader(trans('admin.oldest_pending')) !!}
                {!! tableHeader(trans('admin.last_success')) !!}
                {!! tableHeader(trans('admin.last_problem')) !!}
                {!! tableHeader(trans('admin.last_position')) !!}
                {!! tableHeader(trans('front.status')) !!}
            </tr>
        </thead>
        <tbody>
            @forelse ($items as $item)
                @php
                    [$clase, $texto] = $etiquetas[$item['status']] ?? ['default', $item['status']];
                @endphp
                <tr>
                    <td>{{ $item['name'] }}</td>
                    <td>{{ $item['plate'] }}</td>
                    <td>{{ $item['integration'] }}</td>
                    <td>{{ number_format($item['pending']) }}</td>
                    <td>{{ $item['oldest_at'] ?: '—' }}</td>
                    <td>{{ $item['last_success'] ?: '—' }}</td>
                    <td>
                        @if ($item['problema'])
                            <span class="label label-{{ $item['problema']['tipo'] === 'error' ? 'danger' : 'warning' }}"
                                  title="{{ $item['problema']['motivo'] }}">
                                {{ $item['problema']['tipo'] }}
                            </span>
                            <small>{{ $item['problema']['at'] }} — {{ \Illuminate\Support\Str::limit($item['problema']['motivo'], 60) }}</small>
                        @else
                            —
                        @endif
                    </td>
                    <td>{{ $item['last_position'] ?: '—' }}</td>
                    <td><span class="label label-{{ $clase }}">{{ $texto }}</span></td>
                </tr>
            @empty
                <tr><td colspan="9">{{ trans('front.nothing_found_request') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<p class="text-muted" style="margin: 6px 2px 0;">
    {{ trans('admin.integrations_thresholds', ['aviso' => $umbrales['aviso'], 'critico' => $umbrales['critico']]) }}
</p>
