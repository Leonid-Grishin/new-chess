<?php

namespace App\Services;

use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

class CampSliderUpdater
{
    public function __construct(private CampLocationImageStorage $locationImages, private CampGalleryImageStorage $galleryImages)
    {
    }

    public function location(array $rows): void
    {
        $this->save($this->locationImages, function (array &$created) use ($rows) {
            return $this->stageRows($rows, ['image_prev'], $this->locationImages, $created);
        }, function (array $rows, array &$old) {
            $current = CampLocationSlider::lockForUpdate()->get()->keyBy('id');
            $this->replaceList($current, $rows, ['image_prev'], CampLocationSlider::class, $old);
        });
    }

    public function gallery(array $fixed, array $hidden): void
    {
        $this->save($this->galleryImages, function (array &$created) use ($fixed, $hidden) {
            return [
                'fixed' => $this->stageRows($fixed, ['image_prev', 'image_big'], $this->galleryImages, $created),
                'hidden' => $this->stageRows($hidden, ['image_big'], $this->galleryImages, $created),
            ];
        }, function (array $data, array &$old) {
            $current = CampGallerySlider::lockForUpdate()->get()->keyBy('id');
            foreach ($data['fixed'] as $id => $row) {
                $record = $this->existing($current, (int) $id, CampGallerySlider::class);
                $this->replaceImages($record, $row, ['image_prev', 'image_big'], $old);
                if ($record->isDirty()) {
                    $record->saveOrFail();
                }
            }
            $this->replaceList($current->filter(fn ($row) => $row->id > 5), $data['hidden'], ['image_big'], CampGallerySlider::class, $old, true);
        });
    }

    private function save(JpegImageStorage $images, callable $stage, callable $persist): void
    {
        $created = [];
        $old = [];
        try {
            $rows = $stage($created);
            DB::transaction(function () use ($persist, $rows, &$old) {
                $persist($rows, $old);
            });
        } catch (Throwable $exception) {
            foreach ($created as $path) {
                $images->discard($path);
            }
            throw $exception;
        }

        foreach (array_unique($old) as $path) {
            $images->deleteIfUnused($path);
        }
    }

    private function stageRows(array $rows, array $fields, JpegImageStorage $images, array &$created): array
    {
        foreach ($rows as $index => $row) {
            $rows[$index] = array_intersect_key($row, array_flip(['id', 'order']));
            foreach ($fields as $field) {
                if (($row[$field] ?? null) instanceof UploadedFile) {
                    $path = $images->store($row[$field]);
                    $created[] = $path;
                    $rows[$index][$field] = $path;
                }
            }
        }

        return $rows;
    }

    private function replaceList(Collection $current, array $rows, array $fields, string $model, array &$old, bool $reserveFixedIds = false): void
    {
        $ids = array_filter(array_column($rows, 'id'));
        $nextId = $reserveFixedIds ? max(6, (int) $model::max('id') + 1) : null;
        foreach ($current as $record) {
            if (!in_array($record->id, $ids)) {
                $old[] = $record->image_prev;
                $old[] = $record->image_big;
                $record->delete();
            }
        }

        foreach ($rows as $row) {
            $record = empty($row['id']) ? new $model() : $this->existing($current, (int) $row['id'], $model);
            if (!$record->exists && $reserveFixedIds) {
                $record->id = $nextId++;
            }
            $record->order = $row['order'] ?? $record->order ?? 0;
            $this->replaceImages($record, $row, $fields, $old);
            $record->saveOrFail();
        }
    }

    private function replaceImages(Model $record, array $row, array $fields, array &$old): void
    {
        foreach ($fields as $field) {
            if (isset($row[$field])) {
                if ($record->exists) {
                    $old[] = $record->{$field};
                }
                $record->{$field} = $row[$field];
            }
        }
    }

    private function existing(Collection $current, int $id, string $model): Model
    {
        $record = $current->get($id);
        if ($record === null) {
            throw (new ModelNotFoundException())->setModel($model, [$id]);
        }

        return $record;
    }
}
