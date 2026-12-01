@php
    $meta = $meta ?? [
        'title' => 'Такой страницы не существует',
        'description' => 'Перейдите на главную страницу.',
        'og-image' => 'images/camp/camp-og.jpg',
    ];
@endphp

@extends('layouts.chess')

@section('title', 'Ошибка, такой страницы не существует')

@section('content')
<main class="page__main">
    <div class="error-404">
        <h1 class="visually-hidden">Ошибка 404</h1>
        <section class="error-404__section">
            <h2 class="visually-hidden">Такой страницы не существует</h2>
            <p class="error-404__title">Упс....пат!</p>
            <p class="error-404__description">Такой страницы не существует</p>
        </section>
    </div>
</main>
@endsection
