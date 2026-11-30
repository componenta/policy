<?php

declare(strict_types=1);

use Componenta\Policy\Actor\RoleCollection;
use Componenta\Policy\ContainsMode;
use Componenta\Policy\Permission\PermissionCollection;
use Componenta\Policy\Tests\Fixture\FakePermission;
use Componenta\Policy\Tests\Fixture\FakeRole;

it('preserves ordered membership, replacement identity and independent read snapshots', function (string $collectionClass, string $itemClass): void {
    $first = new $itemClass('01');
    $second = new $itemClass('1');
    $replacement = new $itemClass('01');
    $added = new $itemClass('Read');
    $collection = new $collectionClass((static function () use ($first, $second, $replacement): Traversable {
        // The iterable's own keys are irrelevant to membership, including duplicate keys.
        yield 'duplicate' => $first;
        yield 'duplicate' => $second;
        yield 'ignored' => $replacement;
    })());

    $initial = ['01' => $replacement, 1 => $second];
    expect($collection->toArray())->toBe($initial)
        ->and(count($collection))->toBe(2)
        ->and($collection->contains(new $itemClass('01')))->toBeTrue()
        ->and($collection->contains('001'))->toBeFalse();
    $export = $collection->toArray();
    $iterator = $collection->getIterator();
    $export['01'] = $first;
    unset($export[1]);
    expect($collection->toArray())->toBe($initial);

    $collection->add($first);
    $collection->remove(new $itemClass('1'));
    $collection->remove('absent');
    $collection->add($added);
    expect($collection->toArray())->toBe(['01' => $first, 'Read' => $added])
        ->and(iterator_to_array($iterator))->toBe($initial)
        ->and($collection->contains('read'))->toBeFalse()
        ->and($collection->contains('1'))->toBeFalse();

    $collection->remove('01');
    $collection->add($replacement);
    expect(iterator_to_array($collection))->toBe(['Read' => $added, '01' => $replacement])
        ->and(count($collection))->toBe(2);
})->with([
    'roles' => [RoleCollection::class, FakeRole::class],
    'permissions' => [PermissionCollection::class, FakePermission::class],
]);

it('matches ANY and ALL against an independent finite-set model, including empty sets and numeric names', function (string $collectionClass, string $itemClass): void {
    $names = ['', '0', '-0', '01', '1'];
    $size = 1 << count($names);
    $sets = [];
    for ($mask = 0; $mask < $size; ++$mask) {
        $items = [];
        foreach ($names as $i => $name) {
            if (($mask & (1 << $i)) !== 0) {
                $items[] = new $itemClass($name);
            }
        }
        $sets[$mask] = new $collectionClass($items);
    }
    foreach ($sets as $held => $collection) {
        foreach ($sets as $required => $requested) {
            $intersection = $held & $required;
            expect($collection->contains($requested, ContainsMode::ANY))->toBe($intersection !== 0)
                ->and($collection->contains($requested, ContainsMode::ALL))->toBe($intersection === $required);
        }
    }
})->with([
    'roles' => [RoleCollection::class, FakeRole::class],
    'permissions' => [PermissionCollection::class, FakePermission::class],
]);
