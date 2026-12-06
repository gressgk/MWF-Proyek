<?php

use App\Support\ExactShippingInput;
use Illuminate\Http\Request;

test('B-02 unit: accepts valid integer and canonical decimal integer strings within bounds', function (mixed $raw, int $min, int $max, bool $allowZero, int $expected) {
    expect(ExactShippingInput::parseInt($raw, $min, $max, $allowZero))->toBe($expected);
})->with([
    'int 1' => [1, 1, 500000, false, 1],
    'int 31555' => [31555, 1, 2147483647, false, 31555],
    'canonical string 1000' => ['1000', 1, 500000, false, 1000],
    'max weight 500000' => ['500000', 1, 500000, false, 500000],
    'zero int allowed for offset' => [0, 0, 1000, true, 0],
    'zero string allowed for offset' => ['0', 0, 1000, true, 0],
    'max location id' => [2147483647, 1, 2147483647, false, 2147483647],
]);

test('B-02 unit: rejects booleans, floats, fractional strings, scientific notation, whitespace, formatting, arrays, objects, and overflow', function (mixed $raw, bool $allowZero) {
    expect(ExactShippingInput::parseInt($raw, 0, 500000, $allowZero))->toBeNull();
})->with([
    'bool true' => [true, false],
    'bool false' => [false, true],
    'null' => [null, true],
    'integer-looking float 1.0' => [1.0, false],
    'fractional float 1.9' => [1.9, false],
    'scientific float 1e3' => [1e3, false],
    'fractional string 1.9' => ['1.9', false],
    'fractional string 1000.00' => ['1000.00', false],
    'scientific string 1e3' => ['1e3', false],
    'scientific upper 1E3' => ['1E3', false],
    'leading whitespace' => [' 1000', false],
    'trailing whitespace' => ['1000 ', false],
    'leading plus' => ['+1000', false],
    'negative int' => [-1, true],
    'negative string' => ['-1', true],
    'leading zero string' => ['0100', false],
    'comma thousands' => ['1,000', false],
    'underscore separator' => ['1_000', false],
    'zero when disallowed' => [0, false],
    'zero string when disallowed' => ['0', false],
    'empty string' => ['', true],
    'array' => [[1000], false],
    'object' => [(object) ['v' => 1000], false],
    'overflow above max' => [500001, false],
    'overflow 64-bit string' => ['99999999999999999999', false],
]);

test('B-02 unit: extractRawRequestField preserves JSON scalar types before PHP or middleware coercion', function () {
    $jsonFloatReq = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"weight_grams": 1.9}');
    $rawFloat = ExactShippingInput::extractRawRequestField($jsonFloatReq, 'weight_grams');
    expect($rawFloat['present'])->toBeTrue();
    expect($rawFloat['value'])->toBe(1.9);
    expect(ExactShippingInput::parseWeightGrams($rawFloat['value']))->toBeNull();

    $jsonBoolReq = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"weight_grams": true}');
    $rawBool = ExactShippingInput::extractRawRequestField($jsonBoolReq, 'weight_grams');
    expect($rawBool['present'])->toBeTrue();
    expect($rawBool['value'])->toBeTrue();
    expect(ExactShippingInput::parseWeightGrams($rawBool['value']))->toBeNull();

    $jsonIntReq = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"weight_grams": 1000}');
    $rawInt = ExactShippingInput::extractRawRequestField($jsonIntReq, 'weight_grams');
    expect($rawInt['present'])->toBeTrue();
    expect(ExactShippingInput::parseWeightGrams($rawInt['value']))->toBe(1000);

    $formReq = Request::create('/test', 'POST', ['weight_grams' => '1500']);
    $rawForm = ExactShippingInput::extractRawRequestField($formReq, 'weight_grams');
    expect($rawForm['present'])->toBeTrue();
    expect(ExactShippingInput::parseWeightGrams($rawForm['value']))->toBe(1500);

    // Literal 1.0 preserved as float and rejected
    $jsonLiteralOneZero = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"weight_grams": 1.0}');
    $rawOneZero = ExactShippingInput::extractJsonOrFormPostField($jsonLiteralOneZero, 'weight_grams');
    expect($rawOneZero['present'])->toBeTrue();
    expect($rawOneZero['malformed'])->toBeFalse();
    expect(is_float($rawOneZero['value']))->toBeTrue();
    expect(ExactShippingInput::parseWeightGrams($rawOneZero['value']))->toBeNull();

    // Invalid JSON array root or malformed JSON never falls back to query/post bags
    $jsonArrayWithQuery = Request::create('/test?weight_grams=1000', 'POST', ['weight_grams' => '1000'], [], [], ['CONTENT_TYPE' => 'application/json'], '[1000]');
    $rawArray = ExactShippingInput::extractJsonOrFormPostField($jsonArrayWithQuery, 'weight_grams');
    expect($rawArray['conflict'])->toBeTrue();

    $jsonMalformed = Request::create('/test', 'POST', ['weight_grams' => '1000'], [], [], ['CONTENT_TYPE' => 'application/json'], '{bad json');
    $rawMalformed = ExactShippingInput::extractJsonOrFormPostField($jsonMalformed, 'weight_grams');
    expect($rawMalformed['malformed'])->toBeTrue();

    // Form POST rejects conflicting query parameter instead of letting query overwrite body
    $formWithQueryConflict = Request::create('/test?berat_gram=1000', 'POST', ['berat_gram' => '1000']);
    $rawConflict = ExactShippingInput::extractFormField($formWithQueryConflict, 'berat_gram');
    expect($rawConflict['conflict'])->toBeTrue();
});
