<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Price;
use App\Services\AdminFormState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PriceController extends Controller
{
    public function index()
    {
        $prices = Price::with('items')
            ->orderBy('sort_order')
            ->get();

        return view('admin.prices.index', compact('prices'));
    }

    public function create()
    {
        return view('admin.prices.create');
    }

    public function store(Request $request)
    {
        $data = $this->validatePrice($request);

        DB::transaction(function () use ($data) {
            $price = Price::create([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'price' => $data['price'] ?? null,
                'sort_order' => $data['sort_order'] ?? 0,
                'is_active' => $data['is_active'],
            ]);

            foreach ($data['items'] ?? [] as $item) {
                $price->items()->create([
                    'title' => $item['title'],
                    'sort_order' => $item['sort_order'] ?? 0,
                ]);
            }
        });

        return redirect()
            ->route('admin.prices')
            ->with('success', 'Цена успешно добавлена');
    }

    public function edit(Price $price)
    {
        $price->load('items');

        return view('admin.prices.edit', compact('price'));
    }

    public function update(Request $request, Price $price)
    {
        $data = $this->validatePrice($request);

        DB::transaction(function () use ($data, $price) {
            $price = Price::lockForUpdate()->findOrFail($price->id);
            $price->update([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'price' => $data['price'] ?? null,
                'sort_order' => $data['sort_order'] ?? 0,
                'is_active' => $data['is_active'],
            ]);

            $price->items()->delete();

            foreach ($data['items'] ?? [] as $item) {
                $price->items()->create([
                    'title' => $item['title'],
                    'sort_order' => $item['sort_order'] ?? 0,
                ]);
            }
        });

        return redirect()
            ->route('admin.prices')
            ->with('success', 'Цена успешно обновлена');
    }

    private function validatePrice(Request $request): array
    {
        AdminFormState::remember($request);
        $data = $request->validate([
            'title' => ['bail', 'required', 'string', 'max:255'],
            'description' => ['bail', 'nullable', 'string', static function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > 65535) {
                    $fail('Поле «:attribute» слишком длинное. Сократите текст.');
                }
            }],
            'price' => ['bail', 'nullable', 'string', 'max:255'],
            'sort_order' => ['bail', 'nullable', 'integer', 'min:0', 'max:4294967295'],
            'is_active' => ['bail', 'nullable', 'boolean'],
            'items' => ['bail', 'nullable', 'array'],
            'items.*' => ['bail', 'required', 'array:title,sort_order'],
            'items.*.title' => ['bail', 'required', 'string', 'max:255'],
            'items.*.sort_order' => ['bail', 'nullable', 'integer', 'min:0', 'max:4294967295'],
        ], [
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'boolean' => 'Недопустимое значение поля «:attribute».',
            'array' => 'Не удалось распознать поле «:attribute». Обновите страницу.',
            'items.*.array' => 'Не удалось распознать пункт списка. Обновите страницу.',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
            ],
        ], [
            'title' => 'Название карточки',
            'description' => 'Описание',
            'price' => 'Цена',
            'sort_order' => 'Порядок отображения',
            'is_active' => 'Показывать на сайте',
            'items' => 'Список преимуществ',
            'items.*.title' => 'Текст пункта',
            'items.*.sort_order' => 'Порядок пункта',
        ]);
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }

    public function destroy(Price $price)
    {
        $price->delete();

        return redirect()
            ->route('admin.prices')
            ->with('success', 'Цена удалена');
    }
}
