<?php

use App\Support\Folio\TaxResolver;
use App\Support\Money;

it('parses money text into exact centavos, rounding half away from zero', function (mixed $in, int $cents) {
    expect(Money::cents($in))->toBe($cents);
})->with([
    ['1234.56', 123456], ['0.1', 10], [0.1 + 0.2, 30], ['-12.345', -1235], ['12.344', 1234], [5, 500], ['', 0], [null, 0], ['.5', 50], ['5000.00', 500000],
]);

it('writes centavos back as two-decimal text without a float', function () {
    expect(Money::decimal(-5))->toBe('-0.05')->and(Money::decimal(123456))->toBe('1234.56')->and(Money::decimal(0))->toBe('0.00');
});

it('refuses text that is not a number', function () {
    Money::cents('12,50');
})->throws(InvalidArgumentException::class);

it('splits VAT exactly for exclusive and inclusive amounts, and the parts always add up', function () {
    expect(TaxResolver::split(50000, Money::rateMicros('12'), false))->toBe(['net' => 50000, 'tax' => 6000, 'total' => 56000])
        ->and(TaxResolver::split(100000, Money::rateMicros('12.0000'), true))->toBe(['net' => 89286, 'tax' => 10714, 'total' => 100000])
        ->and(TaxResolver::split(1, Money::rateMicros(12), false))->toBe(['net' => 1, 'tax' => 0, 'total' => 1])
        ->and(TaxResolver::rateText(Money::rateMicros('12.5')))->toBe('12.5000');

    foreach ([1, 99, 101, 12345, 99999] as $amount) {
        $split = TaxResolver::split($amount, Money::rateMicros(12), true);
        expect($split['net'] + $split['tax'])->toBe($amount);
    }
});
