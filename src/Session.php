<?php

declare(strict_types=1);

namespace App;

/**
 * Sesja PHP z bezpiecznymi ustawieniami cookie. W sesji trzymamy wyłącznie id użytkownika –
 * rolę i dane zawsze czytamy z bazy, więc klient nie ma wpływu na swoje uprawnienia.
 */
final class Session
{
    private const USER_ID = 'user_id';
    private const CSRF_TOKEN = 'csrf_token';
    private const ACTIVE_EXPEDITION = 'active_expedition';

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        // strict_mode: PHP nie przyjmie identyfikatora sesji, którego sam nie wygenerował (session fixation).
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        // „nocache” wysyła Cache-Control: no-store – przeglądarka nie trzyma kopii stron,
        // więc po wylogowaniu „Wstecz” pobierze stronę od nowa (już jako gość).
        session_cache_limiter('nocache');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            // Secure (cookie tylko po HTTPS) według adresu aplikacji z .env, a nie $_SERVER['HTTPS']:
            // na hostingu HTTPS często kończy się na proxy i PHP widzi zwykłe HTTP – flaga by zniknęła.
            'secure' => str_starts_with(Env::get('APP_URL'), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function userId(): ?int
    {
        $id = $_SESSION[self::USER_ID] ?? null;

        return is_int($id) ? $id : null;
    }

    // Aktywna wyprawa = ostatnio otwarty dashboard. To tylko wskazówka dla headera:
    // dostęp do wyprawy i tak sprawdza kontroler przy każdym żądaniu.
    public static function setActiveExpedition(int $id): void
    {
        $_SESSION[self::ACTIVE_EXPEDITION] = $id;
    }

    public static function activeExpeditionId(): ?int
    {
        $id = $_SESSION[self::ACTIVE_EXPEDITION] ?? null;

        return is_int($id) ? $id : null;
    }

    // Token CSRF: losowy, jeden na sesję. Obca strona może wysłać formularz do naszej aplikacji
    // z cookie użytkownika, ale nie zna tego tokenu, więc żądanie zostanie odrzucone.
    public static function csrfToken(): string
    {
        return $_SESSION[self::CSRF_TOKEN] ??= bin2hex(random_bytes(32));
    }

    // hash_equals porównuje w stałym czasie – czas odpowiedzi nie zdradza, ile znaków się zgadza.
    public static function isValidCsrfToken(mixed $token): bool
    {
        return is_string($token)
            && isset($_SESSION[self::CSRF_TOKEN])
            && hash_equals($_SESSION[self::CSRF_TOKEN], $token);
    }

    // Wylogowanie: czyścimy dane, usuwamy sesję po stronie serwera i wygaszamy cookie w przeglądarce.
    public static function destroy(): void
    {
        $_SESSION = [];

        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);

        session_destroy();
    }

    // Nowy identyfikator sesji po zalogowaniu – stary (np. podrzucony przez atakującego) przestaje działać.
    public static function setUserId(int $id): void
    {
        session_regenerate_id(true);
        $_SESSION[self::USER_ID] = $id;
    }
}
