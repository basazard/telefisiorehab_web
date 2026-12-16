<?php

use App\Enums\Role;
use App\Support\Help;
use App\Support\Revision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

require_once __DIR__.'/../../Helpers.php';

uses(TestCase::class, RefreshDatabase::class);

// PRD 11 E9: the pilot and staging ribbon, the help page /bantuan and the "Kirim masukan" link.

beforeEach(function () {
    $this->withoutVite();
    $this->revisionBackup = is_file(Revision::path()) ? file_get_contents(Revision::path()) : null;
    file_put_contents(Revision::path(), '1a2b3c4');
    config(['pilot.mode' => false, 'pilot.support_email' => 'bantuan@contoh.id', 'pilot.support_whatsapp' => '0812-3456-7890',
        'pilot.support_hours' => null]);
});

afterEach(function () {
    $this->revisionBackup === null ? @unlink(Revision::path()) : file_put_contents(Revision::path(), $this->revisionBackup);
});

// ---------------------------------------------------------------- the ribbon

it('shows the pilot ribbon on every kind of page in pilot mode', function () {
    config(['pilot.mode' => true]);
    $clinic = makeClinic();
    $patient = makeUser(Role::Patient, $clinic);
    makePatient($patient);

    foreach (['/', '/login', '/register', '/privasi', '/bantuan'] as $path) {
        $this->get($path)->assertOk()->assertSee('data-ribbon="pilot"', false)->assertSee('Uji coba (pilot)');
    }
    $this->actingAs($patient)->get(route('patient.profile.setup'))->assertSee('data-ribbon="pilot"', false);
    $this->actingAs(makeUser(Role::Therapist, $clinic))->get(route('therapist.dashboard'))
        ->assertOk()->assertSee('data-ribbon="pilot"', false)->assertSee(route('help'));
});

it('shows the red staging ribbon on staging, also in pilot mode', function () {
    config(['pilot.mode' => true]);
    app()->detectEnvironment(fn () => 'staging');

    $this->get('/login')->assertSee('data-ribbon="staging"', false)->assertSee('STAGING')
        ->assertDontSee('data-ribbon="pilot"', false);
});

it('shows no ribbon outside pilot mode and staging', function () {
    foreach (['testing', 'production'] as $env) {
        app()->detectEnvironment(fn () => $env);
        $this->get('/login')->assertDontSee('data-ribbon=', false);
    }
});

// ---------------------------------------------------------------- /bantuan

it('shows the help page without an account, with the emergency numbers first', function () {
    $html = $this->get('/bantuan')->assertOk()
        ->assertSee('Bukan untuk keadaan darurat: hubungi 112 atau 119.')
        ->assertSee('bantuan@contoh.id')
        ->assertSee('https://wa.me/6281234567890', false)
        ->assertSee(Help::DEFAULT_HOURS)
        ->assertSee('Jangan kirim keluhan atau data kesehatan', false)
        ->getContent();

    expect(strpos($html, '112 atau 119'))->toBeLessThan(strpos($html, 'bantuan@contoh.id'));
});

it('uses SUPPORT_HOURS and hides empty contacts', function () {
    config(['pilot.support_hours' => 'Setiap hari, 08.00–20.00 WIB', 'pilot.support_whatsapp' => null]);
    $this->get('/bantuan')->assertSee('Setiap hari, 08.00–20.00 WIB')->assertDontSee('wa.me');

    config(['pilot.support_email' => null]);
    $this->get('/bantuan')->assertOk()->assertSee('Kontak dukungan belum diatur')->assertDontSee('Kirim masukan');
});

it('normalises the WhatsApp number', function (?string $input, ?string $expected) {
    config(['pilot.support_whatsapp' => $input]);

    expect(Help::whatsapp())->toBe($expected);
})->with([
    ['0812-3456-7890', '6281234567890'],
    ['+62 812 3456 7890', '6281234567890'],
    ['6281234567890', '6281234567890'],
    ['123', null],
    [null, null],
]);

// ---------------------------------------------------------------- Kirim masukan

it('prefills feedback with the page path and revision only', function () {
    $user = makeUser(Role::Therapist, makeClinic(), ['name' => 'Ani Rahasia', 'email' => 'ani.rahasia@klinik.id']);
    $this->actingAs($user);
    $request = Request::create('/invitation/AbCdEfGhIjKlMnOpQrStUvWxYz012345?email=ani.rahasia%40klinik.id&nama=Ani');

    $url = Help::feedbackUrl($request);
    $body = rawurldecode(explode('&body=', $url)[1]);

    expect($url)->toStartWith('mailto:bantuan@contoh.id?subject=')
        ->and($body)->toBe("Halaman: /invitation/[token]\nVersi: v1a2b3c4\n\nMasukan:\n");
    foreach (['Ani', 'Rahasia', 'ani.rahasia', 'klinik.id', 'AbCdEfGhIj', (string) $user->id.'\n'] as $secret) {
        expect(str_contains(rawurldecode($url), $secret))->toBeFalse("feedback link contains '$secret'");
    }
});

it('hides the feedback link without SUPPORT_EMAIL', function () {
    config(['pilot.mode' => true, 'pilot.support_email' => null]);

    expect(Help::feedbackUrl())->toBeNull();
    $this->get('/login')->assertSee('data-ribbon="pilot"', false)->assertDontSee('Kirim masukan');
});

it('checks /bantuan in smoke.sh', function () {
    expect(file_get_contents(base_path('scripts/smoke.sh')))->toContain('/syarat /bantuan /up');
});
