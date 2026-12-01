<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\OrderNotificationMail;
use App\Services\MaxMessenger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class RequestControllerApi extends Controller
{
    public function store(Request $request, MaxMessenger $max) {
        if ($request->filled('website')) {
            return ['success' => 'Заявка отправлена'];
        }

        $rules = [
            'name' => ['bail', 'required', 'string', 'max:45'],
            'phone' => ['bail', 'required', 'string', 'max:45', 'regex:/^((8|\+374|\+994|\+995|\+375|\+7|\+380|\+38|\+996|\+998|\+993)[\- ]?)?\(?\d{3,5}\)?[\- ]?\d{1}[\- ]?\d{1}[\- ]?\d{1}[\- ]?\d{1}[\- ]?\d{1}(([\- ]?\d{1})?[\- ]?\d{1})?$/'],
            'agreement' => ['required', 'accepted'],
            'place' => ['bail', 'nullable', 'string', 'max:255'],
        ];

        $messages = [
            'name.required' => 'Укажите Имя',
            'name.string' => 'Укажите имя текстом',
            'name.max' => 'Имя не должно быть длиннее 45 символов',
            'phone.required' => 'Укажите Телефон',
            'phone.string' => 'Проверьте правильность телефона',
            'phone.max' => 'Телефон не должен быть длиннее 45 символов',
            'phone.regex' => 'Проверьте правильность телефона',
            'agreement.required' => 'Примите соглашение',
            'agreement.accepted' => 'Примите соглашение',
            'place.string' => 'Не удалось распознать источник заявки. Обновите страницу.',
            'place.max' => 'Не удалось распознать источник заявки. Обновите страницу.',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return $validator->errors()->add('error', 'Ошибки валидации');
        }

        $data = $validator->validated();

        try {
            \App\Models\Request::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'agreement' => true,
            ]);
        } catch (\Throwable $exception) {
            Log::error('Ошибка сохранения заявки', ['exception' => $exception]);
            return ['baseError' => 'Не удалось сохранить заявку. Попробуйте позже или позвоните нам.'];
        }

        // отправляем уведомление в MAX
        try {
            $text = "Новая заявка с сайта\n"
                . "Имя: {$data['name']}\n"
                . "Телефон: {$data['phone']}\n"
                . "Источник: " . ($data['place'] ?? '-');

            $ok = $max->sendMessage($text);

            if (! $ok) {
                return ['maxError' => 'Не удалось отправить уведомление о заявке. Позвоните нам.'];
            }
        } catch (\Throwable $exception) {
            Log::error('Ошибка отправки уведомления о заявке', ['exception' => $exception]);
            return ['maxError' => 'Не удалось отправить уведомление о заявке. Позвоните нам.'];
        }

        //отправляем уведомление на почту
        //подправить переменные среды на продакшн
/*        try {
            Mail::to('alraun_work@mail.ru')->send(new OrderNotificationMail($request));
        } catch (\Throwable $exception) {
            Log::error($exception->getMessage());
            return ['notificationMail' => $exception->getMessage()];
        }*/

        return ['success' => 'Заявка отправлена'];
    }
}
