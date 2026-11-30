@extends('layouts.admin')

@section('title', 'Настройки сайта')

@section('breadcrumbs')
    <ol class="breadcrumb bg-transparent mb-0">
        <li class="breadcrumb-item active" aria-current="page">Настройки сайта</li>
    </ol>
@endsection

@section('content')
    <section class="content-header">
        <div class="container-fluid">
            <h1 class="h1 text-center mb-4">Настройки сайта</h1>
        </div>
    </section>

    <section class="content">
        <div class="container-fluid">
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">Контактная информация</h2>
                </div>

                <form method="post" action="{{ route('admin.settings.update') }}">
                    @csrf
                    @method('PATCH')

                    <div class="card-body">
                        <div class="form-group">
                            <label for="site-phone">Телефон сайта</label>
                            <input type="tel"
                                   class="form-control @error('phone') is-invalid @enderror"
                                   id="site-phone"
                                   name="phone"
                                   value="{{ old('phone', $siteSettings->phone) }}"
                                   autocomplete="tel"
                                   maxlength="50"
                                   aria-describedby="site-phone-help"
                                   required>
                            @error('phone')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            <small id="site-phone-help" class="form-text text-muted">
                                Общий номер для всех страниц сайта. Можно использовать пробелы, скобки и дефисы.
                            </small>
                        </div>
                    </div>

                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary">Сохранить</button>
                    </div>
                </form>
            </div>
        </div>
    </section>
@endsection
