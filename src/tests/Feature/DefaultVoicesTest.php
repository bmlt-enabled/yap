<?php

use App\Services\SettingsService;

test('each language defaults to a voice Twilio supports for it', function (string $language, string $voice) {
    expect((new SettingsService())->voice($language))->toBe($voice);
})->with([
    ['en_US', 'woman'],
    ['en_AU', 'Polly.Nicole'],
    ['es_US', 'Polly.Lupe'],
    ['pt_BR', 'Polly.Camila'],
    ['fr_CA', 'Polly.Chantal'],
    ['it_IT', 'woman'],
]);

test('no offered language defaults to the retired alice voice', function () {
    $settings = new SettingsService();

    foreach (array_keys($settings->availableLanguages()) as $language) {
        expect($settings->voice(str_replace('-', '_', $language)))->not->toBeEmpty()->not->toBe('alice');
    }
});

test('a language without a default voice uses the voice setting', function () {
    $settings = new SettingsService();
    expect($settings->voice('pig_latin'))->toBe('Polly.Kendra');

    $settings->set('voice', 'Polly.Joanna');
    expect($settings->voice('pig_latin'))->toBe('Polly.Joanna');
});

test('a configured language voice wins over the default', function () {
    session()->put('override_es_US_voice', 'Polly.Penelope');

    expect((new SettingsService())->voice('es_US'))->toBe('Polly.Penelope');
});
