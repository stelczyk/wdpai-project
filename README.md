# Nazwa projektu

Jedno zdanie: jaki problem rozwiązujemy, dla kogo i w jaki sposób.

## Funkcje

| Obszar | Co robi |
|---|---|
| Strona startowa | Krótki opis funkcji |

## Tech stack

| Warstwa | Technologie |
|---|---|
| Backend | PHP 8.3 |
| Baza danych | PostgreSQL 17 |
| Serwer HTTP | Nginx |
| Konteneryzacja | Docker Compose |

## Szybki start

```bash
git clone https://github.com/LOGIN/REPOZYTORIUM.git
cd REPOZYTORIUM
docker compose up --build -d
```

Aplikacja: http://localhost:8080

## Struktura projektu

Krótki opis najważniejszych katalogów.

## Baza danych

Schemat: [`docker/db/01-schema.sql`](docker/db/01-schema.sql), dane demo: [`docker/db/02-seed.sql`](docker/db/02-seed.sql).
Oba pliki ładują się automatycznie przy pierwszym starcie kontenera `db`; żeby wgrać je od nowa:
`docker compose down -v && docker compose up -d` (usuwa dane w bazie).

**Eksport do jednego pliku:** [`dystans.sql`](dystans.sql) – schemat, widok i dane demo (fikcyjne osoby,
hasła tylko jako hash bcrypt, bez sekretów) w jednej transakcji. Import do pustej bazy:

```bash
psql -v ON_ERROR_STOP=1 -U <użytkownik> -d <pusta_baza> -f dystans.sql
# albo w kontenerze projektu:
docker compose cp dystans.sql db:/tmp/dystans.sql
docker compose exec db sh -c 'createdb -U "$POSTGRES_USER" dystans_demo && psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d dystans_demo -f /tmp/dystans.sql'
```

Plik składa skrypt `sh bin/export-sql.sh` ze skryptów `docker/db/*.sql` (uruchom go po każdej zmianie schematu).
To nie jest `pg_dump`: zrzut zawierałby dane z lokalnych testów i zamroziłby daty, a seed liczy je od `CURRENT_DATE`,
żeby wyprawa „w trakcie” była w trakcie w dniu importu.

```mermaid
erDiagram
    users ||--o{ expeditions : "prowadzi (captain_id)"
    users ||--o{ expedition_members : "należy"
    expeditions ||--o{ expedition_members : "ma uczestników"
    expeditions ||--o{ checkpoints : "ma trasę"
    expeditions ||--o{ expedition_disciplines : "ma przeliczniki"
    disciplines ||--o{ expedition_disciplines : "używana w"
    expedition_members ||--o{ activities : "dodaje"
    expedition_disciplines ||--o{ activities : "dyscyplina i przelicznik"
    expeditions ||--o{ audit_log : "historia decyzji"
    activities |o--o{ audit_log : "dotyczy"
    users |o--o{ audit_log : "decyduje"
    users ||--o{ reminder_log : "dostaje przypomnienia"
    expeditions ||--o{ reminder_log : "dotyczy"

    users {
        int id PK
        varchar email UK "unikalny bez względu na wielkość liter"
        varchar password_hash
        varchar name
        varchar role "USER | CAPTAIN | ADMIN"
        boolean is_blocked "blokada przez administratora"
        timestamptz created_at
    }

    expeditions {
        int id PK
        varchar name
        int captain_id FK "ON DELETE RESTRICT"
        date start_date
        date end_date "CHECK end_date >= start_date"
        smallint max_members
        char join_code UK "6-cyfrowy PIN"
        timestamptz created_at
    }

    checkpoints {
        int id PK
        int expedition_id FK "ON DELETE CASCADE"
        varchar name
        numeric km_from_start "unikalny w wyprawie"
    }

    expedition_members {
        int expedition_id PK, FK "ON DELETE CASCADE"
        int user_id PK, FK "ON DELETE CASCADE"
        timestamptz joined_at
    }

    disciplines {
        int id PK
        varchar name UK
        varchar unit "km | min"
    }

    expedition_disciplines {
        int expedition_id PK, FK "ON DELETE CASCADE"
        int discipline_id PK, FK "ON DELETE RESTRICT"
        numeric km_factor "przelicznik na km trasy"
    }

    activities {
        int id PK
        int expedition_id FK "z user_id i z discipline_id"
        int user_id FK "-> expedition_members, CASCADE"
        int discipline_id FK "-> expedition_disciplines, RESTRICT"
        numeric distance_km "NULL dla siłowni"
        smallint duration_min
        date activity_date
        smallint avg_heart_rate
        varchar note
        varchar photo_path "tylko ścieżka do pliku"
        numeric route_km "migawka przeliczenia"
        varchar status "PENDING | APPROVED | REJECTED"
        timestamptz created_at
    }

    audit_log {
        int id PK
        int expedition_id FK "ON DELETE CASCADE"
        int activity_id FK "ON DELETE SET NULL"
        int actor_id FK "ON DELETE SET NULL"
        varchar action "APPROVED | REJECTED"
        timestamptz created_at
    }

    reminder_log {
        int id PK
        int user_id FK "ON DELETE CASCADE"
        int expedition_id FK "ON DELETE CASCADE"
        varchar status "SENT | FAILED"
        varchar error
        timestamptz created_at
    }

    login_attempts {
        int id PK
        varchar email "bez FK – liczą się też nieistniejące konta"
        inet ip
        timestamptz attempted_at
    }
```

Kolejne migracje (`03`–`07` w `docker/db/`) nowa baza ładuje sama; na istniejącej uruchom brakujące ręcznie, np.
`docker compose exec db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f /docker-entrypoint-initdb.d/07-user-blocking.sql'`.

**Najważniejsze decyzje:**
- `activities` ma złożone klucze obce do `expedition_members` i `expedition_disciplines` – baza sama pilnuje,
  że aktywność dodaje członek wyprawy i tylko w dyscyplinie włączonej w tej wyprawie.
- `route_km` to migawka przeliczenia z dnia dodania – zmiana przelicznika nie przepisuje historii.
- Status wyprawy i długość trasy nie są kolumnami – wynikają z dat i ostatniego checkpointu.
- `audit_log` używa `SET NULL`, żeby historia decyzji kapitana przetrwała usunięcie aktywności lub konta.

## Zadania cykliczne (CRON) i maile

**Przypomnienie dla nieaktywnych** – [`bin/send-reminders.php`](bin/send-reminders.php):
mail do uczestników trwających wypraw, którzy od 48 h nie dodali treningu (odrzucony się nie liczy),
z postępem drużyny i linkiem do formularza. Nie dostaje go ktoś, kto dołączył do wyprawy w ostatnich 48 h
ani kto w tym czasie dostał już przypomnienie o tej wyprawie.

| | |
|---|---|
| Harmonogram | codziennie o 18:00 (czas kontenera, UTC) – [`docker/cron/crontab`](docker/cron/crontab), serwis `cron` w `docker-compose.yaml` (busybox `crond`) |
| Polecenie | `php /app/bin/send-reminders.php` (tylko z CLI, plik leży poza `public/`) |
| Wynik | podsumowanie dopisywane do `/var/log/reminders.log` w kontenerze `cron`; każda wysyłka w tabeli `reminder_log` (`SENT` / `FAILED` + treść błędu) |
| Kod wyjścia | `0` – OK, `1` – błąd (np. baza niedostępna), `2` – część maili się nie wysłała |
| Poczta | `App\Mailer` (PHPMailer, SMTP z `.env`: `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASSWORD`, `MAIL_FROM`); lokalnie Mailpit |

**Bezpieczne ponowienie:**
- ponowne uruchomienie pomija osoby z wpisem `SENT` z ostatnich 48 h – nikt nie dostanie maila dwa razy;
- wpisy `FAILED` (np. serwer SMTP niedostępny) są ponawiane przy kolejnym uruchomieniu;
- dwa uruchomienia naraz blokuje `pg_try_advisory_lock` – drugie kończy się komunikatem „another run is in progress”;
- błąd wysyłki do jednej osoby jest zapisywany, a skrypt idzie dalej do kolejnych.

**Jak przetestować:**

```bash
# tabela reminder_log na istniejącej bazie (nowa baza ładuje ją sama)
docker compose exec db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f /docker-entrypoint-initdb.d/05-reminders.sql'

docker compose exec php php bin/send-reminders.php --dry-run   # kto dostałby przypomnienie, bez wysyłki
docker compose exec php php bin/send-reminders.php             # wysyłka – maile w Mailpit: http://localhost:8025
docker compose exec php php bin/send-reminders.php             # drugi raz: „sent 0” (bez duplikatów)

docker compose exec -e SMTP_PORT=1 php php bin/send-reminders.php   # symulacja awarii SMTP → wpisy FAILED, kod 2
docker compose exec cron sh -c 'cat /etc/crontabs/root; tail /var/log/reminders.log'   # harmonogram i log crona
```

## Panel administratora i API użytkowników

Strona `/admin/users` (tylko rola `ADMIN`, link w nagłówku) to szkielet – [`public/js/users.js`](public/js/users.js)
pobiera listę przez `fetch()`, buduje wiersze z `<template>` przez `textContent` i blokuje / usuwa konta bez przeładowania.

| Metoda i endpoint | Działanie | Odpowiedź |
|---|---|---|
| `GET /api/users` | lista kont (bez hasha hasła) | `200` `{"data": [{"id", "name", "email", "role", "isBlocked", "isCaptain"}]}` |
| `PATCH /api/users/{id}/block` | body `{"isBlocked": true\|false}` | `200` `{"data": {"id", "isBlocked"}}` |
| `DELETE /api/users/{id}` | usuwa konto z aktywnościami i członkostwami | `204` bez treści |

Błędy zawsze jako `{"error": "..."}`: `401` gość, `403` brak roli admina lub tokenu CSRF, `400` błędny JSON lub id,
`404` brak użytkownika, `422` `isBlocked` nie jest boolem albo admin wskazał własne konto,
`409` próba usunięcia kapitana wyprawy (w bazie `ON DELETE RESTRICT` – zamiast tego można go zablokować).
`PATCH` i `DELETE` wymagają nagłówka `X-CSRF-Token` (sprawdzany centralnie w `public/index.php` dla każdej metody poza GET).
Zablokowany użytkownik nie zaloguje się, a jego otwarta sesja kończy się przy następnym żądaniu.

## Testy jednostkowe

```bash
docker compose exec php composer test             # wszystkie testy (PHPUnit 11)
docker compose exec php vendor/bin/phpunit --testdox   # czytelna lista przypadków
```

Testy w [`tests/`](tests/) nie potrzebują bazy ani sieci: serwisy dostają w konstruktorze atrapy repozytoriów
(`createMock`), więc wynik jest powtarzalny i nie zależy od danych w PostgreSQL.

| Test | Co sprawdza (przypadki poprawne i błędne) |
|---|---|
| `ActivityServiceTest` | przelicznik km (bieg, rower ×0,35, siłownia z minut, zaokrąglenie); walidacja formularza aktywności – poprawny trening i 11 błędnych pól (dystans, czas, data z przyszłości / sprzed startu, tętno, notatka…) |
| `AuthServiceTest` | poprawne hasło → użytkownik i wyzerowany licznik prób; złe hasło i nieistniejący e-mail → `null` i zapis porażki; blokada 5 prób / 15 min |
| `RegistrationServiceTest` | reguły e-maila (pusty, zły format, limit 254 znaków) i hasła (min. 8 znaków, max 72 bajty dla bcrypt, powtórzenie) |
| `UserAdminServiceTest` | blokada / usunięcie konta, zakaz działania na własnym koncie, 404, kapitan wyprawy (błąd FK `23503`), inne błędy bazy nie są tłumione |

## Responsywność

Układy oparte na flexbox i gridzie (`repeat(auto-fit, minmax(…))`), które same przechodzą z kolumn w rzędy; media
queries tylko tam, gdzie zmienia się układ – mobile first, punkty przełamania w `rem`:

| Szerokość | Co się zmienia |
|---|---|
| < 30rem (480 px) – telefon | nagłówek bez imienia użytkownika, karty i formularze w jednej kolumnie, zakładki statusów zawijane |
| ≥ 48rem (768 px) – tablet | nagłówek przyklejony do góry, stopka w jednym rzędzie, ranking jako tabela (na telefonie – karty), kafelki podsumowań rankingu i panelu kapitana w jednym rzędzie (na telefonie 2 × 2), szersze pola wierszy checkpointów w kreatorze wyprawy |
| ≥ 64rem (1024 px) – komputer | nagłówek w jednym rzędzie z rozwijanym przełącznikiem wypraw, dashboard i „Dodaj aktywność” z panelem bocznym |

**Sprawdzenie:** 11 ekranów × 5 szerokości (320, 375, 768, 1024, 1440 px) w Edge – skrypt mierzy poziome
przewijanie strony i elementy wystające poza ekran, do tego przegląd zrzutów. Wynik: **0 problemów** (przed poprawkami:
u administratora na 768 px nagłówek wystawał o 3 px, linki i imię łamały się na dwie linie, na telefonie przyklejony
nagłówek zasłaniał ¼ ekranu, a zakładki statusów chowały się za przewijaniem w bok).

## Raport WCAG

**Data:** 3 grudnia 2026 · **Narzędzie:** Lighthouse 13.7 (kategoria Accessibility, silnik axe-core) w Microsoft Edge 158 ·
**Zakres:** 11 ekranów × 4 warianty (telefon / komputer × jasny / ciemny motyw), ekrany po zalogowaniu na kontach
uczestnika, kapitana i administratora.

| Ekran | Przed: jasny | Przed: ciemny | Po (każdy z 4 wariantów) |
|---|---|---|---|
| Logowanie, rejestracja, reset hasła | 96 | 100 | **100** |
| Strona główna | 95 | 100 | **100** |
| Moje wyprawy | 97 | 97 | **100** |
| Dashboard wyprawy, ranking, dodaj aktywność, panel kapitana, nowa wyprawa | 96 | 100 | **100** |
| Panel administratora | 96 | 96 | **100** |

Pełne raporty: [przed](wcag/lighthouse-expeditions-before.html) · [po](wcag/lighthouse-expeditions-after.html) (ekran „Moje wyprawy”, telefon, jasny motyw).

| Przed | Po |
|---|---|
| ![Lighthouse przed poprawkami: 97](wcag/lighthouse-expeditions-before.png) | ![Lighthouse po poprawkach: 100](wcag/lighthouse-expeditions-after.png) |

**Naprawione problemy:**

| Problem (kryterium WCAG) | Poprawka |
|---|---|
| Pomarańczowy akcent `#ff5a1f` jako kolor tekstu na jasnym tle – kontrast 2,5–3,1 (1.4.3) – logo, odznaka „Aktywny”, legenda wkładu, tag checkpointu, numer błędu i kroki na stronie głównej | osobny token `--color-accent-text`: `#b93d0e` w jasnym motywie (≥ 4,55), `#ff7a4a` w ciemnym (≥ 4,8); tło przycisków bez zmian |
| Kod wyprawy w kolorze placeholdera – kontrast 1,83 w ciemnym, 3,87 w jasnym (1.4.3) | kolor `--color-muted` (≥ 9) |
| Brak sposobu na pominięcie nagłówka z klawiatury (2.4.1) | link „Przejdź do treści” jako pierwszy element strony, widoczny po fokusie |
| Brak widocznego fokusu na `select`, `textarea`, `summary` i ikonie kalendarza w polu daty (2.4.7) | wspólny obrys 3 px dla wszystkich kontrolek, pole daty przez `:focus-within` |
| Kilka linków „Otwórz wyprawę” o tej samej treści (2.4.4) | ukryta wizualnie nazwa wyprawy w linku: „Otwórz wyprawę: Kraków → Monza” |
| Animacje mimo systemowego ustawienia „ogranicz ruch” (2.3.3) | `@media (prefers-reduced-motion: reduce)` wyłącza animacje i przejścia |

**Kontrole ręczne** (automatyczny test wykrywa tylko część problemów):
- **Klawiatura** – prawdziwe naciśnięcia Tab / Enter / strzałek w Edge na ekranach: logowanie, Moje wyprawy, dashboard,
  dodaj aktywność, ranking, panel kapitana. Logowanie samą klawiaturą działa, kolejność fokusu zgodna z układem,
  brak pułapek fokusu, każdy element ma widoczny fokus, dyscyplinę wybiera się strzałkami (grupa radio).
- **Treści dla czytników ekranu** – zdjęcia aktywności mają opis („Zdjęcie z treningu: …”), ikony dekoracyjne
  `alt=""`, przyciski z samą ikoną `aria-label`, komunikaty
  po akcjach fetch w regionach `role="status"` / `aria-live`, formularze z `<label>` i `aria-describedby` dla błędów.
- **Strona 404** – Lighthouse nie audytuje odpowiedzi z kodem 404; sprawdzona ręcznie (ten sam layout, nagłówek,
  link powrotu, kontrast po poprawce).

## Security Bingo

Karta z laboratorium 12 (5 × 5 pól). Stan: **24 / 25** – pole E1 (wyłącznie HTTPS) zamyka wdrożenie.
Do sprawdzeń z curl potrzebny jest token CSRF i ciasteczko sesji z wcześniejszego `GET /login`.

| Pole | Zabezpieczenie | Stan | Dowód w kodzie | Jak sprawdzić |
|---|---|---|---|---|
| A1 | SQL injection – prepared statements | ✅ | wszystkie zapytania w [`src/repositories/`](src/repositories/) przez `prepare()` + parametry, zero sklejania danych z SQL | wyszukiwanie wypraw `/expeditions?q=' OR 1=1 --` → 200 i brak wyników zamiast wszystkich wypraw (tekst trafia do `ILIKE` jako parametr, nie jako SQL) |
| B1 | Nie zdradzam, czy e-mail istnieje | ✅ | `SecurityController::authenticate` – jeden komunikat `login.invalid_credentials`; `AuthService::attempt` weryfikuje `DUMMY_HASH`, gdy konta nie ma (ten sam czas odpowiedzi) | zły e-mail i złe hasło → ten sam komunikat i kod 401; test `AuthServiceTest` |
| C1 | Walidacja formatu e-maila na serwerze | ✅ | `RegistrationService::emailError` (`filter_var`) – wspólna dla logowania, rejestracji i resetu hasła | wysłanie `anna@` z pominięciem walidacji przeglądarki → 422 |
| D1 | UserRepository jako singleton / DI | ✅ | wariant DI: serwisy dostają repozytoria w konstruktorze (testy podstawiają atrapy), jedno współdzielone połączenie PDO w `Database::connect` | `tests/Service/AuthServiceTest.php` |
| E1 | Logowanie i rejestracja tylko przez HTTPS | ⏳ | lokalnie `http://localhost`; na produkcji hosting przekierowuje HTTP → HTTPS (sekcja Deploy) | po wdrożeniu: `curl -I http://…` → przekierowanie na `https://` |
| A2 | Login / register przyjmują dane tylko przez POST | ✅ | [`public/index.php`](public/index.php): `GET /login` i `GET /register` tylko renderują, dane obsługuje `POST`; router dopasowuje metodę HTTP | `curl "localhost:8080/login?email=x&password=y"` → sam formularz |
| B2 | CSRF w formularzu logowania | ✅ | `$csrfField` w widokach; kontrola centralnie w `public/index.php` dla każdej metody poza GET/HEAD (`hash_equals` w `Session::isValidCsrfToken`) | `POST /login` bez `_csrf` → 403 |
| C2 | CSRF w formularzu rejestracji | ✅ | jak B2 – ten sam centralny mechanizm, także dla `fetch()` (nagłówek `X-CSRF-Token`) | `POST /register` bez `_csrf` → 403 |
| D2 | Limit długości wejścia | ✅ | e-mail ≤ 254 znaki (RFC 5321), hasło ≤ 72 bajty (limit bcrypt), imię ≤ 50, notatka ≤ 500; `maxlength` w formularzach; zdjęcie ≤ 5 MB, `client_max_body_size 8m` w nginx | test `RegistrationServiceTest`; 255-znakowy e-mail → „Maksymalnie 254 znaków” |
| E2 | Hasła jako hash bcrypt | ✅ | `password_hash(…, PASSWORD_DEFAULT)` w `RegistrationService` i `PasswordResetService`, `password_verify` w `AuthService` | `SELECT password_hash FROM users` → `$2y$10$…` |
| A3 | Hasła nigdy w logach | ✅ | jedyne `error_log` przy logowaniu: `Failed login for <email> from <ip>` (`AuthService::attempt`) | `docker compose logs php` po nieudanym logowaniu |
| B3 | Regeneracja ID sesji po logowaniu | ✅ | `Session::setUserId` → `session_regenerate_id(true)`; dodatkowo `session.use_strict_mode` | `PHPSESSID` przed i po logowaniu jest inny |
| C3 | Cookie sesji z HttpOnly | ✅ | `Session::start` – `'httponly' => true` | nagłówek `Set-Cookie: PHPSESSID=…; HttpOnly` |
| D3 | Cookie sesji z Secure | ✅ | `Session::start` – Secure, gdy `APP_URL` w `.env` zaczyna się od `https://` (działa też za proxy kończącym TLS) | z `APP_URL=https://…` → `Set-Cookie: …; secure` |
| E3 | Cookie z SameSite | ✅ | `'samesite' => 'Lax'` (powód niżej) | nagłówek `Set-Cookie: …; SameSite=Lax` |
| A4 | Limit prób logowania | ✅ | 5 porażek w 15 min dla e-maila **lub** IP → 429 + `Retry-After`, sprawdzane przed hasłem (`LoginAttemptRepository`, tabela `login_attempts`) | 6. próba – nawet z poprawnym hasłem → 429 |
| B4 | Złożoność hasła | ✅ | `RegistrationService::validatePassword` – min. 8 znaków, powtórzenie musi się zgadzać | test `RegistrationServiceTest` |
| C4 | Sprawdzenie istniejącego e-maila bez zdradzania go | ✅ | `RegistrationService::registerOrNotify` – zawsze ten sam komunikat „Sprawdź skrzynkę”; właściciel istniejącego konta dostaje mail z linkiem do resetu; bez automatycznego logowania | rejestracja na `jan@dystans.app` i na nowy adres → identyczna odpowiedź, różne maile w Mailpit |
| D4 | Escapowanie w widokach (XSS) | ✅ | `htmlspecialchars` w widokach i w `$t()`; JS wstawia dane przez `textContent` (szablony `<template>`) | imię `<b>X</b>` wyświetla się jako tekst |
| E4 | Brak stack trace na produkcji | ✅ | [`docker/php/Dockerfile`](docker/php/Dockerfile): `display_errors=Off`, `log_errors=On`, `expose_php=Off`; wyjątki łapie `public/index.php` → strona 500 bez szczegółów | `docker compose exec php php -i \| grep display_errors` |
| A5 | Sensowne kody HTTP | ✅ | 400 (złe id, dane), 401, 403, 404, 409 (konflikt), 422 (walidacja), 429 (blokada) – `HttpException` + `DefaultController::error` (HTML lub JSON) | `/expeditions/abc` → 400, `/expeditions/999` → 404 |
| B5 | Hasło nie trafia do widoków | ✅ | `renderLogin` / `renderRegister` przekazują tylko e-mail i imię; formularz po błędzie nie wypełnia hasła | źródło strony po błędnym logowaniu |
| C5 | Z bazy tylko potrzebne kolumny | ✅ | jawna lista kolumn (`UserRepository::COLUMNS`), żadnego `SELECT *`; API `/api/users` bez hasha hasła | `grep -rn "SELECT \*" src` → brak wyników |
| D5 | Poprawne wylogowanie | ✅ | `POST /logout` (CSRF) → `Session::destroy`: czyści `$_SESSION`, wygasza cookie, `session_destroy()`; `Cache-Control: no-store` | po wylogowaniu „Wstecz” → strona dla gościa |
| E5 | Logowanie nieudanych prób (bez haseł) | ✅ | `error_log` z e-mailem i IP + wpis w `login_attempts` (podstawa blokady A4) | `docker compose logs php \| grep "Failed login"` |

**Dlaczego SameSite=Lax, a nie Strict:** przy Strict przeglądarka nie dołącza ciasteczka sesji, gdy użytkownik
wchodzi z innej strony – kliknięcie linku z maila (reset hasła, przypomnienie o treningu) otwierałoby stronę
jak dla wylogowanego. Lax nadal blokuje wysyłanie ciasteczka w żądaniach POST z obcych stron, a przed CSRF chroni
dodatkowo token.

**Poza kartą:** bezpieczny upload zdjęć (rozmiar, prawdziwy typ MIME przez `finfo`, `getimagesize`, losowa nazwa,
w katalogu uploadów nginx nie wykona PHP), blokowanie kont przez administratora (sesja wygasa przy następnym żądaniu),
uprawnienia sprawdzane w kontrolerze przy każdej akcji (`requireLogin` / `requireRole` / `requireExpeditionCaptain`).

## Zasady developmentu

- Branch dla każdej funkcji.
- Małe, logiczne commity.
- Sekrety wyłącznie w .env.

## Autorzy

- Imię i nazwisko — zakres odpowiedzialności