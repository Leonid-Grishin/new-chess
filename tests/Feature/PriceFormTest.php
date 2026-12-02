<?php

namespace Tests\Feature;

use App\Models\Price;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PriceFormTest extends TestCase
{
    private Price $price;
    private Price $otherPrice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $this->price = Price::create(['title' => 'Existing price', 'description' => 'Description', 'price' => '4500', 'sort_order' => 1, 'is_active' => true]);
        $this->otherPrice = Price::create(['title' => 'Other price', 'sort_order' => 2, 'is_active' => false]);
        foreach ([$this->price, $this->otherPrice] as $price) {
            $price->items()->create(['title' => 'First '.$price->id, 'sort_order' => 0]);
            $price->items()->create(['title' => 'Second '.$price->id, 'sort_order' => 1]);
        }
    }

    public function test_invalid_content_is_rejected_before_changing_prices_or_their_items(): void
    {
        $cases = [
            [['title' => null], 'title'],
            [['title' => str_repeat('я', 256)], 'title'],
            [['title' => ['unexpected']], 'title'],
            [['description' => str_repeat('a', 65536)], 'description'],
            [['description' => str_repeat('я', 32768)], 'description'],
            [['description' => str_repeat('🙂', 16384)], 'description'],
            [['description' => ['unexpected']], 'description'],
            [['price' => str_repeat('я', 256)], 'price'],
            [['price' => ['unexpected']], 'price'],
            [['is_active' => 'yes'], 'is_active'],
            [['items' => 'invalid'], 'items'],
            [['items' => [7 => 'invalid']], 'items.7'],
            [['items' => [7 => []]], 'items.7'],
            [['items' => [7 => ['title' => 'Item', 'price_id' => $this->otherPrice->id]]], 'items.7'],
            [['items' => [7 => ['title' => str_repeat('я', 256)]]], 'items.7.title'],
            [['items' => [7 => ['title' => ['unexpected']]]], 'items.7.title'],
        ];
        foreach ([4294967296, '999999999999999999999999', -1, 1.5, 'abc', ['unexpected']] as $bad) {
            $cases[] = [['sort_order' => $bad], 'sort_order'];
            $cases[] = [['items' => [7 => ['title' => 'Item', 'sort_order' => $bad]]], 'items.7.sort_order'];
        }
        foreach ([false, true] as $updating) {
            foreach ($cases as [$payload, $field]) {
                $before = $this->snapshot();
                $this->json($updating ? 'PUT' : 'POST', $this->action($updating), $payload + ['title' => 'Must not save'])
                    ->assertUnprocessable()->assertJsonValidationErrors($field)->assertSessionMissing('success');
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_valid_boundaries_and_formatted_prices_are_saved_without_truncating_utf8_or_html(): void
    {
        $other = $this->otherPrice->items()->get()->toJson();
        foreach ([str_repeat('a', 65535), '<p>'.str_repeat('я', 32764).'</p>', str_repeat('🙂', 16383).'abc'] as $description) {
            $this->assertSame(65535, strlen($description));
            foreach ([0, 4294967295] as $sort) {
                $payload = ['title' => str_repeat('я', 255), 'description' => $description, 'price' => 'от 4 500 ₽ / месяц',
                    'sort_order' => (string) $sort, 'is_active' => 1,
                    'items' => [7 => ['title' => str_repeat('я', 255), 'sort_order' => (string) $sort]]];
                $this->post($this->action(false), $payload)->assertRedirect(route('admin.prices'))->assertSessionHasNoErrors();
                $this->put($this->action(true), $payload)->assertRedirect(route('admin.prices'))->assertSessionHasNoErrors();
                foreach ([Price::latest('id')->firstOrFail(), $this->price->fresh()] as $record) {
                    $this->assertSame($description, $record->description);
                    $this->assertSame($payload['title'], $record->title);
                    $this->assertSame($payload['price'], $record->price);
                    $this->assertSame($sort, (int) $record->sort_order);
                    $this->assertSame($sort, (int) $record->items()->sole()->sort_order);
                    $this->assertSame($payload['title'], $record->items()->sole()->title);
                }
            }
        }
        $this->put($this->action(true), ['title' => "Абонемент\nна 4 занятия", 'price' => str_repeat('я', 255)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('я', 255), $this->price->fresh()->price);
        $this->assertSame("Абонемент\nна 4 занятия", $this->price->fresh()->title);
        $this->assertSame($other, $this->otherPrice->items()->get()->toJson());
    }

    public function test_visibility_uses_the_boolean_value_instead_of_just_the_presence_of_the_field(): void
    {
        foreach ([[], ['is_active' => null], ['is_active' => false], ['is_active' => 0], ['is_active' => '0'], ['is_active' => true], ['is_active' => 1], ['is_active' => '1']] as $extra) {
            $payload = ['title' => 'Visibility'] + $extra;
            $expected = in_array($extra['is_active'] ?? null, [true, 1, '1'], true);
            $this->post($this->action(false), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($expected, Price::latest('id')->firstOrFail()->is_active);
            $this->put($this->action(true), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($expected, $this->price->fresh()->is_active);
        }
    }

    public function test_empty_optional_fields_and_sorting_still_save_nulls_and_zero_defaults(): void
    {
        foreach ([false, true] as $updating) {
            foreach ([[], ['description' => '', 'price' => '', 'sort_order' => '', 'is_active' => '']] as $extra) {
                $this->call($updating ? 'PUT' : 'POST', $this->action($updating), ['title' => 'Optional',
                    'items' => [['title' => 'Item', 'sort_order' => null]]] + $extra)->assertRedirect()->assertSessionHasNoErrors();
                $record = $updating ? $this->price->fresh() : Price::latest('id')->firstOrFail();
                $this->assertNull($record->description);
                $this->assertNull($record->price);
                $this->assertSame(0, (int) $record->sort_order);
                $this->assertSame(0, (int) $record->items()->sole()->sort_order);
                $this->assertFalse($record->is_active);
            }
        }
    }

    public function test_create_form_restores_multiple_sparse_items_and_unchecked_visibility_and_can_be_resubmitted(): void
    {
        $before = $this->snapshot();
        $payload = ['title' => 'Draft new price', 'description' => '', 'price' => 'по запросу', 'sort_order' => -1,
            'items' => [4 => ['title' => 'New one', 'sort_order' => 4], 'new_sparse' => ['title' => 'New two', 'sort_order' => 5]]];
        $this->from(route('admin.prices.create'))->post($this->action(false), $payload)->assertRedirect(route('admin.prices.create'))->assertSessionHasErrors('sort_order');
        $html = $this->get(route('admin.prices.create'))->assertOk()->getContent();
        $fields = $this->fields($html);
        $this->assertSame('Draft new price', $fields['title']);
        $this->assertSame('', $fields['description']);
        $this->assertSame('0', $fields['is_active']);
        $this->assertSame([['title' => 'New one', 'sort_order' => '4'], ['title' => 'New two', 'sort_order' => '5']], $fields['items']);
        $this->assertStringContainsString('let index = 2;', $html);
        $this->assertSame($before, $this->snapshot());
        $fields['sort_order'] = 0;
        $this->post($this->action(false), $fields)->assertRedirect()->assertSessionHasNoErrors();
        $new = Price::where('title', 'Draft new price')->sole();
        $this->assertSame(['New one', 'New two'], $new->items()->pluck('title')->all());
        $this->assertFalse($new->is_active);
    }

    public function test_edit_form_restores_added_changed_and_removed_items_and_can_be_resubmitted(): void
    {
        $before = $this->snapshot();
        $foreign = $this->otherPrice->items()->get()->toJson();
        $payload = ['title' => 'Draft edit', 'description' => 'Edited description', 'price' => '', 'sort_order' => -1,
            '_admin_form_scope' => 'admin.prices.update:'.$this->otherPrice->id,
            'items' => [4 => ['title' => 'Changed first', 'sort_order' => 2], 14 => ['title' => 'Added one', 'sort_order' => 3], 24 => ['title' => 'Added two', 'sort_order' => 4]]];
        $this->from(route('admin.prices.edit', $this->price))->put($this->action(true), $payload)->assertRedirect()->assertSessionHasErrors('sort_order');
        $html = $this->get(route('admin.prices.edit', $this->price))->assertOk()->getContent();
        $fields = $this->fields($html);
        $this->assertSame('Draft edit', $fields['title']);
        $this->assertSame('', $fields['price']);
        $this->assertSame('0', $fields['is_active']);
        $this->assertSame(['Changed first', 'Added one', 'Added two'], array_column($fields['items'], 'title'));
        $this->assertStringNotContainsString('Second '.$this->price->id, $html);
        $this->assertStringContainsString('let itemIndex = 3;', $html);
        $this->assertSame($before, $this->snapshot());
        $fields['sort_order'] = 0;
        $this->put($this->action(true), $fields)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Changed first', 'Added one', 'Added two'], $this->price->items()->pluck('title')->all());
        $this->assertFalse($this->price->fresh()->is_active);
        $this->assertSame($foreign, $this->otherPrice->items()->get()->toJson());
    }

    public function test_clearing_every_item_stays_empty_after_errors_and_can_be_saved(): void
    {
        foreach ([false, true] as $updating) {
            foreach ([[], ['items' => null], ['items' => []]] as $extra) {
                $before = $this->snapshot();
                $page = $updating ? route('admin.prices.edit', $this->price) : route('admin.prices.create');
                $this->from($page)->call($updating ? 'PUT' : 'POST', $this->action($updating), ['title' => 'Empty list', 'sort_order' => -1] + $extra)->assertSessionHasErrors('sort_order');
                $html = $this->get($page)->assertOk()->getContent();
                $fields = $this->fields($html);
                $this->assertArrayNotHasKey('items', $fields);
                $this->assertStringContainsString($updating ? 'let itemIndex = 0;' : 'let index = 0;', $html);
                $this->assertSame($before, $this->snapshot());
                $fields['sort_order'] = 0;
                $this->call($updating ? 'PUT' : 'POST', $this->action($updating), $fields)->assertRedirect()->assertSessionHasNoErrors();
                $record = $updating ? $this->price : Price::latest('id')->firstOrFail();
                $this->assertSame(0, $record->items()->count());
                $this->assertSame(2, $this->otherPrice->items()->count());
                if ($updating) {
                    $this->price->items()->create(['title' => 'Restored fixture', 'sort_order' => 0]);
                }
            }
        }
    }

    public function test_drafts_do_not_leak_into_other_records_or_the_create_form_and_initial_values_stay_intact(): void
    {
        $other = $this->fields($this->get(route('admin.prices.edit', $this->otherPrice))->assertOk()->getContent());
        $create = $this->fields($this->get(route('admin.prices.create'))->assertOk()->getContent());
        $this->assertSame('1', $create['is_active']);
        $this->assertSame('0', $other['is_active']);
        $this->put($this->action(true), ['title' => 'Private draft', 'sort_order' => -1, 'items' => [['title' => 'Private item']]])->assertSessionHasErrors();
        $this->assertSame($other, $this->fields($this->get(route('admin.prices.edit', $this->otherPrice))->assertOk()->getContent()));
        $this->put($this->action(true), ['title' => 'Private draft', 'sort_order' => -1])->assertSessionHasErrors();
        $this->assertSame($create, $this->fields($this->get(route('admin.prices.create'))->assertOk()->getContent()));
        $this->post($this->action(false), ['title' => 'Create draft', 'sort_order' => -1])->assertSessionHasErrors();
        $fields = $this->fields($this->get(route('admin.prices.edit', $this->price))->assertOk()->getContent());
        $this->assertSame('Existing price', $fields['title']);
        $this->assertSame('1', $fields['is_active']);
        $this->assertSame(2, count($fields['items']));
    }

    public function test_malformed_and_escaped_drafts_render_safely_in_both_forms(): void
    {
        $text = '\"><script id="injected">alert(1)</script>';
        foreach ([false, true] as $updating) {
            $before = $this->snapshot();
            $page = $updating ? route('admin.prices.edit', $this->price) : route('admin.prices.create');
            $this->from($page)->call($updating ? 'PUT' : 'POST', $this->action($updating), ['title' => $text, 'description' => ['unexpected'], 'sort_order' => ['unexpected'],
                'is_active' => ['unexpected'], 'items' => [7 => ['title' => $text, 'sort_order' => ['unexpected']], 14 => ['title' => ['unexpected']]]])->assertSessionHasErrors();
            $html = $this->get($page)->assertOk()->getContent();
            $fields = $this->fields($html);
            $this->assertSame($text, $fields['title']);
            $this->assertSame($text, $fields['items'][0]['title']);
            $this->assertSame('["unexpected"]', $fields['items'][1]['title']);
            $this->assertSame('["unexpected"]', $fields['description']);
            $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_readable_validation_messages_cover_required_fields_text_and_numeric_boundaries(): void
    {
        foreach ([false, true] as $updating) {
            foreach ([
                [['title' => ''], ['title' => 'Заполните поле «Название карточки».']],
                [['description' => str_repeat('я', 32768)], ['description' => 'Поле «Описание» слишком длинное. Сократите текст.']],
                [['sort_order' => 4294967296], ['sort_order' => 'Поле «Порядок отображения» не может быть больше 4294967295.']],
                [['sort_order' => -1], ['sort_order' => 'Поле «Порядок отображения» не может быть меньше 0.']],
                [['items' => [7 => ['title' => str_repeat('я', 256)]]], ['items.7.title' => 'Поле «Текст пункта» должно содержать не более 255 символов.']],
                [['items' => [7 => ['title' => 'Item', 'sort_order' => 4294967296]]], ['items.7.sort_order' => 'Поле «Порядок пункта» не может быть больше 4294967295.']],
            ] as [$payload, $messages]) {
                $before = $this->snapshot();
                $this->call($updating ? 'PUT' : 'POST', $this->action($updating), $payload + ['title' => 'Draft'])->assertSessionHasErrors($messages);
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_failed_child_insert_rolls_back_both_create_and_replace_operations(): void
    {
        DB::unprepared("CREATE TRIGGER reject_price_item BEFORE INSERT ON price_items WHEN NEW.title = 'FAIL' BEGIN SELECT RAISE(FAIL, 'test price failure'); END");
        $this->withoutExceptionHandling();
        foreach ([false, true] as $updating) {
            $before = $this->snapshot();
            try {
                $this->call($updating ? 'PUT' : 'POST', $this->action($updating), ['title' => 'Must roll back', 'items' => [['title' => 'First inserted'], ['title' => 'FAIL']]]);
                $this->fail('Child insertion must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test price failure', $exception->getMessage());
            }
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function action(bool $updating): string
    {
        return $updating ? route('admin.prices.update', $this->price) : route('admin.prices.store');
    }

    private function dom(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new \DOMXPath($document);
    }

    private function fields(string $html): array
    {
        $query = $this->dom($html);
        $pairs = [];
        foreach ($query->query('//form//input[@name] | //form//textarea[@name]') as $field) {
            $name = $field->getAttribute('name');
            if (in_array($name, ['_token', '_method'], true) || ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode($name).'='.rawurlencode($field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value'));
        }
        parse_str(implode('&', $pairs), $fields);
        return $fields;
    }

    private function snapshot(): array
    {
        return [DB::table('prices')->orderBy('id')->get()->toJson(), DB::table('price_items')->orderBy('id')->get()->toJson()];
    }
}
