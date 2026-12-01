<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_both_request_forms_start_without_consent_and_include_a_hidden_honeypot(): void
    {
        $response = $this->get('/')->assertOk();
        $document = new \DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form[contains(concat(" ", normalize-space(@class), " "), " request-form--request ")]');
        $this->assertCount(2, $forms);

        foreach ($forms as $form) {
            $agreement = $xpath->query('.//input[@name="agreement"]', $form)->item(0);
            $this->assertNotNull($agreement);
            $this->assertSame('checkbox', $agreement->getAttribute('type'));
            $this->assertFalse($agreement->hasAttribute('checked'));
            $this->assertTrue($agreement->hasAttribute('required'));

            $honeypot = $xpath->query('.//input[@name="website"]', $form)->item(0);
            $this->assertNotNull($honeypot);
            $this->assertSame('text', $honeypot->getAttribute('type'));
            $this->assertSame('', $honeypot->getAttribute('value'));
            $this->assertSame('-1', $honeypot->getAttribute('tabindex'));
            $this->assertSame('off', $honeypot->getAttribute('autocomplete'));
            $this->assertFalse($honeypot->hasAttribute('disabled'));
            $this->assertCount(1, $xpath->query('ancestor::*[@aria-hidden="true" and contains(@class, "visually-hidden")]', $honeypot));
        }
    }
}
