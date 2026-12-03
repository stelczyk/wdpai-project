<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Model\User;
use App\Service\ActivityService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Przeliczenie treningu na km trasy i walidacja formularza „Dodaj aktywność” – bez bazy danych. */
final class ActivityServiceTest extends TestCase
{
    private const RUN = ['id' => 1, 'unit' => 'km', 'factor' => 1.0];
    private const BIKE = ['id' => 2, 'unit' => 'km', 'factor' => 0.35];
    private const GYM = ['id' => 4, 'unit' => 'min', 'factor' => 0.1];

    private ActivityService $service;
    private User $user;
    private array $expedition;
    private DateTimeImmutable $today;

    protected function setUp(): void
    {
        // Repozytoria tworzone w konstruktorze nie łączą się z bazą, dopóki nikt nie wywoła zapytania.
        $this->service = new ActivityService();
        $this->user = new User(id: 3, email: 'jan@dystans.app', name: 'Jan Kowalski', role: 'USER', passwordHash: '');
        $this->expedition = ['id' => 1, 'startDate' => '2026-11-01', 'disciplines' => [self::RUN, self::BIKE, self::GYM]];
        $this->today = new DateTimeImmutable('2026-12-03');
    }

    public static function routeKmCases(): array
    {
        return [
            'bieg 1:1' => [self::RUN, 10.0, 60, 10.0],
            'rower ×0,35' => [self::BIKE, 40.0, 90, 14.0],
            'siłownia z minut, dystans ignorowany' => [self::GYM, null, 45, 4.5],
            'zaokrąglenie do 0,01' => [self::BIKE, 3.33, 20, 1.17],
        ];
    }

    #[DataProvider('routeKmCases')]
    public function testRouteKmMultipliesAmountByDisciplineFactor(array $discipline, ?float $distance, int $minutes, float $expected): void
    {
        self::assertSame($expected, ActivityService::routeKm($discipline, $distance, $minutes));
    }

    public function testValidFormProducesActivityWithRouteKm(): void
    {
        $result = $this->validate(['discipline' => '2', 'distance' => '40,5', 'hours' => '1', 'minutes' => '30', 'heart_rate' => '140', 'note' => ' Trening ']);

        self::assertSame([], $result['errors']);
        self::assertSame(2, $result['activity']['disciplineId']);
        self::assertSame(40.5, $result['activity']['distanceKm']);
        self::assertSame(90, $result['activity']['durationMin']);
        self::assertSame(14.18, $result['activity']['routeKm']);   // 40,5 × 0,35 = 14,175 → 14,18
        self::assertSame(140, $result['activity']['heartRate']);
        self::assertSame('Trening', $result['activity']['note']);
    }

    public function testGymNeedsNoDistance(): void
    {
        $result = $this->validate(['discipline' => '4', 'distance' => '', 'hours' => '0', 'minutes' => '50']);

        self::assertSame([], $result['errors']);
        self::assertNull($result['activity']['distanceKm']);
        self::assertSame(5.0, $result['activity']['routeKm']);
    }

    public static function invalidForms(): array
    {
        return [
            'dyscyplina spoza wyprawy' => [['discipline' => '99'], 'discipline'],
            'dystans 0' => [['distance' => '0'], 'distance'],
            'dystans ponad 300 km' => [['distance' => '300,1'], 'distance'],
            'dystans to nie liczba' => [['distance' => 'dużo'], 'distance'],
            'czas 0 minut' => [['hours' => '0', 'minutes' => '0'], 'duration'],
            'minuty poza zakresem' => [['minutes' => '75'], 'duration'],
            'data z przyszłości' => [['date' => '2026-12-04'], 'date'],
            'data sprzed startu wyprawy' => [['date' => '2026-10-31'], 'date'],
            'zły format daty' => [['date' => '03.12.2026'], 'date'],
            'tętno za niskie' => [['heart_rate' => '20'], 'heart_rate'],
            'notatka ponad 500 znaków' => [['note' => str_repeat('a', 501)], 'note'],
        ];
    }

    #[DataProvider('invalidForms')]
    public function testInvalidFieldIsReportedAndNothingIsSaved(array $override, string $field): void
    {
        $result = $this->validate($override);

        self::assertArrayHasKey($field, $result['errors']);
        self::assertNull($result['activity']);
    }

    /** Poprawny formularz biegu, w którym testy podmieniają pojedyncze pola. */
    private function validate(array $override): array
    {
        $input = $override + ['discipline' => '1', 'distance' => '10', 'hours' => '1', 'minutes' => '0', 'date' => '2026-12-01'];

        return $this->service->validate($this->user, $this->expedition, $input, $this->today);
    }
}
