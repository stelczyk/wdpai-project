<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Model\User;
use App\Repository\LoginAttemptRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Logowanie e-mailem i hasłem oraz licznik nieudanych prób – repozytoria zastąpione atrapami. */
final class AuthServiceTest extends TestCase
{
    private const PASSWORD = 'Haslo123!';
    private const IP = '203.0.113.7';

    private UserRepository&MockObject $users;
    private LoginAttemptRepository&MockObject $attempts;
    private AuthService $auth;
    private User $jan;

    protected function setUp(): void
    {
        $this->users = $this->createMock(UserRepository::class);
        $this->attempts = $this->createMock(LoginAttemptRepository::class);
        $this->auth = new AuthService($this->users, $this->attempts);
        $this->jan = new User(
            id: 3,
            email: 'jan@dystans.app',
            name: 'Jan Kowalski',
            role: 'USER',
            passwordHash: password_hash(self::PASSWORD, PASSWORD_DEFAULT),
        );
    }

    public function testCorrectPasswordReturnsUserAndClearsFailedAttempts(): void
    {
        $this->users->method('findByEmail')->with('Jan@Dystans.app')->willReturn($this->jan);
        $this->attempts->expects(self::once())->method('clear')->with('jan@dystans.app');   // e-mail małymi literami
        $this->attempts->expects(self::never())->method('record');

        self::assertSame($this->jan, $this->auth->attempt('Jan@Dystans.app', self::PASSWORD, self::IP));
    }

    public function testWrongPasswordReturnsNullAndRecordsFailure(): void
    {
        $this->users->method('findByEmail')->willReturn($this->jan);
        $this->attempts->expects(self::once())->method('record')->with('jan@dystans.app', self::IP);
        $this->attempts->expects(self::never())->method('clear');

        self::assertNull($this->auth->attempt('jan@dystans.app', 'Zle-haslo1', self::IP));
    }

    // Ten sam wynik i ten sam zapis porażki co przy złym haśle – odpowiedź nie zdradza, czy konto istnieje.
    public function testUnknownEmailBehavesLikeWrongPassword(): void
    {
        $this->users->method('findByEmail')->willReturn(null);
        $this->attempts->expects(self::once())->method('record')->with('nikt@dystans.app', self::IP);

        self::assertNull($this->auth->attempt('nikt@dystans.app', self::PASSWORD, self::IP));
    }

    public function testLockUsesFiveAttemptsInFifteenMinutesPerEmailOrIp(): void
    {
        $this->attempts->expects(self::once())
            ->method('lockedMinutes')
            ->with('jan@dystans.app', self::IP, 5, 15)
            ->willReturn(12);

        self::assertSame(12, $this->auth->lockedMinutes('JAN@dystans.app', self::IP));
    }
}
