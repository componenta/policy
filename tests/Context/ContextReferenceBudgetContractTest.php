<?php

declare(strict_types=1);

use Componenta\Policy\Context\Context;
use Componenta\Policy\Exception\ContextCapacityException;

it('counts one shared reference cell once at the exact copy limit while isolating each export', function (): void {
    // Two reference slots and 99,998 payload entries consume exactly the copy budget.
    $payload = array_fill(0, 99_998, 'original');
    $context = new Context(['data' => ['left' => &$payload, 'right' => &$payload]]);
    $payload[0] = 'caller changed';
    $first = $context->getAttribute('data');
    $second = $context->toArray()['data'];
    $first['left'][0] = 'export changed';

    expect(count($first['left']))->toBe(99_998)
        ->and($first['right'][0] ?? null)->toBe('export changed')
        ->and($second['left'][0] ?? null)->toBe('original')
        ->and($second['right'][0] ?? null)->toBe('original')
        ->and($context->getAttribute('data')['left'][0] ?? null)->toBe('original')
        ->and($payload[0])->toBe('caller changed');

    $second['right'][1] = 'second export changed';
    expect($second['left'][1] ?? null)->toBe('second export changed')
        ->and($first['left'][1] ?? null)->toBe('original')
        ->and($context->getAttribute('data')['right'][1] ?? null)->toBe('original');
});

it('counts a shared nested reference once across attributes and isolates each export', function (): void {
    $payload = array_fill(0, 99_998, 'original');
    $context = new Context(['left' => ['slot' => &$payload], 'right' => ['slot' => &$payload]]);
    $payload[0] = 'caller changed';

    $export = $context->toArray();
    $export['left']['slot'][0] = 'export changed';

    expect($export['right']['slot'][0])->toBe('export changed')
        ->and($context->toArray()['right']['slot'][0])->toBe('original')
        ->and($context->getAttribute('left')['slot'][0])->toBe('original')
        ->and($payload[0])->toBe('caller changed');
});

it('rejects shared reference payloads above the copy limit and charges independent array occurrences separately', function (): void {
    $payload = array_fill(0, 99_999, 1);
    expect(fn () => new Context(['data' => ['left' => &$payload, 'right' => &$payload]]))
        ->toThrow(ContextCapacityException::class);

    $flag = false;
    $left = array_fill(0, 50_000, 1);
    $right = $left;
    expect(fn () => new Context(['data' => ['flag' => &$flag, 'left' => $left, 'right' => $right]]))
        ->toThrow(ContextCapacityException::class);
    $right = array_fill(0, 49_997, 1);
    $context = new Context(['data' => ['flag' => &$flag, 'left' => $left, 'right' => $right]]);
    $flag = true;
    $export = $context->getAttribute('data');
    expect($export['flag'])->toBeFalse()
        ->and(count($export['left']))->toBe(50_000)
        ->and(count($export['right']))->toBe(49_997);
});

it('reclaims the budget of replaced or removed attributes without modifying existing contexts', function (): void {
    $payload = array_fill(0, 99_998, 'original');
    $base = new Context(['data' => ['left' => &$payload, 'right' => &$payload]]);
    $fresh = ['replacement' => array_fill(0, 99_999, 'new')];
    // The old attribute consumes the copy budget; adding another referenced array fails.
    $additional = 'new';
    expect(fn () => $base->withAttribute('additional', ['value' => &$additional]))
        ->toThrow(ContextCapacityException::class);

    $replacement = $base->withAttributes(['data' => $fresh['replacement']]);
    $removed = $base->withoutAttribute('data')->withAttributes($fresh);
    expect($replacement->getAttribute('data'))->toBe($fresh['replacement'])
        ->and($removed->hasAttribute('data'))->toBeFalse()
        ->and($removed->getAttribute('replacement'))->toBe($fresh['replacement'])
        ->and($base->hasAttribute('additional'))->toBeFalse()
        ->and($base->hasAttribute('replacement'))->toBeFalse();
    $read = $base->getAttribute('data');
    expect($read['left'][0] ?? null)->toBe('original')->and($read['right'][0] ?? null)->toBe('original');
});
