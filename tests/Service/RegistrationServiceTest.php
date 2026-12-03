<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RegistrationService;
use App\Translator;
use PHPUnit\Framework\TestCase;

/** Reguły e-maila i hasła wspólne dla logowania, rejestracji i resetu hasła. */
final class RegistrationServiceTest extends TestCase
{
    // Bez tego Translator zwraca same klucze – porównujemy prawdziwe komunikaty, które widzi użytkownik.
    protected function setUp(): void
    {
        Translator::setLocale('pl');
    }

    public function testValidEmailPasses(): void
    {
        self::assertNull(RegistrationService::emailError('anna.nowak@dystans.app'));
    }

    public function testEmptyAndMalformedEmailsAreRejected(): void
    {
        self::assertSame(Translator::get('validation.required'), RegistrationService::emailError(''));
        self::assertSame(Translator::get('validation.email'), RegistrationService::emailError('anna@'));
        self::assertSame(Translator::get('validation.email'), RegistrationService::emailError('anna nowak@dystans.app'));
    }

    // Granica RFC 5321: 254 znaki przechodzą, 255 dostaje komunikat o długości (nie „zły format” ani błąd bazy).
    public function testEmailLengthLimitIs254Characters(): void
    {
        $local = str_repeat('a', 64);   // maksymalna część przed @ wg RFC
        $email254 = $local . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 58) . '.pl';

        self::assertSame(254, strlen($email254));
        self::assertNull(RegistrationService::emailError($email254));
        self::assertSame(
            'Maksymalnie 254 znaków.',
            RegistrationService::emailError(str_replace('@', '@x', $email254)),
        );
    }

    public function testStrongMatchingPasswordPasses(): void
    {
        self::assertSame([], RegistrationService::validatePassword('Haslo123!', 'Haslo123!'));
    }

    public function testTooShortPasswordIsRejected(): void
    {
        self::assertArrayHasKey('password', RegistrationService::validatePassword('Krotk1!', 'Krotk1!'));
    }

    public function testDifferentConfirmationIsRejected(): void
    {
        $errors = RegistrationService::validatePassword('Haslo123!', 'Haslo124!');

        self::assertArrayNotHasKey('password', $errors);
        self::assertArrayHasKey('password_confirm', $errors);
    }

    // bcrypt bierze pod uwagę 72 BAJTY: „ą” to 2 bajty, więc 37 znaków może już być za dużo.
    public function testPasswordLimitIsCountedInBytes(): void
    {
        $max = str_repeat('ą', 36);          // 36 znaków = 72 bajty
        $tooLong = $max . 'a';               // 37 znaków = 73 bajty

        self::assertSame([], RegistrationService::validatePassword($max, $max));
        self::assertSame(
            Translator::get('validation.password_max', ['max' => 72]),
            RegistrationService::validatePassword($tooLong, $tooLong)['password'] ?? null,
        );
    }
}
