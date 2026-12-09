<?php

use Inertia\Testing\AssertableInertia as Assert;

test('privacy policy page is publicly accessible without login and renders structured legal data', function () {
    $response = $this->get(route('legal.privacy'));

    $response->assertOk()
        ->assertHeader('Cache-Control', 'max-age=3600, public')
        ->assertInertia(fn (Assert $page) => $page
            ->component('legal/privacy-policy')
            ->where('document.title', 'Kebijakan Privasi')
            ->where('contact.email', config('legal.contact_email'))
            ->where('contact.organization', config('legal.organization'))
            ->where('canonicalUrl', route('legal.privacy'))
            ->has('document.sections', 10)
        );
});

test('terms of service page is publicly accessible without login and renders structured legal data', function () {
    $response = $this->get(route('legal.terms'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('legal/terms')
            ->where('document.title', 'Syarat & Ketentuan Layanan')
            ->where('contact.email', config('legal.contact_email'))
            ->where('canonicalUrl', route('legal.terms'))
            ->has('document.sections', 8)
        );
});

test('data deletion page is publicly accessible without login and includes steps and mailto subject', function () {
    $response = $this->get(route('legal.data-deletion'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('legal/data-deletion')
            ->where('document.title', 'Penghapusan Data Pengguna')
            ->where('document.mailto_subject', 'Permintaan Penghapusan Data')
            ->where('contact.email', config('legal.contact_email'))
            ->where('canonicalUrl', route('legal.data-deletion'))
            ->has('document.steps', 4)
        );
});
