@extends('Admin.Layouts.default')

@section('content')
    @if (Session::has('messages'))
        <div class="alert alert-success">
            <ul>
                @foreach (Session::get('messages') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="panel panel-default" id="table_logs">

        <input type="hidden" name="sorting[sort_by]" value="{{ $items->sorting['sort_by'] }}" data-filter>
        <input type="hidden" name="sorting[sort]" value="{{ $items->sorting['sort'] }}" data-filter>

        <div class="panel-heading">
            @if (Auth::User()->isAdmin())
                {!! Form::open(['route' => 'admin.objects.logs.clear', 'method' => 'POST', 'class' => 'pull-right', 'style' => 'display:flex;gap:6px;align-items:center;margin-left:10px;',
                                'onsubmit' => "return confirm('" . e(trans('admin.clear_logs_confirm')) . "')"]) !!}
                    {!! Form::select('service_name', ['' => trans('front.all')] + $servicios, null, ['class' => 'form-control input-sm', 'style' => 'width:160px;', 'title' => trans('admin.clear_logs')]) !!}
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="fa fa-trash"></i> {{ trans('admin.clear_logs') }}
                    </button>
                {!! Form::close() !!}
            @endif

            <div class="panel-title"><i class="icon device"></i> Web Service Logs</div>

            <div class="panel-form">
                <div class="form-group search">
                    {!! Form::text('search_phrase', null, [
                        'class' => 'form-control',
                        'placeholder' => trans('admin.search_it'),
                        'data-filter' => 'true',
                    ]) !!}
                </div>
                <div class="form-group" style="width: 180px">
                    {!! Form::select('service_name', ['' => trans('front.all')] + $servicios, request('service_name'), [
                        'class' => 'form-control', 'data-filter' => 'true']) !!}
                </div>
                <div class="form-group" style="width: 150px">
                    {!! Form::select('status', ['' => trans('front.all'), 'success' => 'success', 'partial' => 'partial',
                                                'rejected' => 'rejected', 'error' => 'error'], request('status'), [
                        'class' => 'form-control', 'data-filter' => 'true']) !!}
                </div>
            </div>
        </div>

        <div class="panel-body" data-table>
            @include('Admin.' . ucfirst($section) . '.logs.table')
        </div>
    </div>
@stop

@section('javascript')
    <script>
        tables.set_config('table_logs', {
            url: '{{ request()->fullUrl() }}'
        });
    </script>
@stop
