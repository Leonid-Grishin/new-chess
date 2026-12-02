<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Services\AdminFormState;
use App\Services\ReviewFileStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReviewController extends Controller
{
    private const MAX_VIDEO_KILOBYTES = 200 * 1024;

    public function __construct(private ReviewFileStorage $files)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $reviews = Review::orderBy('id', 'desc')->paginate(30);
        return view('admin.reviews.index', ['reviews' => $reviews]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('admin.reviews.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request, true);

        return $this->saveWithFiles($request, $data, function (array $data) {
            Review::create($data);

            return redirect()->route('admin.reviews')->with('success', 'Отзыв добавлен');
        });
    }

    /**
     * @param  int  $id
     * Display the specified resource.
     */
    public function show($id)
    {
        $review = Review::findOrFail($id);
        return view('admin.reviews.show', ['review' => $review]);
    }

    /**
     * @param  int  $id
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        $review = Review::findOrFail($id);
        return view('admin.reviews.edit', ['review' => $review]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): RedirectResponse
    {
        $review = Review::findOrFail($id);
        $data = $this->validatedData($request, false);

        return $this->saveWithFiles($request, $data, function (array $data) use ($review) {
            $review->update($data);

            return redirect()->route('admin.reviews')->with('success', 'Отзыв обновлен');
        }, [$review->poster, $review->video]);
    }

    /**
     * @param  int  $id
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $review = Review::findOrFail($id);
        $oldFiles = [$review->poster, $review->video];
        $review->delete();
        foreach (array_unique($oldFiles) as $path) {
            $this->files->deleteIfUnused($path);
        }

        return redirect()->route('admin.reviews')->with('success', 'Отзыв Удален');
    }

    private function validatedData(Request $request, bool $filesRequired): array
    {
        AdminFormState::remember($request);
        return $request->validate([
            'name' => ['bail', 'nullable', 'string', 'max:255'],
            'description' => ['bail', 'required', 'string', 'max:255'],
            'poster' => ['bail', $filesRequired ? 'required' : 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'video' => ['bail', $filesRequired ? 'required' : 'nullable', 'file', 'mimes:mp4', 'extensions:mp4', 'max:'.self::MAX_VIDEO_KILOBYTES],
        ], [
            'name.string' => 'Укажите имя текстом.',
            'name.max' => 'Имя не должно быть длиннее 255 символов.',
            'description.required' => 'Добавьте описание',
            'description.string' => 'Укажите описание текстом.',
            'description.max' => 'Описание не должно быть длиннее 255 символов.',
            'poster.required' => 'Добавьте обложку для видео',
            'poster.image' => 'Обложка должна быть изображением JPG.',
            'poster.mimes' => 'Обложка должна быть в формате JPG (.jpg).',
            'poster.extensions' => 'Обложка должна иметь расширение .jpg.',
            'poster.max' => 'Обложка не должна превышать 5 МБ.',
            'video.required' => 'Добавьте видео',
            'video.file' => 'Загрузите видеофайл MP4.',
            'video.mimes' => 'Видео должно быть в формате MP4 (.mp4).',
            'video.extensions' => 'Видео должно иметь расширение .mp4.',
            'video.max' => 'Видео не должно превышать 200 МБ.',
        ]);
    }

    private function saveWithFiles(Request $request, array $data, callable $save, array $oldFiles = []): RedirectResponse
    {
        unset($data['poster'], $data['video']);
        $files = [];

        try {
            foreach (['poster' => 'jpg', 'video' => 'mp4'] as $field => $extension) {
                if ($request->hasFile($field)) {
                    $files[$field] = $this->files->store($request->file($field), $extension);
                }
            }

            $data = array_merge($data, $files);
            $response = DB::transaction(fn () => $save($data));
        } catch (\Throwable $exception) {
            foreach ($files as $path) {
                $this->files->discard($path);
            }
            throw $exception;
        }

        foreach (array_unique($oldFiles) as $path) {
            $this->files->deleteIfUnused($path);
        }

        return $response;
    }
}
