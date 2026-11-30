<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteSettingController extends Controller
{
    public function edit(SiteSetting $siteSettings): View
    {
        return view('admin.settings', compact('siteSettings'));
    }

    public function update(Request $request, SiteSetting $siteSettings): RedirectResponse
    {
        $validated = $request->validate([
            'phone' => [
                'bail',
                'required',
                'string',
                'max:50',
                'regex:/^\+?[0-9][0-9 ()-]*[0-9]$/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $digits = preg_replace('/\D/', '', $value);

                    if (strlen($digits) < 7 || strlen($digits) > 15) {
                        $fail('Телефон должен содержать от 7 до 15 цифр.');
                    }
                },
            ],
        ], [
            'phone.required' => 'Укажите телефон сайта.',
            'phone.string' => 'Укажите телефон строкой.',
            'phone.max' => 'Телефон не должен превышать 50 символов.',
            'phone.regex' => 'Используйте цифры, пробелы, скобки, дефисы и знак + в начале номера.',
        ]);

        $siteSettings->update($validated);

        return redirect()->route('admin.settings.edit')->with('success', 'Настройки сайта сохранены.');
    }
}
