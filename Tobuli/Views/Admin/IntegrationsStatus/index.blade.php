```blade
@extends('admin::Layouts.default')

@section('content')
    <div class="panel panel-default" id="table_integrations_status">

        <div class="panel-heading">
            <div class="panel-title">
                {{ trans('admin.integrations_status') }}
                @if ($calculado)
                    <small class="text-muted">· {{ trans('front.last_update') }}: {{ $calculado }}</small>
                @endif
            </div>

            <div class="panel-form">
                <div class="form-group" style="width: 200px">
                    {!! Form::select('search_integration', ['' => trans('front.all')] + $integraciones, request('search_integration'), [
                            'class' => 'form-control',
                            'title' => trans('admin.integration'),
                            'data-filter' => 'true']) !!}
                </div>
                <div class="form-group" style="width: 200px">
                    {!! Form::select('search_status', [
                            ''                => trans('front.all'),
                            'failing'         => trans('admin.only_failing'),
                            'critico'         => trans('admin.status_critico'),
                            'aviso'           => trans('admin.status_aviso'),
                            'sin_transmision' => trans('admin.status_sin_transmision'),
                            'con_rechazos'    => trans('admin.status_con_rechazos'),
                        ], request('search_status'), [
                            'class' => 'form-control',
                            'data-filter' => 'true']) !!}
                </div>
            </div>
        </div>

        <div class="panel-body" data-table>
            @include('admin::IntegrationsStatus.table')
        </div>
    </div>
@stop

@section('javascript')
    <script>
        tables.set_config('table_integrations_status', {
            url: '{{ route('admin.integrations_status.index') }}'
        });

        // Refresco automático (conserva los filtros: tables.get los lee del panel)
        setInterval(function () {
            if (! document.hidden) {
                tables.get('table_integrations_status');
            }
        }, 30000);

        $(document).on('click', '[data-toggle-failed]', function () {
            $('[data-failed="' + $(this).data('toggle-failed') + '"]').toggle();
        });
    </script>
@stop
```
