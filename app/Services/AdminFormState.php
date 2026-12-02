<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AdminFormState
{
    private const SOURCE = '_admin_form_scope';
    private string $key = '';

    public function __construct(private Request $request)
    {
    }

    public static function remember(Request $request): void
    {
        $route = $request->route();
        $record = array_values($route->parameters())[0] ?? null;
        $request->merge([self::SOURCE => self::key($route->getName(), $record)]);
    }

    public function scope(string $route, Model|int|string|null $record = null): self
    {
        $form = clone $this;
        $form->key = self::key($route, $record);
        return $form;
    }

    public function active(): bool
    {
        return $this->key !== '' && $this->request->session()->getOldInput(self::SOURCE) === $this->key;
    }

    public function old(string $field, mixed $default = null): ?string
    {
        return $this->text($this->active() ? $this->request->session()->getOldInput($field, $default) : $default);
    }

    public function checked(string $field, bool $default = false): bool
    {
        return $this->active()
            ? $this->boolean($this->request->session()->getOldInput($field))
            : $default;
    }

    public function item(string $list, Model $record, string $field): ?string
    {
        $input = $this->itemInput($list, $record);
        return $this->text($input !== null && array_key_exists($field, $input) ? $input[$field] : $record->{$field});
    }

    public function itemChecked(string $list, Model $record, string $field = 'is_active'): bool
    {
        $input = $this->itemInput($list, $record);
        return $input === null ? (bool) $record->{$field} : $this->boolean($input[$field] ?? null);
    }

    public function rows(string $field, iterable $default, array $fields = ['id', 'text', 'sort_order']): array
    {
        $input = $this->active() ? $this->request->session()->getOldInput($field, []) : $default;
        $rows = [];
        if (!is_iterable($input)) {
            return $rows;
        }
        foreach ($input as $row) {
            if ($row instanceof Model) {
                $row = $row->only($fields);
            }
            if (is_array($row)) {
                $values = [];
                foreach ($fields as $column) {
                    $values[$column] = $this->text($row[$column] ?? ($column === 'sort_order' ? 0 : null));
                }
                $rows[] = $values;
            }
        }
        return $rows;
    }

    private function itemInput(string $list, Model $record): ?array
    {
        if (!$this->active()) {
            return null;
        }
        $rows = $this->request->session()->getOldInput($list, []);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['id']) && is_scalar($row['id']) && (string) $row['id'] === (string) $record->getKey()) {
                return $row;
            }
        }
        return null;
    }

    private static function key(string $route, Model|int|string|null $record): string
    {
        return $route.':'.($record instanceof Model ? $record->getKey() : $record);
    }

    private function text(mixed $value): ?string
    {
        return $value === null ? null : (is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''));
    }

    private function boolean(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }
}
