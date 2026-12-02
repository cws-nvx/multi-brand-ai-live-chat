<?php

/*
| P3-06 / R2-06: passwords, one-time codes and card numbers are hidden
| BEFORE the message is saved.
*/

use App\Agent\SecretMasker;

it('hides secrets', function (string $input, string $expected, array $kinds) {
    $result = SecretMasker::mask($input);

    expect($result['text'])->toBe($expected)
        ->and($result['kinds'])->toBe($kinds);
})->with([
    'card with spaces' => ['my card is 4111 1111 1111 1111', 'my card is •••• 1111', ['card']],
    'card plain' => ['4111111111111111', '•••• 1111', ['card']],
    'card with dashes' => ['5500-0000-0000-0004 thanks', '•••• 0004 thanks', ['card']],
    'otp after word' => ['my OTP is 123456', 'my OTP is ••••', ['otp']],
    'otp before word' => ['123456 is my otp', '•••• is my otp', ['otp']],
    'pin' => ['pin 4821', 'pin ••••', ['otp']],
    'tac malay' => ['kod TAC saya 998877', 'kod TAC saya ••••', ['otp']],
    'otp chinese' => ['验证码是 654321', '验证码是 ••••', ['otp']],
    'password is' => ['my password is Secret123!', 'my password is ••••', ['password']],
    'password colon' => ['password: hunter22', 'password: ••••', ['password']],
    'malay password' => ['kata laluan saya abc12345', 'kata laluan saya ••••', ['password']],
    'chinese password' => ['我的密码是abc12345', '我的密码是••••', ['password']],
    'card then otp' => ['my card is 4111 1111 1111 1111 and OTP 123456', 'my card is •••• 1111 and OTP ••••', ['card', 'otp']],
]);

it('leaves normal messages alone', function (string $input) {
    $result = SecretMasker::mask($input);

    expect($result['text'])->toBe($input)
        ->and($result['kinds'])->toBe([]);
})->with([
    'I lost my password',
    'my password is not working',
    'my password is wrong',
    "my password isn't working",
    'kata laluan saya hilang',
    'I deposited RM500',
    'I deposited RM1,250.00 yesterday',
    'transaction 2026112',
    'reference ACME-D-0102',
    'I went shopping 2000 times',
    'promo code WELCOME20',
    'my phone number is 0123456789',
    '1234 5678 9012 3456', // 16 digits but fails the card checksum
]);
