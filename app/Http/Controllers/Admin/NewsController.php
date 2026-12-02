<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\News;
use App\Services\AdminFormState;
use App\Services\NewsImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NewsController extends Controller
{

    public function __construct(private NewsImageStorage $images)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $news = News::orderBy('id', 'desc')->paginate(30);
        return view('admin.news.index', ['news' => $news]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('admin.news.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request, true);

        return $this->saveWithImage($request, $data, function (array $data) {
            News::create($data);

            return redirect()->route('admin.news')->with('success', 'Новость добавлена');
        });
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $new = News::findOrFail($id);
        return view('admin.news.show', ['new' => $new]);
    }

    /**
     * @param  int  $id
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        $new = News::findOrFail($id);
        return view('admin.news.edit', ['new' => $new]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        $new = News::findOrFail($id);
        $data = $this->validatedData($request, false);

        return $this->saveWithImage($request, $data, function (array $data) use ($new) {
            $new->update($data);

            return redirect()->route('admin.news')->with('success', 'Новость обновлена');
        }, $new->image);
    }

    /**
     * @param  int  $id
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $new = News::findOrFail($id);
        $oldImage = $new->image;
        $new->delete();
        $this->images->deleteIfUnused($oldImage);

        return redirect()->route('admin.news')->with('success', 'Новость удалена');
    }

    private function validatedData(Request $request, bool $imageRequired): array
    {
        AdminFormState::remember($request);
        return $request->validate([
            'date' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'title' => ['bail', 'required', 'string', 'max:255'],
            'link' => ['bail', 'required', 'string', 'max:90', 'url:http,https'],
            'image' => ['bail', $imageRequired ? 'required' : 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
        ], [
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'max' => ['string' => 'Поле «:attribute» должно содержать не более :max символов.'],
            'date.date_format' => 'Укажите корректную дату в формате ГГГГ-ММ-ДД.',
            'date.after_or_equal' => 'Укажите дату от 01.01.1000 до 31.12.9999.',
            'date.before_or_equal' => 'Укажите дату от 01.01.1000 до 31.12.9999.',
            'link.url' => 'Укажите корректную ссылку, начинающуюся с http:// или https://.',
            'image.required' => 'Добавьте Изображение',
            'image.image' => 'Изображение должно быть фотографией JPG.',
            'image.mimes' => 'Изображение должно быть в формате JPG (.jpg).',
            'image.extensions' => 'Изображение должно иметь расширение .jpg.',
            'image.max' => 'Изображение не должно превышать 5 МБ.',
        ], ['date' => 'Дата', 'title' => 'Заголовок', 'link' => 'Ссылка']);
    }

    private function saveWithImage(Request $request, array $data, callable $save, ?string $oldImage = null): RedirectResponse
    {
        unset($data['image']);
        $newImage = null;

        try {
            if ($request->hasFile('image')) {
                $newImage = $this->images->store($request->file('image'));
                $data['image'] = $newImage;
            }

            $response = DB::transaction(fn () => $save($data));
        } catch (\Throwable $exception) {
            if ($newImage !== null) {
                $this->images->discard($newImage);
            }
            throw $exception;
        }

        if ($newImage !== null) {
            $this->images->deleteIfUnused($oldImage);
        }

        return $response;
    }
}
