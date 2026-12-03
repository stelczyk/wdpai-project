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

## Zasady developmentu

- Branch dla każdej funkcji.
- Małe, logiczne commity.
- Sekrety wyłącznie w .env.

## Autorzy

- Imię i nazwisko — zakres odpowiedzialności