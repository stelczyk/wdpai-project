<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Model\User;
use App\Repository\UserRepository;
use App\Service\UserAdminService;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Blokowanie i usuwanie kont przez administratora (API /api/users) – repozytorium zastąpione atrapą. */
final class UserAdminServiceTest extends TestCase
{
    private UserRepository&MockObject $users;
    private UserAdminService $service;
    private User $admin;

    protected function setUp(): void
    {
        $this->users = $this->createMock(UserRepository::class);
        $this->service = new UserAdminService($this->users);
        $this->admin = new User(id: 1, email: 'admin@dystans.app', name: 'Admin Dystansu', role: 'ADMIN', passwordHash: '');
    }

    public function testBlockingAnotherUserSucceeds(): void
    {
        $this->users->expects(self::once())->method('setBlocked')->with(3, true)->willReturn(true);

        self::assertSame(UserAdminService::OK, $this->service->setBlocked($this->admin, 3, true));
    }

    public function testAdminCannotBlockOrDeleteThemselves(): void
    {
        $this->users->expects(self::never())->method('setBlocked');
        $this->users->expects(self::never())->method('delete');

        self::assertSame(UserAdminService::SELF, $this->service->setBlocked($this->admin, 1, true));
        self::assertSame(UserAdminService::SELF, $this->service->delete($this->admin, 1));
    }

    public function testMissingUserIsReportedAsNotFound(): void
    {
        $this->users->method('setBlocked')->willReturn(false);
        $this->users->method('delete')->willReturn(false);

        self::assertSame(UserAdminService::NOT_FOUND, $this->service->setBlocked($this->admin, 999, false));
        self::assertSame(UserAdminService::NOT_FOUND, $this->service->delete($this->admin, 999));
    }

    public function testDeletingUserSucceeds(): void
    {
        $this->users->expects(self::once())->method('delete')->with(5)->willReturn(true);

        self::assertSame(UserAdminService::OK, $this->service->delete($this->admin, 5));
    }

    // Kapitan wyprawy: baza odrzuca DELETE (expeditions.captain_id ON DELETE RESTRICT, kod 23503).
    public function testForeignKeyViolationMeansUserIsCaptain(): void
    {
        $this->users->method('delete')->willThrowException(self::pdoException('23503'));

        self::assertSame(UserAdminService::CAPTAIN, $this->service->delete($this->admin, 2));
    }

    // Każdy inny błąd bazy nie może zostać po cichu zamieniony na komunikat dla użytkownika.
    public function testOtherDatabaseErrorsAreNotSwallowed(): void
    {
        $this->users->method('delete')->willThrowException(self::pdoException('08006'));   // zerwane połączenie

        $this->expectException(PDOException::class);
        $this->service->delete($this->admin, 2);
    }

    /** PDO ustawia kod SQLSTATE jako string – konstruktor przyjmuje tylko int, więc ustawiamy go jak sterownik. */
    private static function pdoException(string $sqlState): PDOException
    {
        $exception = new PDOException('SQLSTATE[' . $sqlState . ']');
        (new ReflectionProperty(PDOException::class, 'code'))->setValue($exception, $sqlState);

        return $exception;
    }
}
