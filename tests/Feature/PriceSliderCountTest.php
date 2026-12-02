<?php

namespace Tests\Feature;

use App\Models\Price;
use Tests\TestCase;

class PriceSliderCountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->withoutVite();
    }

    public function test_both_pages_count_active_prices_and_the_trial_lesson_without_javascript(): void
    {
        foreach ([0, 2, 7] as $count) {
            Price::query()->delete();
            Price::create(['title' => 'Hidden price', 'is_active' => false]);
            for ($i = 0; $i < $count; $i++) {
                Price::create(['title' => 'Price '.$i, 'is_active' => true]);
            }
            foreach (['index', 'school'] as $page) {
                $html = $this->get(route($page))->assertOk()->assertDontSee('Hidden price')->getContent();
                $document = new \DOMDocument();
                $previous = libxml_use_internal_errors(true);
                try {
                    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
                $query = new \DOMXPath($document);
                $counter = '//div[contains(@class,"lessons-price__slide-number")]';
                $this->assertSame('1', $query->evaluate('string('.$counter.'/span[@class="slider-number__wrapper"])'));
                $this->assertSame((string) ($count + 1), $query->evaluate('string('.$counter.'/span[@class="slider-number__total"])'));
                $this->assertSame($count + 1, $query->query('//ul[@class="lessons-price__list"]/li')->length);
            }
        }
    }
}
