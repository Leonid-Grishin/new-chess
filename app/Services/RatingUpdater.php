<?php

namespace App\Services;

use App\Exceptions\RatingUpdateException;
use App\Exceptions\StudentRatingException;
use App\Models\RatingUpdateRun;
use App\Models\Student;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RatingUpdater
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    public function __construct(private FshrRatingFeed $feed)
    {
    }

    public function run(array $types, string $source): RatingUpdateRun
    {
        $types = array_values(array_unique($types));
        if ($types === [] || array_diff($types, array_keys(RatingUpdateRun::TYPE_LABELS)) !== [] || !in_array($source, ['manual', 'scheduled'], true)) {
            throw new \InvalidArgumentException('Некорректные параметры обновления рейтинга.');
        }

        $lock = Cache::lock('fshr-rating-update', 600);
        if (!$lock->get()) {
            throw new RatingUpdateException('Обновление рейтинга уже выполняется. Попробуйте позже.');
        }

        try {
            if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0 && (int) ini_get('max_execution_time') < 300) {
                set_time_limit(300);
            }
            $run = RatingUpdateRun::create([
                'source' => $source, 'types' => $types, 'status' => 'running',
                'results' => RatingUpdateRun::emptyResults($types), 'skipped_details' => [], 'started_at' => now(),
            ]);

            try {
                $students = Student::withTrashed()->orderBy('id')->get(['id', 'fshr_id']);
                $ids = $students->map(fn (Student $student) => FshrRatingFeed::normalizeId((string) $student->fshr_id))->filter()->unique()->values()->all();
                $feeds = [];
                foreach ($types as $type) {
                    $feeds[$type] = $this->feed->fetch($type, $ids);
                }

                // Savepoints isolate individual records; a system failure rolls back the entire run.
                DB::transaction(function () use ($students, $feeds, $types, $run) {
                    $results = RatingUpdateRun::emptyResults($types);
                    $details = [];
                    foreach ($students as $student) {
                        try {
                            $outcomes = DB::transaction(fn () => $this->updateStudent($student, $feeds, $types));
                        } catch (StudentRatingException $exception) {
                            $outcomes = array_fill_keys($types, $exception->getMessage());
                        } catch (QueryException $exception) {
                            $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                            if ($this->causedByLostConnection($exception) || $this->causedByConcurrencyError($exception)
                                || !in_array(substr($state, 0, 2), ['22', '23'], true)) {
                                throw $exception;
                            }
                            Log::warning('Не удалось сохранить рейтинг отдельного ученика', ['student_id' => $student->id, 'exception' => $exception]);
                            $outcomes = array_fill_keys($types, 'Не удалось сохранить данные ученика.');
                        }

                        foreach ($outcomes as $type => $reason) {
                            if ($reason === null) {
                                $results[$type]['updated']++;
                            } else {
                                $results[$type]['skipped']++;
                                $detail = ['student_id' => $student->id, 'type' => $type, 'reason' => $reason];
                                $details[] = $detail;
                                Log::warning('Рейтинг ученика пропущен', $detail);
                            }
                        }
                    }

                    $run->fill([
                        'results' => $results, 'skipped_details' => $details,
                        'status' => $details === [] ? 'success' : 'partial', 'finished_at' => now(),
                    ])->saveOrFail();
                });
            } catch (Throwable $exception) {
                Log::error('Обновление рейтингов ФШР остановлено', ['run_id' => $run->id, 'exception' => $exception]);
                $run->fill([
                    'status' => 'failed', 'results' => RatingUpdateRun::emptyResults($types), 'skipped_details' => [], 'finished_at' => now(),
                    'message' => $exception instanceof RatingUpdateException ? $exception->getMessage() : 'Не удалось завершить обновление. Прежние рейтинги сохранены. Подробности записаны в журнале.',
                ]);
                try {
                    $run->saveOrFail();
                } catch (Throwable $historyException) {
                    Log::critical('Не удалось записать результат обновления рейтингов', ['run_id' => $run->id, 'exception' => $historyException]);
                }
            }

            if (in_array($run->status, ['success', 'partial'], true)) {
                try {
                    // Clear only after commit, so another request cannot cache old, uncommitted data.
                    foreach ($types as $type) {
                        if ($run->results[$type]['updated'] > 0) {
                            Cache::forget($type === 'classic' ? 'ratingClassic' : 'ratingRapid');
                        }
                    }
                } catch (Throwable $exception) {
                    Log::error('Рейтинги сохранены, но не удалось очистить кеш', ['run_id' => $run->id, 'exception' => $exception]);
                    $run->fill(['status' => 'warning', 'message' => 'Рейтинги сохранены, но кеш сайта не обновлён. Повторите запуск.']);
                    try {
                        $run->saveOrFail();
                    } catch (Throwable $historyException) {
                        Log::critical('Не удалось записать предупреждение об обновлении кеша', ['run_id' => $run->id, 'exception' => $historyException]);
                    }
                }
            }

            return $run;
        } finally {
            try {
                $lock->release();
            } catch (Throwable $exception) {
                Log::warning('Не удалось снять блокировку обновления рейтингов', ['exception' => $exception]);
            }
        }
    }

    private function updateStudent(Student $snapshot, array $feeds, array $types): array
    {
        $student = Student::withTrashed()->lockForUpdate()->find($snapshot->id);
        if ($student === null) {
            throw new StudentRatingException('Ученик удалён во время обновления.');
        }
        if ((string) $student->fshr_id !== (string) $snapshot->fshr_id) {
            throw new StudentRatingException('ID ФШР изменён во время обновления. Повторите запуск.');
        }

        $id = FshrRatingFeed::normalizeId((string) $student->fshr_id);
        if ($student->fshr_id && $id === null) {
            throw new StudentRatingException('У ученика некорректный ID ФШР.');
        }
        $outcomes = [];
        foreach ($types as $type) {
            $entry = $id === null ? ['rating' => 1000, 'reason' => null] : ($feeds[$type][$id] ?? ['rating' => null, 'reason' => 'ID ученика не найден в файле ФШР.']);
            if ($entry['rating'] === null) {
                $outcomes[$type] = $entry['reason'];
                continue;
            }

            $field = 'rating_'.$type;
            $old = $student->{$field};
            if ($old !== null && filter_var($old, FILTER_VALIDATE_INT) === false) {
                $outcomes[$type] = 'У ученика некорректное текущее значение рейтинга.';
                continue;
            }
            $delta = $id === null ? 0 : $entry['rating'] - (int) $old;
            if ($delta < -2147483648 || $delta > 2147483647) {
                $outcomes[$type] = 'Изменение рейтинга выходит за допустимые пределы.';
                continue;
            }

            $student->{$field} = $entry['rating'];
            $student->{$field.'_change'} = $delta;
            $student->{$field.'_change_class'} = $delta > 0 ? 'up' : ($delta < 0 ? 'down' : null);
            $outcomes[$type] = null;
        }
        if (in_array(null, $outcomes, true) && !$student->save()) {
            throw new StudentRatingException('Изменения ученика не сохранены.');
        }

        return $outcomes;
    }
}
