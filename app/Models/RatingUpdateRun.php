<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RatingUpdateRun extends Model
{
    public const TYPE_LABELS = ['classic' => 'Классика', 'rapid' => 'Рапид'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'types' => 'array', 'results' => 'array', 'skipped_details' => 'array',
            'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
        ];
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'running' => 'Выполняется',
            'success' => 'Завершено',
            'partial' => 'Завершено с пропусками',
            'warning' => 'Завершено с замечанием',
            default => 'Ошибка — рейтинги не изменены',
        };
    }

    public function summary(): string
    {
        if ($this->status === 'failed') {
            return $this->message;
        }

        $parts = [$this->statusLabel().'.'];
        foreach ($this->types as $type) {
            $result = $this->results[$type];
            $parts[] = self::TYPE_LABELS[$type].': обновлено '.$result['updated'].', пропущено '.$result['skipped'].'.';
        }
        if ($this->message) {
            $parts[] = $this->message;
        }

        return implode(' ', $parts);
    }

    public static function emptyResults(array $types): array
    {
        return array_fill_keys($types, ['updated' => 0, 'skipped' => 0]);
    }
}
