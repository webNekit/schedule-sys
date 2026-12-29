<?php

declare(strict_types=1);

use App\Models\Group;
use App\Support\WorkloadGroupCipher;

it('removes asterisks but preserves distinct group suffixes', function () {
    expect(WorkloadGroupCipher::candidates('Сса*-2-24'))->toBe(['Сса*-2-24', 'Сса-2-24'])
        ->and(WorkloadGroupCipher::candidates('СП-1-23-М'))->toBe(['СП-1-23-М'])
        ->and(WorkloadGroupCipher::candidates('Мэп-1-24-П'))->toBe(['Мэп-1-24-П', 'Мэп-1-24'])
        ->and(WorkloadGroupCipher::candidates('Ю*-1-26'))->toBe(['Ю*-1-26', 'Ю-1-26']);
});

it('never substitutes the base group for a missing М group', function () {
    $base = new Group(['name' => 'СП-1-23']);
    $other = new Group(['name' => 'СП-1-23-М']);
    $map = [$base->name => $base];
    expect(WorkloadGroupCipher::resolve('СП-1-23-М', $map))->toBeNull();

    $map[$other->name] = $other;
    expect(WorkloadGroupCipher::resolve('сп*-1-23-м', $map))->toBe($other)
        ->and(WorkloadGroupCipher::resolve('СП-1-23', $map))->toBe($base);
});

it('resolves a cipher to an existing group including case-insensitive unique match', function () {
    $mp = new Group(['name' => 'Мэп-1-24']);
    $el = new Group(['name' => 'ЭЛ-1-26']);
    $map = [
        'Мэп-1-24' => $mp,
        'ЭЛ-1-26' => $el,
    ];

    expect(WorkloadGroupCipher::resolve('Мэп-1-24-П', $map))->toBe($mp)
        ->and(WorkloadGroupCipher::resolve('эл-1-26', $map))->toBe($el)
        ->and(WorkloadGroupCipher::resolve('НЕТ-1-26', $map))->toBeNull();
});

it('resolves starred banking and hyphenated BAS-PB ciphers', function () {
    $bank = new Group(['name' => 'ЭкнБД-1-26']);
    $basPb = new Group(['name' => 'БАС-ПБ-1-26']);
    $map = [
        'ЭкнБД-1-26' => $bank,
        'БАС-ПБ-1-26' => $basPb,
    ];

    expect(WorkloadGroupCipher::resolve('ЭкнБД*-1-26', $map))->toBe($bank)
        ->and(WorkloadGroupCipher::resolve('БАС-ПБ-1-26', $map))->toBe($basPb);
});
