<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\ClubSliderImage;
use App\Models\User;
use App\Services\ClubCampImageStorage;
use App\Services\ClubLocationImageStorage;
use App\Services\ClubOnlineImageStorage;
use App\Services\ClubSliderImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClubContentValidationTest extends TestCase
{
    private Address $address;
    private Address $otherAddress;
    private ClubOnlineBlock $online;
    private ClubCampBlock $camp;
    private ClubSliderImage $slide;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        Storage::fake('public');
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $this->address = Address::create(['title' => 'Address', 'name' => 'Name', 'address' => 'Street', 'address_link' => 'https://example.test/map', 'image_1' => 'address-photo']);
        $this->otherAddress = Address::create(['title' => 'Other address']);
        $this->address->features()->create(['title' => 'Feature', 'description' => 'Feature description', 'sort_order' => 1]);
        $this->online = ClubOnlineBlock::create(['title' => 'Online', 'image' => 'online-photo']);
        $this->online->items()->create(['text' => 'Online item', 'sort_order' => 1]);
        $this->camp = ClubCampBlock::create(['title' => 'Camp', 'description' => 'Camp description', 'image_1' => 'camp-photo']);
        $this->camp->items()->create(['title' => 'Camp item', 'description' => 'Camp item description', 'sort_order' => 1]);
        $this->slide = ClubSliderImage::create(['filename' => 'slide-photo', 'sort' => 1]);
        Storage::disk('public')->put('images/location/address-photo.jpg', 'old JPG');
        Storage::disk('public')->put('images/location/address-photo.webp', 'old WEBP');
    }

    public function test_required_titles_reject_missing_empty_and_invalid_values_before_any_uploads(): void
    {
        $this->assertNoUploads();
        foreach (['address', 'online', 'camp'] as $form) {
            foreach ([[], ['title' => ''], ['title' => null], ['title' => ['unexpected']], ['title' => str_repeat('я', 256)]] as $payload) {
                $this->assertRejected($form, $payload, 'title');
            }
        }
    }

    public function test_map_link_rejects_more_than_255_characters_and_invalid_types_and_urls(): void
    {
        $this->assertNoUploads();
        foreach ([$this->url(256), ['unexpected'], 123, 'not a URL'] as $bad) {
            $this->assertRejected('address', ['title' => 'Changed', 'address_link' => $bad], 'address_link');
        }
    }

    public function test_text_fields_keep_their_character_limits_and_reject_arrays(): void
    {
        $this->assertNoUploads();
        foreach (['name' => 255, 'address' => 1000, 'image_1_alt' => 255, 'image_2_alt' => 255] as $field => $limit) {
            foreach ([['unexpected'], str_repeat('я', $limit + 1)] as $bad) {
                $this->assertRejected('address', ['title' => 'Changed', $field => $bad], $field);
            }
        }
        foreach ([['unexpected'], str_repeat('я', 256)] as $bad) {
            $this->assertRejected('online', ['title' => 'Changed', 'image_alt' => $bad], 'image_alt');
            $this->assertRejected('slide', ['alt' => $bad], 'alt');
        }
        foreach ([['unexpected'], str_repeat('я', 1001)] as $bad) {
            $item = $this->online->items()->sole();
            $this->assertRejected('online', ['title' => 'Changed', 'items' => [7 => ['id' => $item->id, 'text' => $bad]]], 'items.7.text');
        }
    }

    public function test_sorting_rejects_values_outside_the_actual_signed_and_unsigned_columns(): void
    {
        $this->assertNoUploads();
        foreach (['abc', [], -1, 1.5, 4294967296] as $bad) {
            $this->assertRejected('address', ['title' => 'Changed', 'sort_order' => $bad], 'sort_order');
            $feature = $this->address->features()->sole();
            $this->assertRejected('address', ['title' => 'Changed', 'features' => [['id' => $feature->id, 'title' => 'Changed', 'description' => 'Changed', 'sort_order' => $bad]]], 'features.0.sort_order');
            $item = $this->online->items()->sole();
            $this->assertRejected('online', ['title' => 'Changed', 'items' => [['id' => $item->id, 'text' => 'Changed', 'sort_order' => $bad]]], 'items.0.sort_order');
            $item = $this->camp->items()->sole();
            $this->assertRejected('camp', ['title' => 'Changed', 'items' => [['id' => $item->id, 'title' => 'Changed', 'description' => 'Changed', 'sort_order' => $bad]]], 'items.0.sort_order');
        }
        foreach (['abc', [], -1, 1.5, 2147483648] as $bad) {
            $this->assertRejected('slide', ['sort' => $bad], 'sort');
            $this->assertRejected('new-slide', ['sort' => $bad], 'sort');
        }
    }

    public function test_long_descriptions_are_limited_by_utf8_bytes_in_all_text_columns(): void
    {
        $this->assertNoUploads();
        foreach ([str_repeat('a', 65536), str_repeat('я', 32768)] as $bad) {
            $this->assertRejected('camp', ['title' => 'Changed', 'description' => $bad], 'description');
            $feature = $this->address->features()->sole();
            $this->assertRejected('address', ['title' => 'Changed', 'features' => [['id' => $feature->id, 'title' => 'Changed', 'description' => $bad]]], 'features.0.description');
            $item = $this->camp->items()->sole();
            $this->assertRejected('camp', ['title' => 'Changed', 'items' => [['id' => $item->id, 'title' => 'Changed', 'description' => $bad]]], 'items.0.description');
        }
    }

    public function test_valid_character_and_url_boundaries_and_empty_optional_fields_are_saved(): void
    {
        $title = str_repeat('я', 255);
        $this->patch(route('admin.club.address.update', $this->address), ['title' => $title, 'name' => $title, 'address_link' => $this->url(255), 'address' => str_repeat('я', 1000)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->url(255), $this->address->fresh()->address_link);
        $this->assertSame($title, $this->address->fresh()->title);
        $this->patch(route('admin.club.online-block.update'), ['title' => $title])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($title, $this->online->fresh()->title);
        $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Address', 'address_link' => '', 'name' => '', 'address' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->address->fresh()->address_link);
        $this->assertNull($this->address->fresh()->name);
        $this->patch(route('admin.club.camp-block.update'), ['title' => 'Camp', 'description' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->camp->fresh()->description);
    }

    public function test_text_columns_accept_full_byte_capacity_and_preserve_html(): void
    {
        foreach ([str_repeat('a', 65535), '<p>'.str_repeat('я', 32764).'</p>'] as $text) {
            $this->assertSame(65535, strlen($text));
            $feature = $this->address->features()->sole();
            $item = $this->camp->items()->sole();
            $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Address', 'features' => [['id' => $feature->id, 'title' => 'Feature', 'description' => $text]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($text, $feature->fresh()->description);
            $this->patch(route('admin.club.camp-block.update'), ['title' => 'Camp', 'description' => $text, 'items' => [['id' => $item->id, 'title' => 'Item', 'description' => $text]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($text, $this->camp->fresh()->description);
            $this->assertSame($text, $item->fresh()->description);
        }
    }

    public function test_sorting_accepts_zero_and_database_maximum_values(): void
    {
        foreach ([0, 4294967295] as $order) {
            $feature = $this->address->features()->sole();
            $onlineItem = $this->online->items()->sole();
            $campItem = $this->camp->items()->sole();
            $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Address', 'sort_order' => $order, 'features' => [['id' => $feature->id, 'title' => 'Feature', 'description' => 'Text', 'sort_order' => $order]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->patch(route('admin.club.online-block.update'), ['title' => 'Online', 'items' => [['id' => $onlineItem->id, 'text' => 'Text', 'sort_order' => $order]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->patch(route('admin.club.camp-block.update'), ['title' => 'Camp', 'items' => [['id' => $campItem->id, 'title' => 'Item', 'description' => 'Text', 'sort_order' => $order]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($order, $this->address->fresh()->sort_order);
            $this->assertSame($order, $feature->fresh()->sort_order);
            $this->assertSame($order, $onlineItem->fresh()->sort_order);
            $this->assertSame($order, $campItem->fresh()->sort_order);
        }
        foreach ([0, 2147483647] as $order) {
            $this->patch(route('admin.club.slider.update', $this->slide), ['sort' => $order])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($order, $this->slide->fresh()->sort);
        }
    }

    public function test_readable_title_and_link_errors_restore_only_the_submitted_form(): void
    {
        $before = $this->snapshot();
        $this->from(route('admin.club'))->patch(route('admin.club.address.update', $this->address), ['title' => ''])
            ->assertRedirect(route('admin.club'))->assertSessionHasErrors(['title' => 'Заполните поле «Заголовок адреса».']);
        $html = $this->get(route('admin.club'))->assertOk()->getContent();
        $this->assertSame('', $this->input($html, route('admin.club.address.update', $this->address), 'title'));
        $this->assertSame('Other address', $this->input($html, route('admin.club.address.update', $this->otherAddress), 'title'));
        $this->from(route('admin.club'))->patch(route('admin.club.address.update', $this->address), ['title' => 'Draft address', 'address_link' => $this->url(256)])
            ->assertRedirect(route('admin.club'))->assertSessionHasErrors(['address_link' => 'Поле «Ссылка на карту» должно содержать не более 255 символов.']);
        $html = $this->get(route('admin.club'))->assertOk()->getContent();
        $this->assertSame($this->url(256), $this->input($html, route('admin.club.address.update', $this->address), 'address_link'));
        $response = $this->patchJson(route('admin.club.camp-block.update'), ['title' => 'Camp', 'description' => str_repeat('я', 32768)])->assertUnprocessable();
        $this->assertSame('Поле «Описание блока» слишком длинное. Сократите текст.', $response->json('errors')['description'][0]);
        $response = $this->patchJson(route('admin.club.slider.update', $this->slide), ['sort' => 2147483648])->assertUnprocessable();
        $this->assertSame('Поле «Сортировка слайда» не может быть больше 2147483647.', $response->json('errors')['sort'][0]);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_online_block_is_not_created_with_empty_title(): void
    {
        ClubOnlineBlock::query()->delete();
        $this->assertNoUploads();
        $this->assertRejected('online', ['title' => '', 'image' => UploadedFile::fake()->image('photo.jpg')], 'title');
        $this->assertSame(0, ClubOnlineBlock::count());
    }

    private function url(int $length): string
    {
        $prefix = 'https://example.test/';
        return $prefix.str_repeat('a', $length - strlen($prefix));
    }

    private function assertRejected(string $form, array $payload, string $key): void
    {
        $before = $this->snapshot();
        $imageFields = in_array($form, ['address', 'camp'], true) ? ['image_1', 'image_2'] : ['image'];
        foreach ($imageFields as $field) {
            $payload[$field] = UploadedFile::fake()->image('new.jpg');
        }
        [$method, $action] = match ($form) {
            'address' => ['PATCH', route('admin.club.address.update', $this->address)],
            'online' => ['PATCH', route('admin.club.online-block.update')],
            'camp' => ['PATCH', route('admin.club.camp-block.update')],
            'slide' => ['PATCH', route('admin.club.slider.update', $this->slide)],
            'new-slide' => ['POST', route('admin.club.slider.store')],
        };
        $this->json($method, $action, $payload)->assertUnprocessable()->assertJsonValidationErrors($key);
        $this->assertSame($before, $this->snapshot());
    }

    private function assertNoUploads(): void
    {
        foreach ([ClubLocationImageStorage::class, ClubOnlineImageStorage::class, ClubCampImageStorage::class, ClubSliderImageStorage::class] as $service) {
            $this->partialMock($service)->shouldNotReceive('store');
        }
    }

    private function input(string $html, string $action, string $name): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return (new \DOMXPath($document))->evaluate('string(//form[@action="'.$action.'"]//input[@name="'.$name.'"]/@value)');
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['club_slider_images', 'addresses', 'address_features', 'club_online_blocks', 'club_online_block_items', 'club_camp_blocks', 'club_camp_block_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (Storage::disk('public')->allFiles() as $path) {
            $snapshot['file:'.$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        return $snapshot;
    }
}
