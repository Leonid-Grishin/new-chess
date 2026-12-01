<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UserController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS = 5;
    private const LOGIN_ATTEMPT_WINDOW_SECONDS = 60;
    private const LOGIN_LOCKOUT_SECONDS = 60;

    public function create()
    {
        return view('register');
    }

    public function store(Request $request)
    {
        $rules = [
            'name' => 'required',
            'email' => ['required', 'email:rfc', 'unique:users'],
            'password' => ['required', 'confirmed'],
        ];

        $messages = [
            'name.required' => 'Укажите Имя',
            'email.required' => 'Укажите Почту',
            'email.email' => 'Укажите правильный адрес',
            'email.unique' => 'Адрес занят',
            'password.required' => 'Укажите Пароль',
            'password.confirmed' => 'Пароли не совпадают',
        ];

        //Validator::make($request->all(), $rules, $messages);

        $request->validate($rules, $messages);

        try {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
            ]);

            Auth::login($user);

        } catch (\Throwable $exception) {
            return Redirect::back()->with('message','произошла ошибка !');
        }

        return redirect()->route('index');
    }

    public function login()
    {
        if(Auth::check()) {
            return \redirect()->route('admin.index');
        } else {
            return view('login');
        }

    }

    public function loginAuth(Request $request)
    {
        $rules = [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:255'],
            'password' => ['bail', 'required', 'string'],
        ];

        $messages = [
            'email.required' => 'Укажите Почту',
            'email.string' => 'Укажите правильный адрес',
            'email.email' => 'Укажите правильный адрес',
            'email.max' => 'Адрес не должен превышать 255 символов',
            'password.required' => 'Укажите Пароль',
            'password.string' => 'Укажите корректный пароль',
        ];

        $request->validate($rules, $messages);

        $email = Str::transliterate(Str::lower($request->input('email')));
        $attemptKey = 'login:'.hash('sha256', $email.'|'.$request->ip());
        $lockoutKey = $attemptKey.':lockout';

        if (RateLimiter::tooManyAttempts($lockoutKey, 1)) {
            return $this->loginLockoutResponse($request, $lockoutKey);
        }

        if(Auth::attempt([
            'email' => $request->email,
            'password' => $request->password,
        ])) {
            RateLimiter::clear($attemptKey);
            RateLimiter::clear($lockoutKey);
            $request->session()->regenerate();

            return redirect()->route('admin.index');
        }

        if (RateLimiter::hit($attemptKey, self::LOGIN_ATTEMPT_WINDOW_SECONDS) >= self::MAX_LOGIN_ATTEMPTS) {
            RateLimiter::hit($lockoutKey, self::LOGIN_LOCKOUT_SECONDS);

            return $this->loginLockoutResponse($request, $lockoutKey);
        }

        return redirect()->back()->withInput($request->only('email'))->with('error', 'Неправильный Логин или Пароль');
    }

    private function loginLockoutResponse(Request $request, string $key): RedirectResponse
    {
        $seconds = RateLimiter::availableIn($key);

        return redirect()->back()->withInput($request->only('email'))
            ->with('error', "Слишком много попыток входа. Повторите через {$seconds} сек.");
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('index');
    }
}
