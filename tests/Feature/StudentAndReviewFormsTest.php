<?php

namespace Tests\Feature;

use App\Models\Review;
use App\Models\Student;
use App\Models\User;
use App\Services\FshrRatingFeed;
use App\Services\ReviewFileStorage;
use App\Services\StudentImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentAndReviewFormsTest extends TestCase
{
    private Student $student;
    private Student $otherStudent;
    private Review $review;
    private Review $otherReview;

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
        $this->student = Student::create(['name' => 'Student', 'email' => 'old@example.test', 'telephone' => '+79000000000', 'parent' => 'Parent',
            'birth_date' => '2010-01-02', 'fshr_id' => 123, 'photo' => 'images/students/old.jpg',
            'rating_classic' => 1500, 'rating_classic_change' => -50, 'rating_classic_change_class' => 'down']);
        $this->otherStudent = Student::create(['name' => 'Other student']);
        $this->review = Review::create(['name' => 'Review', 'description' => 'Description', 'poster' => 'video/old.jpg', 'video' => 'video/old.mp4']);
        $this->otherReview = Review::create(['name' => 'Other review', 'description' => 'Other description']);
        foreach (['images/students/old.jpg', 'images/students/old.webp', 'video/old.jpg', 'video/old.mp4'] as $path) {
            Storage::disk('public')->put($path, 'old file');
        }
        Cache::forever('ratingClassic', 'cached classic');
        Cache::forever('ratingRapid', 'cached rapid');
    }

    public function test_student_text_limits_and_contact_validation_reject_bad_values_before_uploads_and_cache_changes(): void
    {
        $this->partialMock(StudentImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach (['name' => 45, 'parent' => 45, 'email' => 45, 'telephone' => 20, 'description' => 255] as $field => $limit) {
                foreach ([['unexpected'], str_repeat('я', $limit + 1)] as $bad) {
                    $this->assertRejected('students', $updating, [$field => $bad], $field);
                }
            }
            foreach ([null, ''] as $bad) {
                $this->assertRejected('students', $updating, ['name' => $bad], 'name');
            }
            foreach (['not-email', 'one@@example.test'] as $bad) {
                $this->assertRejected('students', $updating, ['email' => $bad], 'email');
            }
            foreach (['phone', '+---', '++79000000000', '123<script>'] as $bad) {
                $this->assertRejected('students', $updating, ['telephone' => $bad], 'telephone');
            }
        }
    }

    public function test_student_ratings_deltas_and_direction_values_respect_their_types_and_ranges(): void
    {
        $this->partialMock(StudentImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach (['classic', 'rapid', 'blitz'] as $type) {
                foreach ([-1, 2147483648, 1.5, 'abc', ['unexpected']] as $bad) {
                    $this->assertRejected('students', $updating, ['rating_'.$type => $bad], 'rating_'.$type);
                }
                foreach ([-2147483649, 2147483648, 1.5, 'abc', ['unexpected']] as $bad) {
                    $this->assertRejected('students', $updating, ['rating_'.$type.'_change' => $bad], 'rating_'.$type.'_change');
                }
                foreach (['invalid', 123, ['unexpected']] as $bad) {
                    $this->assertRejected('students', $updating, ['rating_'.$type.'_change_class' => $bad], 'rating_'.$type.'_change_class');
                }
            }
        }
    }

    public function test_invalid_fshr_ids_and_dates_do_not_modify_the_student_or_files(): void
    {
        $this->partialMock(StudentImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach ([-1, 2147483648, '99999999999999999999', '1e3', '1.5', 'abc', ['unexpected']] as $bad) {
                $this->assertRejected('students', $updating, ['fshr_id' => $bad], 'fshr_id');
            }
            foreach (['2026-02-29', '2010-13-01', '2010-1-2', '2010-01-02 12:00:00', '0999-12-31', '0000-01-01', '10000-01-01', ['unexpected']] as $bad) {
                $this->assertRejected('students', $updating, ['birth_date' => $bad], 'birth_date');
            }
        }
    }

    public function test_student_boundaries_signed_deltas_and_leading_zero_ids_save_without_truncation(): void
    {
        foreach ([0, 2147483647] as $rating) {
            foreach ([-2147483648, 2147483647] as $delta) {
                $payload = ['name' => str_repeat('я', 45), 'parent' => str_repeat('я', 45), 'email' => str_repeat('a', 32).'@example.test',
                    'telephone' => '+'.str_repeat('1', 19), 'description' => str_repeat('я', 255), 'birth_date' => '2024-02-29', 'fshr_id' => '00000456'];
                foreach (['classic', 'rapid', 'blitz'] as $type) {
                    $payload['rating_'.$type] = (string) $rating;
                    $payload['rating_'.$type.'_change'] = (string) $delta;
                    $payload['rating_'.$type.'_change_class'] = $delta < 0 ? 'down' : 'up';
                }
                $this->post($this->action('students', false), $payload)->assertRedirect()->assertSessionHasNoErrors();
                $this->put($this->action('students', true), $payload)->assertRedirect()->assertSessionHasNoErrors();
                foreach ([$this->student->fresh(), Student::latest('id')->firstOrFail()] as $record) {
                    foreach (['name', 'parent', 'email', 'telephone', 'description', 'birth_date'] as $field) {
                        $this->assertSame($payload[$field], $record->{$field});
                    }
                    $this->assertSame('456', FshrRatingFeed::normalizeId((string) $record->fshr_id));
                    foreach (['classic', 'rapid', 'blitz'] as $type) {
                        $this->assertSame($rating, (int) $record->{'rating_'.$type});
                        $this->assertSame($delta, (int) $record->{'rating_'.$type.'_change'});
                        $this->assertSame($payload['rating_'.$type.'_change_class'], $record->{'rating_'.$type.'_change_class'});
                    }
                }
            }
        }
        foreach (['1000-01-01', '9999-12-31'] as $date) {
            $this->put($this->action('students', true), ['name' => 'Student', 'birth_date' => $date, 'fshr_id' => 2147483647])->assertRedirect()->assertSessionHasNoErrors();
        }
        foreach (['+7 (900) 123-45-67', '8 900 123 45 67', '123.456', '0'] as $phone) {
            $this->put($this->action('students', true), ['name' => 'Student', 'telephone' => $phone, 'fshr_id' => '0000'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($phone, $this->student->fresh()->telephone);
            $this->assertEquals(0, $this->student->fresh()->fshr_id);
        }
        $this->assertFalse(Cache::has('ratingClassic'));
        $this->assertFalse(Cache::has('ratingRapid'));
    }

    public function test_optional_student_fields_can_be_cleared_while_omitted_fields_and_creation_defaults_are_preserved(): void
    {
        $this->put($this->action('students', true), ['name' => 'Renamed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(1500, $this->student->fresh()->rating_classic);
        $this->assertSame('old@example.test', $this->student->fresh()->email);
        $this->post($this->action('students', false), ['name' => 'Only name'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(0, Student::latest('id')->firstOrFail()->rating_classic);
        $fields = ['parent', 'email', 'telephone', 'description', 'birth_date', 'fshr_id'];
        foreach (['classic', 'rapid', 'blitz'] as $type) {
            array_push($fields, 'rating_'.$type, 'rating_'.$type.'_change', 'rating_'.$type.'_change_class');
        }
        foreach (['', null] as $empty) {
            $this->put($this->action('students', true), ['name' => 'Student'] + array_fill_keys($fields, $empty))->assertRedirect()->assertSessionHasNoErrors();
            foreach ($fields as $field) {
                $this->assertNull($this->student->fresh()->{$field});
            }
        }
    }

    public function test_review_text_is_validated_before_any_file_upload_and_accepts_exact_boundaries(): void
    {
        $this->partialMock(ReviewFileStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach ([['unexpected'], str_repeat('я', 256)] as $bad) {
                $this->assertRejected('reviews', $updating, ['name' => $bad], 'name');
                $this->assertRejected('reviews', $updating, ['description' => $bad], 'description');
            }
            foreach ([null, ''] as $bad) {
                $this->assertRejected('reviews', $updating, ['description' => $bad], 'description');
            }
        }
        $text = str_repeat('я', 255);
        $this->put($this->action('reviews', true), ['name' => $text, 'description' => $text])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($text, $this->review->fresh()->name);
        $this->assertSame($text, $this->review->fresh()->description);
        $this->put($this->action('reviews', true), ['name' => '', 'description' => 'Required'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->review->fresh()->name);
    }

    public function test_all_four_forms_restore_drafts_and_selects_then_round_trip_after_correction(): void
    {
        foreach (['students', 'reviews'] as $section) {
            foreach ([false, true] as $updating) {
                $before = $this->snapshot();
                $payload = $section === 'students'
                    ? ['name' => str_repeat('я', 46), 'parent' => 'Draft parent', 'email' => 'draft@example.test', 'telephone' => '+7 (900) 123-45-67',
                        'description' => 'Draft notes', 'birth_date' => '2012-03-04', 'fshr_id' => '00000456', 'rating_classic' => '1234', 'rating_rapid' => '1500', 'rating_blitz' => '0',
                        'rating_classic_change' => '-12', 'rating_rapid_change' => '25', 'rating_blitz_change' => '',
                        'rating_classic_change_class' => 'down', 'rating_rapid_change_class' => 'up', 'rating_blitz_change_class' => '']
                    : ['name' => 'Draft review', 'description' => str_repeat('я', 256)];
                $other = $section === 'students' ? $this->otherStudent : $this->otherReview;
                $payload['_admin_form_scope'] = 'admin.'.$section.'.update:'.$other->id;
                $this->from($this->page($section, $updating))->call($updating ? 'PUT' : 'POST', $this->action($section, $updating), $payload + $this->uploads($section))->assertSessionHasErrors();
                $fields = $this->fields($this->get($this->page($section, $updating))->assertOk()->getContent());
                foreach ($payload as $field => $value) {
                    if ($field !== '_admin_form_scope') {
                        $this->assertSame($value, $fields[$field], $section.': '.$field);
                    }
                }
                $this->assertSame($before, $this->snapshot());
                $fields[$section === 'students' ? 'name' : 'description'] = 'Corrected';
                if (!$updating) {
                    $fields += $this->uploads($section);
                }
                $this->call($updating ? 'PUT' : 'POST', $this->action($section, $updating), $fields)->assertRedirect()->assertSessionHasNoErrors();
                if ($section === 'students') {
                    $record = $updating ? $this->student->fresh() : Student::latest('id')->firstOrFail();
                    $this->assertEquals(-12, $record->rating_classic_change);
                    $this->assertSame('down', $record->rating_classic_change_class);
                    $this->assertEquals(456, $record->fshr_id);
                    $this->assertNull($record->rating_blitz_change_class);
                } else {
                    $record = $updating ? $this->review->fresh() : Review::latest('id')->firstOrFail();
                    $this->assertSame('Draft review', $record->name);
                    $this->assertSame('Corrected', $record->description);
                }
                if ($updating) {
                    $this->assertSame($before['files'], $this->snapshot()['files']);
                }
            }
        }
    }

    public function test_drafts_do_not_leak_into_other_records_sections_or_create_forms(): void
    {
        foreach (['students', 'reviews'] as $section) {
            $other = $section === 'students' ? $this->otherStudent : $this->otherReview;
            $otherPage = route('admin.'.$section.'.edit', $other);
            $otherFields = $this->fields($this->get($otherPage)->assertOk()->getContent());
            $createFields = $this->fields($this->get($this->page($section, false))->assertOk()->getContent());
            foreach ([$otherPage => $otherFields, $this->page($section, false) => $createFields] as $page => $expected) {
                $this->put($this->action($section, true), ['name' => ['unexpected'], 'description' => 'Private draft'])->assertSessionHasErrors();
                $this->assertSame($expected, $this->fields($this->get($page)->assertOk()->getContent()));
            }
        }
        $before = $this->fields($this->get($this->page('students', true))->assertOk()->getContent());
        $this->put($this->action('reviews', true), ['name' => 'Other section draft', 'description' => ''])->assertSessionHasErrors();
        $this->assertSame($before, $this->fields($this->get($this->page('students', true))->assertOk()->getContent()));
    }

    public function test_cleared_values_malformed_arrays_and_html_are_rendered_safely_without_untrusted_previews(): void
    {
        $text = '"><script id="injected">1</script>';
        foreach (['students', 'reviews'] as $section) {
            foreach ([false, true] as $updating) {
                $before = $this->snapshot();
                $payload = ['name' => '', 'description' => $text];
                if ($section === 'students') {
                    $payload += ['parent' => ['unexpected'], 'email' => '', 'birth_date' => ['unexpected'], 'rating_classic_change_class' => ['unexpected'], 'photo' => 'https://untrusted.invalid/photo.jpg'];
                } else {
                    $payload += ['poster' => 'https://untrusted.invalid/poster.jpg', 'video' => 'https://untrusted.invalid/video.mp4'];
                }
                $this->from($this->page($section, $updating))->call($updating ? 'PUT' : 'POST', $this->action($section, $updating), $payload)->assertSessionHasErrors();
                $html = $this->get($this->page($section, $updating))->assertOk()->getContent();
                $fields = $this->fields($html);
                $this->assertSame('', $fields['name']);
                $this->assertSame($text, $fields['description']);
                if ($section === 'students') {
                    $this->assertSame('', $fields['email']);
                    $this->assertSame('["unexpected"]', $fields['parent']);
                }
                $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
                $this->assertSame(0, $this->dom($html)->query('//input[@type="file" and @value]')->length);
                $this->assertStringNotContainsString('untrusted.invalid', $html);
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_validation_errors_use_readable_messages(): void
    {
        foreach ([
            [['name' => str_repeat('я', 46)], ['name' => 'Поле «Имя ученика» должно содержать не более 45 символов.']],
            [['email' => 'invalid'], ['email' => 'Укажите корректный адрес электронной почты.']],
            [['fshr_id' => '1e3'], ['fshr_id' => 'ID ФШР должен состоять из цифр.']],
            [['rating_classic' => 2147483648], ['rating_classic' => 'Поле «Рейтинг: Классика» не может быть больше 2147483647.']],
        ] as [$payload, $messages]) {
            $this->put($this->action('students', true), $payload + ['name' => 'Student'])->assertSessionHasErrors($messages);
        }
        $this->put($this->action('reviews', true), ['description' => str_repeat('я', 256)])
            ->assertSessionHasErrors(['description' => 'Описание не должно быть длиннее 255 символов.']);
    }

    private function assertRejected(string $section, bool $updating, array $payload, string $field): void
    {
        $before = $this->snapshot();
        $payload += ['name' => 'Draft', 'description' => 'Draft description'];
        $this->json($updating ? 'PUT' : 'POST', $this->action($section, $updating), $payload + $this->uploads($section))
            ->assertUnprocessable()->assertJsonValidationErrors($field)->assertSessionMissing('success');
        $this->assertSame($before, $this->snapshot());
    }

    private function uploads(string $section): array
    {
        return $section === 'students' ? ['photo' => UploadedFile::fake()->image('photo.jpg')]
            : ['poster' => UploadedFile::fake()->image('poster.jpg'), 'video' => UploadedFile::fake()->createWithContent('video.mp4', pack('N', 24).'ftypisom'.pack('N', 512).'isommp42')];
    }

    private function action(string $section, bool $updating): string
    {
        return $updating ? route('admin.'.$section.'.update', $section === 'students' ? $this->student : $this->review) : route('admin.'.$section.'.store');
    }

    private function page(string $section, bool $updating): string
    {
        return $updating ? route('admin.'.$section.'.edit', $section === 'students' ? $this->student : $this->review) : route('admin.'.$section.'.create');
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

    private function fields(string $html): array
    {
        $query = $this->dom($html);
        $fields = [];
        foreach ($query->query('//form//input[@name] | //form//textarea[@name] | //form//select[@name]') as $field) {
            $name = $field->getAttribute('name');
            if (in_array($name, ['_token', '_method'], true) || $field->getAttribute('type') === 'file') {
                continue;
            }
            $fields[$name] = match ($field->nodeName) {
                'textarea' => $field->textContent,
                'select' => ($query->query('./option[@selected]', $field)->item(0) ?? $query->query('./option', $field)->item(0))->getAttribute('value'),
                default => $field->getAttribute('value'),
            };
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
        return ['students' => DB::table('students')->orderBy('id')->get()->toJson(), 'reviews' => DB::table('reviews')->orderBy('id')->get()->toJson(),
            'files' => $files, 'cache' => [Cache::get('ratingClassic'), Cache::get('ratingRapid')]];
    }
}
