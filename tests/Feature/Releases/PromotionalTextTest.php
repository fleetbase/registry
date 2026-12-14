<?php

use App\Models\Extension;
use App\Models\Token;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    [$this->account, $this->organization, $this->extension] = publisher();
    actingAsAccount($this->account, [Token::SCOPE_PUBLISH]);
    $this->path = '/v1/publisher/extensions/'.$this->extension->slug;
});

it('stores a listing overview sent through the API without script', function () {
    $this->patchJson($this->path, ['promotional_text' => '<p>Fast <strong>routes</strong></p><img src=x onerror="alert(1)"><script>alert(2)</script>'])
        ->assertOk();

    expect($this->extension->fresh()->promotional_text)->toBe('<p>Fast <strong>routes</strong></p>');
    $this->getJson($this->path)->assertJsonPath('promotional_text', '<p>Fast <strong>routes</strong></p>');
});

it('stores the overview from extension.json without script', function () {
    $this->putJson($this->path.'/listing-manifest', ['promotional_text' => '<p onmouseover="alert(1)">Hi <a href="javascript:alert(1)">there</a></p>'])
        ->assertOk();

    expect($this->extension->fresh()->promotional_text)->toBe('<p>Hi <a>there</a></p>');
});

it('sanitises however the overview is written', function () {
    $extension = Extension::factory()->create(['promotional_text' => '<p>ok</p><iframe src="https://evil.test"></iframe>']);
    expect($extension->fresh()->promotional_text)->toBe('<p>ok</p>');

    $extension->forceFill(['promotional_text' => 'Plain & simple'])->save();
    expect($extension->fresh()->promotional_text)->toBe('Plain & simple');
});

it('cleans overviews saved before sanitising existed', function () {
    DB::table('extensions')->where('uuid', $this->extension->uuid)->update(['promotional_text' => '<p>Old</p><script>alert(1)</script>']);
    $clean = Extension::factory()->create(['promotional_text' => '<p>Already <em>clean</em></p>']);
    DB::table('extensions')->where('uuid', $clean->uuid)->update(['updated_at' => '2026-01-01 00:00:00']);

    $migration = require database_path('migrations/2026_12_11_001201_sanitize_extension_promotional_text.php');
    $migration->up();

    expect(DB::table('extensions')->where('uuid', $this->extension->uuid)->value('promotional_text'))->toBe('<p>Old</p>')
        ->and(DB::table('extensions')->where('uuid', $clean->uuid)->value('promotional_text'))->toBe('<p>Already <em>clean</em></p>')
        ->and((string) DB::table('extensions')->where('uuid', $clean->uuid)->value('updated_at'))->toBe('2026-01-01 00:00:00');
});
