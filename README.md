# Hublist.pl - hublista Direct Connect i panel WWW

Serwis PHP/MySQL do katalogowania, pomiarow i moderowania hubow Direct Connect. Moze dzialac na hostingu lub na wlasnym serwerze. To repozytorium zawiera **strone WWW**, nie pelna aplikacje Windows ani jej instalator.

## Co zawiera strona

- Katalog hubow, wyszukiwarke, szczegoly, dodatkowe adresy i feed XML.
- HubListGlobal: import publicznych feedow, deduplikacje i oddzielna liste globalna.
- Pinger PHP oraz API dla sparowanego pingera Windows; NMDC/NMDCS i ADC/ADCS.
- Konta uzytkownikow, profile, moderacje, pobieralnie, artykuly i edytowalne tresci CMS.
- Panel administratora, motywy, ustawienia prywatnosci, statystyki i ograniczenia dostepu.
- API licencji dwoch oddzielnych dem Windows: huba i klienta DC.
- Integracje kont witryny z lokalnym DcHub przez zatwierdzane parowanie.
- Hosting WinVerliHub: zamowienia, parowanie workera, osobne przypisania wlascicieli, zgloszenia odzyskania oraz WinVerliAdmin.
- WinVerliAdmin: odczyt stanu, start/stop/restart i konfiguracje wlasnego huba przez podpisana kolejke API.

**Nowosc zgodna z prywatnym buildem Windows 566:** katalog 325 ustawien WinVerliHub, kategorie, walidacja typow, rewizje i ochrona ustawien infrastruktury. To nie jest jeszcze kompletny odpowiednik VHCP. Konta, bany, moderacja live, triggery oraz zarzadzanie Lua przez WWW wymagaja dalszych modulow.

Opis aplikacji i rozroznienie jej wariantow:
[Panel Direct Connect](https://github.com/Hublist-pl/Panel-Direct-Connect-Demo).

## Wymagania

- PHP 8.1+ z PDO MySQL, cURL, DOM, JSON, OpenSSL, BZip2, Fileinfo i iconv.
- MySQL 5.7+ lub MariaDB 10.3+.
- Apache z obsluga `.htaccess` jest zalecany.
- HTTPS; cron oraz polaczenia wychodzace TCP/HTTPS dla pomiarow i feedow.
- Dla ADC/ADCS: PHP Hash z algorytmem `tiger192,3`.

Composer nie jest wymagany.

## Nowa instalacja

1. Pobierz repozytorium i wgraj pliki strony, wlaczajac ukryty `.htaccess`, `assets` oraz **caly `content-pages`**.
2. Utworz pusta baze i osobne konto bazy z wymaganymi uprawnieniami. Wlacz HTTPS.
3. Otworz `setup.php` w swojej domenie. Podaj dane bazy i ustaw silne haslo administratora, co najmniej 14 znakow.
4. Zaloguj sie przez `admin.php`, sprawdz ustawienia i tresci.
5. Usun `setup.php` z publicznego serwera. Chron `config.php`, kopie bazy i dane uzytkownikow; nie wysylaj ich do GitHuba.
6. Wybierz pinger WWW lub sparowany Windows. Przelaczniki sa niezalezne; nie wlaczaj obu bez swiadomej konfiguracji.

Zachowaj ochronne pliki `.htaccess` w podkatalogach `uploads`. Katalogi musza miec uprawnienia wymagane przez wybrane funkcje, bez nadawania wszystkim pelnego dostepu.

### Obowiazkowe tresci CMS

Nie pomijaj `content-pages/program` ani obrazow. Brak plikow artykulow moze przerwac inicjalizacje CMS i spowodowac HTTP 500 rowniez na stronach logowania, hostingu i API. W tym przypadku ponowna instalacja bazy nie naprawi brakujacych plikow.

## Aktualizacja dzialajacej strony

1. Wykonaj kopie plikow i bazy. Zaplanuj okno serwisowe i rozlicz zadania workera.
2. Wgraj zgodny komplet plikow WWW oraz tresci CMS; zachowaj produkcyjny `config.php`, sekrety, obrazy uzytkownikow i inne dane.
3. Przeczytaj [instrukcje WinVerliHub i WinVerliAdmin](WINVERLI_ORDERS.md). Zmiany starszych schematow wymagaja kontroli i swiadomego wdrozenia SQL; samo skopiowanie PHP nie wykonuje wszystkich migracji.
4. Przejscie z juz dzialajacego WinVerliAdmin 565 na katalog konfiguracji 566 nie wymaga nowych tabel ani ALTER TABLE. Nie dotyczy to nowej instalacji calego modulu.
5. Sprawdz logowanie, CMS, katalog, hosting i odpowiedzi API. Aktualizacja kodu moze uruchomic migracje tresci opisane w instrukcji, takze nadpisujace wskazane artykuly.

Nie uruchamiaj `setup.php` ponownie na produkcyjnej bazie, aby naprawic aktualizacje plikow.

## Strona WWW a serwer Windows

Strona uzywa **wlasnej bazy SQL**. Huby WinVerliHub korzystaja z oddzielnych baz i kont MySQL/MariaDB na serwerze Windows, np. w XAMPP. Strona komunikuje sie z workerem przez HTTPS/API, a nie przez publicznie otwarte MySQL.

Worker wymaga osobnego skonfigurowania, parowania i zgodnej prywatnej aplikacji Windows. Dziala podczas pracy panelu; nie jest usluga Windows. Nie udostepniaj portu MySQL w Internecie. Status zamowienia `awaiting_access` nie dowodzi dostepnosci huba z zewnatrz ani poprawnego logowania.

Opcjonalna izolacja kontami Windows i ACL nie jest maszyna wirtualna ani pelnym sandboxem. Publiczny upload Lua pozostaje niedostepny.

## Pobieranie dem

Dokumentacja dem i faktycznie dostepne wydania sa w
[Panel-Direct-Connect-Demo](https://github.com/Hublist-pl/Panel-Direct-Connect-Demo/releases).
Repozytorium WWW nie zawiera ZIP-ow programow ani prywatnych instalatorow. Skrypty pobierania i aktualizacji demo wymagaja osobno przygotowanych paczek oraz zgodnych manifestow; nie uzupelniaj ich plikami pelnej wersji.

## Licencje

Kod witryny: [MIT](LICENSE), z zachowaniem oryginalnego autorstwa.
Lucide: [ISC](THIRD_PARTY_NOTICES.md).
Ikony i materialy zewnetrzne zachowuja wlasne prawa i oznaczenia:
[przypisania ikon](assets/software-icons/ATTRIBUTION.txt).
Licencja witryny nie nadaje dodatkowych praw do aplikacji Windows ani wszystkich zewnetrznych znakow graficznych.
