<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\User;
use App\Services\NewsImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NewsFormTest extends TestCase
{
    private News $news;
    private News $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $this->news = News::create($this->base() + ['image' => 'images/news/old.jpg']);
        $this->other = News::create(['title' => 'Other news', 'date' => '2026-11-30', 'link' => 'https://example.test/other']);
        Storage::disk('public')->put($this->news->image, 'old JPG');
        Storage::disk('public')->put('images/news/old.webp', 'old WEBP');
    }

    public function test_invalid_text_types_and_database_length_overflow_are_rejected_before_uploads(): void
    {
        $this->partialMock(NewsImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach ([null, '', ['unexpected'], 123, str_repeat('я', 256)] as $title) {
                $this->assertRejected($updating, ['title' => $title], 'title');
            }
            foreach ([null, '', ['unexpected'], 123, $this->url(91)] as $link) {
                $this->assertRejected($updating, ['link' => $link], 'link');
            }
        }
    }

    public function test_only_complete_http_and_https_links_are_accepted(): void
    {
        $this->partialMock(NewsImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach ($this->badLinks() as $link) {
                $this->assertRejected($updating, ['link' => $link], 'link');
            }
        }
    }

    public function test_invalid_dates_formats_and_mysql_range_are_rejected_without_side_effects(): void
    {
        $this->partialMock(NewsImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach ([null, '', ['unexpected'], 20261201, 'not a date', '2026-02-29', '2026-13-01', '2026-2-1', '2026-01-01 12:00:00', '0000-01-01', '0999-12-31', '10000-01-01'] as $date) {
                $this->assertRejected($updating, ['date' => $date], 'date');
            }
        }
    }

    public function test_valid_title_link_and_date_boundaries_save_on_create_and_update(): void
    {
        foreach (['1000-01-01', '2024-02-29', '9999-12-31'] as $date) {
            foreach ([$this->url(90), 'https://example.test/'.str_repeat('я', 69)] as $link) {
                $payload = ['date' => $date, 'title' => str_repeat('я', 255), 'link' => $link];
                $this->post($this->action(false), $payload + ['image' => UploadedFile::fake()->image('photo.jpg')])->assertRedirect()->assertSessionHasNoErrors();
                $this->put($this->action(true), $payload)->assertRedirect()->assertSessionHasNoErrors();
                foreach ([$this->news->fresh(), News::latest('id')->firstOrFail()] as $record) {
                    $this->assertSame($payload['title'], $record->title);
                    $this->assertSame($date, $record->date);
                    $this->assertSame($link, $record->link);
                }
            }
        }
        foreach (['https://vk.com/a5chess?w=wall-1_2&from=main', 'http://example.test/news', 'https://t.me/a5chess/1'] as $link) {
            $this->put($this->action(true), ['link' => $link] + $this->base())->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($link, $this->news->fresh()->linkUrl());
        }
    }

    public function test_both_forms_restore_the_draft_and_round_trip_after_correction(): void
    {
        foreach ([false, true] as $updating) {
            $before = $this->snapshot();
            $payload = ['date' => '2026-03-04', 'title' => 'Draft news', 'link' => $this->url(91),
                '_admin_form_scope' => 'admin.news.update:'.$this->other->id];
            $this->from($this->page($updating))->call($updating ? 'PUT' : 'POST', $this->action($updating), $payload + ['image' => UploadedFile::fake()->image('new.jpg')])
                ->assertRedirect($this->page($updating))->assertSessionHasErrors(['link' => 'Поле «Ссылка» должно содержать не более 90 символов.']);
            $html = $this->get($this->page($updating))->assertOk()->getContent();
            $fields = $this->fields($html);
            $this->assertSame('Draft news', $fields['title']);
            $this->assertSame('2026-03-04', $fields['date']);
            $this->assertSame($payload['link'], $fields['link']);
            $this->assertSame($before, $this->snapshot());
            $fields['link'] = 'https://vk.com/a5chess';
            if (!$updating) {
                $fields['image'] = UploadedFile::fake()->image('reselected.jpg');
            }
            $this->call($updating ? 'PUT' : 'POST', $this->action($updating), $fields)->assertRedirect()->assertSessionHasNoErrors();
            $record = $updating ? $this->news->fresh() : News::latest('id')->firstOrFail();
            $this->assertSame('Draft news', $record->title);
            $this->assertSame($fields['link'], $record->link);
            if ($updating) {
                $this->assertSame($before['files'], $this->snapshot()['files']);
            }
        }
    }

    public function test_cleared_values_stay_empty_and_drafts_do_not_leak_into_other_records_or_create_form(): void
    {
        $other = $this->fields($this->get(route('admin.news.edit', $this->other))->assertOk()->getContent());
        $create = $this->fields($this->get($this->page(false))->assertOk()->getContent());
        $this->put($this->action(true), ['title' => '', 'date' => '', 'link' => ''])->assertSessionHasErrors();
        $fields = $this->fields($this->get($this->page(true))->assertOk()->getContent());
        $this->assertSame('', $fields['title']);
        $this->assertSame('', $fields['date']);
        $this->assertSame('', $fields['link']);
        $this->put($this->action(true), ['title' => 'Private draft', 'date' => '', 'link' => ''])->assertSessionHasErrors();
        $this->assertSame($other, $this->fields($this->get(route('admin.news.edit', $this->other))->assertOk()->getContent()));
        $this->put($this->action(true), ['title' => 'Private draft', 'date' => '', 'link' => ''])->assertSessionHasErrors();
        $this->assertSame($create, $this->fields($this->get($this->page(false))->assertOk()->getContent()));
        $this->post($this->action(false), ['title' => 'Create draft'])->assertSessionHasErrors();
        $this->assertSame('News', $this->fields($this->get($this->page(true))->assertOk()->getContent())['title']);
    }

    public function test_malformed_and_escaped_drafts_render_safely_and_cannot_replace_the_image_preview(): void
    {
        $text = '"><script id="injected">alert(1)</script>';
        foreach ([false, true] as $updating) {
            $before = $this->snapshot();
            $this->from($this->page($updating))->call($updating ? 'PUT' : 'POST', $this->action($updating), [
                'title' => $text, 'date' => ['unexpected'], 'link' => ['unexpected'], 'image' => 'https://untrusted.invalid/preview.jpg',
            ])->assertSessionHasErrors();
            $html = $this->get($this->page($updating))->assertOk()->getContent();
            $fields = $this->fields($html);
            $this->assertSame($text, $fields['title']);
            $this->assertSame('["unexpected"]', $fields['date']);
            $this->assertSame('["unexpected"]', $fields['link']);
            $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
            $this->assertSame(0, $this->dom($html)->query('//input[@type="file" and @value]')->length);
            $this->assertStringNotContainsString('untrusted.invalid', $html);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_old_invalid_links_are_not_clickable_on_the_home_page_or_admin_preview(): void
    {
        foreach ($this->badLinks() as $link) {
            $this->news->update(['link' => $link]);
            $before = $this->snapshot();
            $html = $this->get(route('index'))->assertOk()->getContent();
            $query = $this->dom($html);
            $card = '//a[h3[text()="News"]]';
            $this->assertSame(1, $query->query($card)->length);
            $this->assertSame(0, $query->query($card.'[@href]')->length);
            $this->assertSame(1, $query->query($card.'//img')->length);
            $this->assertSame(1, $query->query('//a[@href="https://example.test/other"]')->length);
            $admin = $this->dom($this->get(route('admin.news.show', $this->news))->assertOk()->getContent());
            $this->assertSame(0, $admin->query('//a[@href='. $this->xpathLiteral($link).']')->length);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_valid_links_render_with_exact_urls_and_expected_vk_class(): void
    {
        foreach (['https://vk.com/a5chess?w=wall-1_2&from=main', 'http://example.test/news'] as $link) {
            $this->news->update(['link' => $link]);
            $query = $this->dom($this->get(route('index'))->assertOk()->getContent());
            $card = '//a[h3[text()="News"]]';
            $this->assertSame($link, $query->evaluate('string('.$card.'/@href)'));
            $this->assertSame('_blank', $query->evaluate('string('.$card.'/@target)'));
            $this->assertSame('noopener noreferrer', $query->evaluate('string('.$card.'/@rel)'));
            if (str_starts_with($link, 'https://vk.com/')) {
                $this->assertStringContainsString('index-news__link--vk', $query->evaluate('string('.$card.'/@class)'));
            }
            $admin = $this->dom($this->get(route('admin.news.show', $this->news))->assertOk()->getContent());
            $this->assertSame(1, $admin->query('//a[@href='.$this->xpathLiteral($link).']')->length);
        }
    }

    public function test_errors_have_readable_field_names_and_specific_messages(): void
    {
        foreach ([
            [['title' => ''], ['title' => 'Заполните поле «Заголовок».']],
            [['title' => str_repeat('я', 256)], ['title' => 'Поле «Заголовок» должно содержать не более 255 символов.']],
            [['date' => '2026-02-29'], ['date' => 'Укажите корректную дату в формате ГГГГ-ММ-ДД.']],
            [['date' => '0999-12-31'], ['date' => 'Укажите дату от 01.01.1000 до 31.12.9999.']],
            [['link' => 'javascript:alert(1)'], ['link' => 'Укажите корректную ссылку, начинающуюся с http:// или https://.']],
        ] as [$payload, $messages]) {
            $this->from($this->page(true))->put($this->action(true), $payload + $this->base())->assertSessionHasErrors($messages);
        }
    }

    private function badLinks(): array
    {
        return ['javascript:alert(1)', 'data:text/html,test', 'ftp://example.test/news', 'mailto:test@example.test', '//example.test/news', '/news/1', 'example.test/news', 'https://', 'https://example.test/a b'];
    }

    private function url(int $length): string
    {
        $prefix = 'https://example.test/';
        return $prefix.str_repeat('a', $length - strlen($prefix));
    }

    private function base(): array
    {
        return ['title' => 'News', 'date' => '2026-12-01', 'link' => 'https://example.test/news'];
    }

    private function assertRejected(bool $updating, array $payload, string $field): void
    {
        $before = $this->snapshot();
        $this->json($updating ? 'PUT' : 'POST', $this->action($updating), $payload + $this->base() + ['image' => UploadedFile::fake()->image('new.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors($field)->assertSessionMissing('success');
        $this->assertSame($before, $this->snapshot());
    }

    private function action(bool $updating): string
    {
        return $updating ? route('admin.news.update', $this->news) : route('admin.news.store');
    }

    private function page(bool $updating): string
    {
        return $updating ? route('admin.news.edit', $this->news) : route('admin.news.create');
    }

    private function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new \DOMXPath($doc);
    }

    private function xpathLiteral(string $value): string
    {
        return "'".$value."'";
    }

    private function fields(string $html): array
    {
        $query = $this->dom($html);
        $fields = [];
        foreach ($query->query('//form//input[@name]') as $field) {
            $name = $field->getAttribute('name');
            if (!in_array($name, ['_token', '_method'], true) && $field->getAttribute('type') !== 'file') {
                $fields[$name] = $field->getAttribute('value');
            }
        }
        return $fields;
    }

    private function snapshot(): array
    {
        $files = [];
        foreach (Storage::disk('public')->allFiles() as $path) {
            $files[$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($files);
        return ['news' => DB::table('news')->orderBy('id')->get()->toJson(), 'files' => $files];
    }
}
