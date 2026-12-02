@extends('layouts.admin')
@inject('formState', 'App\Services\AdminFormState')
@php($form = $formState->scope('admin.reviews.store'))
@section('title', 'Добавление отзыва')

@section('breadcrumbs')
    <ol class="breadcrumb bg-transparent mb-0">
        <li class="breadcrumb-item"><a href="{{ route('admin.reviews') }}">Все Отзывы</a></li>
        <li class="breadcrumb-item active" aria-current="page">Добавление Отзыва</li>
    </ol>
@endsection

@section('content')
    @if($form->active())
        <p class="text-muted mx-3">Введённые значения восстановлены. Обложку и видео нужно выбрать заново.</p>
    @endif
    <section class="content-header">
        <div class="container-fluid">
            <div class="mb-2">
                <h1 class="h1 text-center">Добавление отзыва</h1>
            </div>
        </div><!-- /.container-fluid -->

        <form enctype="multipart/form-data" method="post" action="{{ route('admin.reviews.store') }}">

            @csrf

            <div class="card-body">
                <div class="form-group">
                    <div class="mb-2"><b>Изображение для видео, 740х430 JPG (.jpg), до 5 МБ</b></div>
                    <div class="custom-file">
                        <input type="file" class="custom-file-input @error('poster') is-invalid @enderror" id="inputImage" name="poster" accept=".jpg" required>
                        <label class="custom-file-label" for="inputImage" data-browse="Выбрать">Выберите изображение</label>
                        @error('poster')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <img class="mt-3" id="uploadedImage" src="{{ asset('images/admin/news-no-image.jpg') }}" alt="Загруженное изображение" width="240">
                </div>
                <div class="form-group">
                    <div class="mb-2"><b>Видео MP4 (.mp4), до 200 МБ</b></div>
                    <div class="custom-file">
                        <input type="file" class="custom-file-input @error('video') is-invalid @enderror" id="inputVideo" name="video" accept=".mp4" required>
                        <label class="custom-file-label" for="inputVideo" data-browse="Выбрать">Выберите видео</label>
                        @error('video')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <video class="mt-2" src="#" id="uploadedVideo" controls width="340"></video>
                </div>
                <div class="form-group">
                    <label for="inputName">Имя</label>
                    <input type="text" class="form-control @error('name') is-invalid @enderror" id="inputName" name="name" placeholder="Добавьте имя" value="{{ $form->old('name') }}" maxlength="255">
                    @error('name')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
                <div class="form-group">
                    <label for="inputDescription">Описание</label>
                    <textarea class="form-control @error('description') is-invalid @enderror" id="inputDescription" name="description" placeholder="Добавьте краткую суть отзыва" rows="3" maxlength="255" required>{{ $form->old('description') }}</textarea>
                    @error('description')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
            </div>
            <!-- /.card-body -->

            <div class="card-footer">
                <button type="submit" class="btn btn-primary button-disabled">Сохранить</button>
            </div>
        </form>
    </section>
@endsection
