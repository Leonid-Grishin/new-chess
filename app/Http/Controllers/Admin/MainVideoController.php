<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\MainVideoStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MainVideoController extends Controller
{
    public function __construct(private MainVideoStorage $storage)
    {
    }

    /**
     * Страница редактирования видео.
     */
    public function edit()
    {
        $directory = public_path('video');

        $currentPoster = $this->findAsset(
            $directory,
            'poster',
            ['jpg']
        );

        $currentVideo = $this->findAsset(
            $directory,
            'video',
            ['mp4']
        );

        $currentVideoPreview = $this->findAsset(
            $directory,
            'video-prev',
            ['mp4']
        );

        return view('admin.video', [
            'currentPoster' => $currentPoster,
            'currentVideo' => $currentVideo,
            'currentVideoPreview' => $currentVideoPreview,
        ]);
    }

    /**
     * Сохранение видеофайлов.
     */
    public function update(Request $request)
    {
        $request->validate([
            'poster' => [
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],

            'video' => [
                'nullable',
                'file',
                'mimes:mp4',
                'extensions:mp4',
            ],

            'video_prev' => [
                'nullable',
                'file',
                'mimes:mp4',
                'extensions:mp4',
            ],
        ], [
            'poster.image' => 'Превью должно быть изображением.',

            'poster.mimes' => 'Превью должно быть в формате JPG (.jpg).',
            'poster.extensions' => 'Превью должно иметь расширение .jpg.',

            'poster.max' => 'Размер изображения не должен превышать 5 МБ.',

            'video.mimes' => 'Основное видео должно быть в формате MP4 (.mp4).',
            'video.extensions' => 'Основное видео должно иметь расширение .mp4.',

            'video_prev.mimes' => 'Превью-видео должно быть в формате MP4 (.mp4).',
            'video_prev.extensions' => 'Превью-видео должно иметь расширение .mp4.',
        ]);

        $uploads = [];
        foreach (['poster', 'video', 'video_prev'] as $field) {
            if ($request->hasFile($field)) {
                $uploads[$field] = $request->file($field);
            }
        }

        try {
            $this->storage->replace($uploads);
        } catch (\Throwable $exception) {
            Log::error('Ошибка обновления главного видеоблока', ['exception' => $exception]);

            return redirect()->route('admin.video')->withErrors([
                'video_block' => 'Не удалось обновить видеоблок. Попробуйте ещё раз.',
            ]);
        }

        return redirect()
            ->route('admin.video')
            ->with('success', 'Видео-блок успешно обновлён.');
    }

    /**
     * Поиск существующего файла.
     */
    private function findAsset(
        string $directory,
        string $fileName,
        array $extensions
    ): ?string {
        foreach ($extensions as $extension) {
            $file = $directory . '/' . $fileName . '.' . $extension;

            if (file_exists($file)) {
                return asset(
                    'video/' . $fileName . '.' . $extension
                );
            }
        }

        return null;
    }

}
