<?php

namespace App\Services;

use Illuminate\Http\Request;

class CampContentValidator
{
    public function validate(Request $request): void
    {
        $rules = [];
        $attributes = [];
        $required = [
            'h1' => 'Заголовок лагеря', 'about_h2' => 'Заголовок блока о лагере',
            'schedule_h2' => 'Заголовок расписания', 'teachers_h2' => 'Заголовок преподавателей',
            'teachers_description' => 'Описание преподавателей', 'location_h2' => 'Заголовок локации',
            'location_title' => 'Название локации', 'location_address' => 'Адрес локации',
            'location_description' => 'Описание локации',
        ];
        $optional = [
            'intro_feature_1' => 'Первая карточка', 'intro_feature_2' => 'Вторая карточка', 'intro_feature_3' => 'Третья карточка',
            'date_1' => 'Дата первой смены', 'date_2' => 'Дата второй смены',
            'date_departure' => 'Дата выезда', 'date_duration' => 'Продолжительность смены',
            'location_title_2' => 'Второй подзаголовок локации', 'location_description_2' => 'Второе описание локации',
            'location_title_3' => 'Третий подзаголовок локации', 'location_description_3' => 'Третье описание локации',
        ];
        foreach ($required + $optional as $field => $label) {
            $rules[$field] = ['bail', 'sometimes', isset($required[$field]) ? 'required' : 'nullable', 'string', 'max:255'];
            $attributes[$field] = $label;
        }
        $rules['is_camp_promo'] = ['nullable', 'boolean'];
        $rules['camp_promo_year'] = ['bail', 'nullable', 'integer', 'min:0', 'max:2147483647'];
        $attributes['is_camp_promo'] = 'Анонс лагеря';
        $attributes['camp_promo_year'] = 'Год анонса';

        $lists = [
            'campPrices' => ['title' => 'Название цены', 'amount' => 'Стоимость', 'description' => 'Описание цены'],
            'campPriceIncludes' => ['description' => 'Описание включённой услуги'],
            'campEducations' => ['time' => 'Время занятия', 'title' => 'Название занятия'],
            'campMeals' => ['time' => 'Время питания', 'title' => 'Название питания'],
            'campActivities' => ['time' => 'Время активности', 'title' => 'Название активности'],
            'campFeatures' => ['title' => 'Название блока', 'description' => 'Текст блока'],
            'campFeatures.*.items' => ['title' => 'Текст плашки'],
        ];
        foreach ($lists as $list => $fields) {
            foreach ($fields + ['order' => 'Порядок сортировки'] as $field => $label) {
                $key = $list.'.*.'.$field;
                // Existing rows support partial edits; new rows need all non-null columns.
                $rules[$key] = ['bail', 'required_without:'.$list.'.*.id', 'filled'];
                if ($field === 'order') {
                    array_push($rules[$key], 'integer', 'min:0', 'max:2147483647');
                } else {
                    $rules[$key][] = 'string';
                    if ($key !== 'campFeatures.*.description') {
                        $rules[$key][] = 'max:255';
                    }
                }
                $attributes[$key] = $label;
            }
            if ($list !== 'campFeatures.*.items') {
                $rules[$list.'.*.id'] = ['nullable', 'distinct'];
            }
        }
        foreach (['campEducations', 'campMeals', 'campActivities'] as $list) {
            $rules[$list.'.*.description'] = ['bail', 'nullable', 'string', 'max:255'];
            $attributes[$list.'.*.description'] = 'Описание пункта расписания';
        }
        foreach (['second_amount' => 'Стоимость по скидке', 'second_description' => 'Описание скидки'] as $field => $label) {
            $rules['campPrices.*.'.$field] = ['bail', 'nullable', 'string', 'max:255'];
            $attributes['campPrices.*.'.$field] = $label;
        }
        foreach (['campPrices', 'campPriceIncludes'] as $list) {
            $rules[$list.'.*.is_discount'] = ['nullable', 'boolean'];
            $attributes[$list.'.*.is_discount'] = 'Скидка';
        }

        $request->validate($rules, [
            'required' => 'Заполните поле «:attribute».',
            'required_without' => 'Заполните поле «:attribute».',
            'filled' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'boolean' => 'Недопустимое значение поля «:attribute».',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
            ],
            'distinct' => 'Один элемент списка указан несколько раз. Обновите страницу.',
        ], $attributes);
    }
}
