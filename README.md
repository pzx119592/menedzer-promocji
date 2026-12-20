# Menedżer Promocji

Wtyczka WordPress / WooCommerce przygotowana dla sklepu Poradnik Informatyka.

**Aktualna wersja: 1.4.8.** Repozytorium zawiera kod bieżącej wersji wtyczki, bez archiwów poprzednich wersji, materiałów projektowych i plików testowych.

## Pobieranie i instalacja

Gotowy plik instalacyjny znajduje się w sekcji [Releases](https://github.com/pzx119592/menedzer-promocji/releases/latest). Do przeglądania repozytorium i pobierania publicznego wydania nie jest potrzebne konto GitHub.

1. Pobierz załączony do wydania plik `menedzer-promocji-production-1.4.8.zip`.
2. W panelu WordPress wybierz **Wtyczki → Dodaj wtyczkę → Wyślij wtyczkę na serwer**.
3. Wskaż ZIP, zainstaluj i włącz wtyczkę. WooCommerce powinien być zainstalowany i aktywny.
4. Przy aktualizacji istniejącej instalacji wybierz zastąpienie obecnej wersji. Przed aktualizacją wykonaj kopię plików i bazy danych.
5. Jeżeli sklep korzysta z cache, wyczyść go po aktualizacji.

Do instalacji używaj załącznika z wydania, a nie automatycznego archiwum **Source code**. Załącznik zachowuje właściwy katalog wtyczki `menedzer-promocji/`.

## Funkcje

- Dodawanie i edytowanie promocji czasowych z ręcznym ustawieniem ceny promocyjnej.
- Automatyczne przeliczanie rabatu oraz obsługa początku i końca promocji.
- Historia cen i prezentacja informacji o najniższej cenie.
- Baner na stronie produktu, oznaczenie promocji i licznik na kartach produktów.
- Statystyki oglądających i liczby kupionych egzemplarzy w trakcie promocji.
- Integracja z LiteSpeed Cache: wywoływanie czyszczenia cache przy obsługiwanych zmianach promocji.

Wersja 1.4.8 powiększa mobilny licznik na kartach produktów i wiąże jego pozycję z panelem tytułu. Desktopowe reguły wyglądu i animacji licznika pozostają bez zmian. Wersja 1.4.7 usunęła przekreślenie kwoty przy informacji o najniższej cenie.

## Pliki i technologie

| Plik | Rola |
| --- | --- |
| `menedzer-promocji.php` | Nagłówek, wersja, stałe i wczytanie modułów. |
| `includes/baza-danych.php` | Tabele, historia cen, harmonogram, zmiany cen i czyszczenie cache. |
| `includes/ceny.php` | Integracja z cenami WooCommerce, informacje cenowe, banery, liczniki i statystyki. |
| `includes/panel-admina.php` | Panel zarządzania, formularze i potwierdzenia operacji. |

Kod wykorzystuje PHP, API WordPressa i WooCommerce, SQL przez `$wpdb`, HTML, CSS i JavaScript. Style i skrypty interfejsu znajdują się w plikach PHP.

## Uwagi eksploatacyjne

- Baza danych sklepu, zamówienia i dane klientów nie są częścią tego repozytorium.
- Historia cen jest zbierana przez wtyczkę; nie odtwarza automatycznie cen sprzed rozpoczęcia rejestrowania.
- Zadania czasowe korzystają z WP-Cron. W środowisku produkcyjnym należy zapewnić jego regularne wykonywanie.
- Licznik oglądających ma charakter przybliżony i nie oznacza zweryfikowanej liczby unikalnych osób.
- Funkcja **Reset testów** usuwa dane promocji i historię cen wtyczki. Jest przeznaczona do testów, nie do rutynowej obsługi produkcji.
- Repozytorium nie zapewnia automatycznych aktualizacji w panelu WordPress. Aktualizacje instaluje się z ZIP-a wydania.
- Zasady prezentacji cen w konkretnym sklepie wymagają osobnej oceny prawnej. Publikacja kodu nie stanowi potwierdzenia zgodności prawnej.

Autor: **Poradnik Informatyka**.
