<?php

namespace App\Services;

use App\Exceptions\RatingUpdateException;
use App\Models\RatingUpdateRun;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class FshrRatingFeed
{
    public const URLS = [
        'classic' => 'https://ratings.ruchess.ru/api/smaster_standard.csv',
        'rapid' => 'https://ratings.ruchess.ru/api/smaster_rapid.csv',
    ];

    public function fetch(string $type, array $studentIds): array
    {
        $label = RatingUpdateRun::TYPE_LABELS[$type];
        $stream = tmpfile();
        if ($stream === false) {
            throw new RatingUpdateException('Не удалось подготовить загрузку файла ФШР. Рейтинги не изменены.');
        }

        try {
            try {
                $response = Http::connectTimeout(10)->timeout(120)->sink($stream)->get(self::URLS[$type]);
            } catch (Throwable $exception) {
                throw new RatingUpdateException('Не удалось загрузить файл ФШР ('.$label.'). Рейтинги не изменены.', 0, $exception);
            }
            if (!$response->successful()) {
                throw new RatingUpdateException('Файл ФШР недоступен ('.$label.'). Рейтинги не изменены.');
            }

            rewind($stream);
            $wanted = array_fill_keys($studentIds, true);
            $ratings = [];
            $validRows = 0;
            $invalidIdRows = 0;
            $line = 0;
            while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
                $line++;
                if ($row === [null]) {
                    continue;
                }
                $id = self::normalizeId(trim(preg_replace('/\A\xEF\xBB\xBF/', '', $row[0] ?? '')));
                if ($id === null) {
                    // Official files also contain isolated eight-column records without an ID.
                    if (count($row) === 8) {
                        $invalidIdRows++;
                        continue;
                    }
                    throw new RatingUpdateException('Некорректный формат файла ФШР ('.$label.'). Рейтинги не изменены.', 0,
                        new \RuntimeException('CSV row '.$line.', columns '.count($row).', ID prefix hex '.bin2hex(substr($row[0] ?? '', 0, 16)))
                    );
                }
                if (count($row) !== 8) {
                    if (isset($wanted[$id])) {
                        $ratings[$id] = ['rating' => null, 'reason' => 'В строке ФШР неверное количество полей.'];
                    }
                    continue;
                }
                $validRows++;
                if (!isset($wanted[$id])) {
                    continue;
                }
                if (isset($ratings[$id])) {
                    $ratings[$id] = ['rating' => null, 'reason' => 'В файле ФШР найдено несколько строк с одним ID.'];
                    continue;
                }

                $value = trim($row[4]);
                $rating = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
                $reason = $value === '' || $value === '0'
                    ? 'В файле ФШР пока нет действующего рейтинга.'
                    : 'В файле ФШР указан некорректный рейтинг.';
                $ratings[$id] = ['rating' => $rating === false ? null : $rating, 'reason' => $rating === false ? $reason : null];
            }
            if ($validRows === 0 || !feof($stream)) {
                throw new RatingUpdateException('Файл ФШР пуст или повреждён ('.$label.'). Рейтинги не изменены.');
            }
            if ($invalidIdRows > 0) {
                Log::warning('Пропущены строки ФШР без корректного ID', ['type' => $type, 'rows' => $invalidIdRows]);
            }

            return $ratings;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public static function normalizeId(?string $value): ?string
    {
        $value = ltrim(trim($value ?? ''), '0');

        return $value !== '' && preg_match('/\A[0-9]{1,10}\z/', $value) === 1 && (int) $value <= 2147483647 ? $value : null;
    }
}
