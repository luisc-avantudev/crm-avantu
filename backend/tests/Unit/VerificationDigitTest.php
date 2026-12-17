<?php

use App\Domain\Accounts\Support\VerificationDigit;

it('computes the DIAN check digit', function (?string $document, ?string $digit) {
    expect(VerificationDigit::of($document))->toBe($digit);
})->with([
    ['1107091203', '7'],
    ['900196587', '7'],      // La Holanda Mascotas, NIT 900196587-7
    ['1107095031', '5'],     // eSuite returned digitoverificacion 5 for this one
    ['900.196.587', '7'],
    ['', null],
    [null, null],
    ['PA12345', null],
    ['1234567890123456', null],
]);
