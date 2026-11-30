<?php

declare(strict_types=1);

use Componenta\Policy\Context\Context;

it('preserves append behavior at integer key boundaries in reference-containing arrays', function (int $key, bool $delete, ?int $next): void {
    $value = 'original';
    $payload = [$key => 'sentinel', 'ref' => &$value];
    if ($delete) {
        unset($payload[$key]);
    }
    $context = new Context(['payload' => $payload]);
    $expectedKeys = array_keys($payload);
    $value = 'caller changed';

    foreach ([
        $context->getAttribute('payload'),
        $context->toArray()['payload'],
        $context->withAttribute('other', true)->getAttribute('payload'),
        $context->withoutAttribute('absent')->getAttribute('payload'),
    ] as $read) {
        expect(array_keys($read))->toBe($expectedKeys)
            ->and($read['ref'])->toBe('original');
        if ($next === null) {
            expect(static function () use ($read): void { $read[] = 'next'; })->toThrow(Error::class);
        } else {
            $read[] = 'next';
            expect(array_key_last($read))->toBe($next)
                ->and($read[$next])->toBe('next');
        }
        $read['ref'] = 'export changed';
    }

    expect($context->getAttribute('payload')['ref'])->toBe('original')
        ->and($value)->toBe('caller changed');
})->with([
    'negative index' => [-2, false, -1],
    'deleted negative index' => [-2, true, -1],
    'minimum integer' => [PHP_INT_MIN, false, PHP_INT_MIN + 1],
    'one below maximum' => [PHP_INT_MAX - 1, false, PHP_INT_MAX],
    'maximum occupied' => [PHP_INT_MAX, false, null],
    'maximum removed' => [PHP_INT_MAX, true, PHP_INT_MAX],
]);
