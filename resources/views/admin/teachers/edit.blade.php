@extends('layouts.admin')
@inject('formState', 'App\Services\AdminFormState')
@php
    $form = $formState->scope('admin.teachers.update', $teacher);
    $achievements = $form->rows('achievement', $teacher->achievements, ['id', 'title', 'order', 'is_camp_achievement']);
@endphp
@section('title', 'Добавление преподавателя')

@section('breadcrumbs')
    <ol class="breadcrumb bg-transparent mb-0">
        <li class="breadcrumb-item"><a href="{{ route('admin.teachers') }}">Все Преподаватели</a></li>
        <li class="breadcrumb-item active" aria-current="page">Редактирование Преподавателя</li>
    </ol>
@endsection

@section('content')
    <x-validation-errors />
    @if($form->active())
        <p class="text-muted">Введённые значения восстановлены. Если вы меняли фотографии, выберите их заново.</p>
    @endif
    <section class="content-header">
        <div class="container-fluid">
            <div class="mb-2">
                <h1 class="h1 text-center">Редактирование преподавателя "{{ $teacher->name }}"</h1>
            </div>
        </div><!-- /.container-fluid -->

        <form enctype="multipart/form-data" method="post" action="{{ route('admin.teachers.update', ['teacher' => $teacher->id]) }}">

            @csrf
            @method('PUT')

            <div class="card-body">
                <div class="form-group">
                    <label for="inputName">Имя</label>
                    <input type="text" class="form-control @error('name') is-invalid @enderror" id="inputName" name="name" placeholder="Имя" value="{{ $form->old('name', $teacher->name) }}" maxlength="255" required>
                    @error('name')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
                <div class="form-group">
                    <label for="inputRank">Звание</label>
                    <input type="text" class="form-control @error('rank') is-invalid @enderror" name="rank" id="inputRank" placeholder="Звание, например Кандидат в Мастера Спорта" value="{{ $form->old('rank', $teacher->rank) }}" maxlength="255" required>
                    @error('rank')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
                <div class="form-group">
                    <label for="inputOrder">Порядок сортировки</label>
                    <input type="number" class="form-control @error('order') is-invalid @enderror" id="inputOrder" name="order" placeholder="Порядок сортировки, например 1" value="{{ $form->old('order', $teacher->order) }}" min="-2147483648" max="2147483647" required>
                    @error('order')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>
                <div class="form-group">
                    <img id="uploadedImage" class="mt-4 mb-3 mr-3" src="{{ asset($teacher->image) }}" alt="{{ $teacher->name }}" width="240">
                    <div class="mb-2"><b>Изображение, 740х495 JPG (.jpg), до 5 МБ</b></div>
                    <div class="custom-file">
                        <input type="file" class="custom-file-input @error('image') is-invalid @enderror" id="inputImage" name="image" accept=".jpg">
                        <label class="custom-file-label" for="inputImage" data-browse="Выбрать">Выберите изображение</label>
                        @error('image')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>




                <label class="d-flex mt-5">
                    <input type="hidden" name="is_camp_teacher" value="0">
                    <input style="width: 50px" type="checkbox" class="mr-2 form-control teacher-achievement-is-camp-input" name="is_camp_teacher" value="1" @checked($form->checked('is_camp_teacher', (bool) $teacher->is_camp_teacher))>
                    <span class="d-block ml-3 d-flex flex-wrap align-items-center">Если ведет летний лагерь отметить <span class="text-info ml-3">Галочка - Да</span></span>
                </label>

                <div class="form-group">
                    <label for="inputCampOrder">Порядок для лагеря</label>
                    <input type="number" class="form-control @error('camp_order') is-invalid @enderror" id="inputCampOrder" name="camp_order" value="{{ $form->old('camp_order', $teacher->camp_order) }}" min="-2147483648" max="2147483647" aria-describedby="campOrderHelp">
                    <small id="campOrderHelp" class="form-text text-muted">Меньшее число — выше в списке. Оставьте пустым, чтобы использовать общий порядок сортировки.</small>
                    @error('camp_order')
                    <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="form-group">
                    <img id="uploadedCampImage" class="mt-4 mb-3 mr-3" src="{{ asset($teacher->camp_image ?: 'images/admin/news-no-image.jpg') }}" alt="{{ $teacher->name }}" width="240">
                    <div class="mb-2"><b>Изображение для страницы Лагерь, 740х400 JPG (.jpg), до 5 МБ</b></div>
                    <div class="custom-file">
                        <input type="file" class="custom-file-input @error('camp_image') is-invalid @enderror" id="inputCampImage" name="camp_image" accept=".jpg">
                        <label class="custom-file-label" for="inputCampImage" data-browse="Выбрать">Выберите изображение для Лагеря</label>
                        @error('camp_image')
                        <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                </div>


                <div class="form-group achievements-wrapper mt-5">
                    <p class="bg-danger text-light">Нужно указать обязательно 4 общих достижения и если тренер будет в лагере то 2 достижения для лагеря</p>
                    <button class="add-teacher-achievement-button bg-success" type="button">Добавить достижение</button>
                    <x-admin-teacher-achievements :items="$achievements" />
                </div>
            </div>
            <!-- /.card-body -->
            <div class="card-footer">
                <button type="submit" class="btn btn-primary button-disabled">Сохранить</button>
            </div>
        </form>
    </section>
    <x-admin-add-teacher-achievement-template />
@endsection
