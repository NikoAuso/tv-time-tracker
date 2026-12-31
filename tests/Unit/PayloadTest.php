<?php

declare(strict_types=1);

use App\Support\Payload;

it('reads values of the expected type and treats the others as missing', function () {
    expect(Payload::int('42'))->toBe(42)
        ->and(Payload::int(['x']))->toBeNull()
        ->and(Payload::int(null))->toBeNull()
        ->and(Payload::string(1917))->toBe('1917')
        ->and(Payload::string(['x']))->toBeNull()
        ->and(Payload::row('x'))->toBe([])
        ->and(Payload::rows([['a' => 1], 'x', ['b' => 2]]))->toBe([['a' => 1], ['b' => 2]])
        ->and(Payload::rows(null))->toBe([])
        ->and(Payload::ints([['n' => 0], ['n' => null], ['n' => '2']], 'n'))->toBe([0, 2]);
});
