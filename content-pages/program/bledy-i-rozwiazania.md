# Błędy projektu: przyczyny, poprawki i otwarte sprawy

Ten rejestr zbiera znane problemy z całej udokumentowanej historii Hublist.pl i aplikacji Panel Direct Connect — od serwera huba, protokołów i REG, przez pinger i katalog WWW, po klienta DC, transfery, testy i wydania. Każdy wpis podaje objaw, przyczynę, miejsce wystąpienia, poprawkę oraz to, co rzeczywiście potwierdzono. To rejestr problemów zapisanych w dzienniku prac i checkpointach, nie twierdzenie, że znamy błędy, których nigdy nie zarejestrowano. Dane dostępowe, tokeny i prywatne informacje nie są tu publikowane.

## Jak czytać statusy

- **Rozwiązane i sprawdzone** — poprawkę pokryto testem lub odtworzono poprawne zachowanie w kontrolowanym środowisku.
- **Poprawione lokalnie; wdrożenie do potwierdzenia** — zmiana jest w plikach projektu, ale nie ma dowodu, że działa już na hostingu lub u wszystkich użytkowników.
- **Otwarte / wymaga testu zewnętrznego** — potrzebna jest zmiana konfiguracji, dostęp do niezależnej sieci albo test na rzeczywistym hubie/kliencie.

## Rejestry według obszaru
Ten artykuł pozostaje indeksem najważniejszych incydentów całego projektu. Szczegóły pogrupowano w osobnych artykułach, żeby łatwiej znaleźć i aktualizować problemy:
- [Pinger, harmonogram, API i katalog](/article.php?slug=panel-bledy-pinger)
- [Klient DC, handshake i transfery P2P](/article.php?slug=panel-bledy-klient-dc)
- [DcHubList, REG i boty](/article.php?slug=panel-bledy-dchub)
- [Zapora Windows, router i dostęp z Internetu](/article.php?slug=panel-bledy-zapora)

Każdy rejestr rozróżnia testy lokalne od wdrożenia i prób wymagających zewnętrznego huba lub sieci. Nie podajemy danych logowania, tokenów ani prywatnych adresów.

## Uzupełnienie 4 grudnia 2026 — uruchamianie WinVerliHub i wdrożenie strony

Poniższy rejestr obejmuje incydenty z etapów przygotowania schematu, konfiguracji, parowania, odzyskiwania workera, instalacji pierwszego huba, przebudowy menu, zdjęć i rozszerzenia formularza. Stan pochodzi z zapisanych etapów pracy oraz późniejszych potwierdzeń użytkownika. Nie mylimy WinVerliHub z osadzonym HublistDcHub/PtokaX ani zamówień huba z dzierżawami pingera.

### Formularz zgłaszał jednocześnie brak schematu i konfiguracji

**Objaw:** „brak schematu lub połączenia z bazą” oraz „worker lub adres serwera huba nie jest skonfigurowany”.

**Ustalenie:** w wybranej bazie istniała tabela users, ale brakowało ośmiu tabel początkowego schematu WinVerliHub. Sprawdzono zgodny typ users.id. Generatory schematów tylko wypisują SQL — wgranie PHP nie tworzy tych tabel. Brak parametrów workera był odrębnym warunkiem niedostępności.

**Działanie:** po kopii i zatwierdzeniu administrator utworzył tabele tożsamości, kluczy, próśb parowania, limitów parowania, limitów zamówień, zamówień, poświadczeń i zużytych claimów. Zapytanie odczytowe potwierdziło wszystkie osiem. Następnie skonfigurowano i zatwierdzono parowanie.

**Status:** początkowy schemat i parowanie potwierdzone. Późniejsze funkcje wymagały dodatkowych tabel; ten sukces nie potwierdza ich automatycznego utworzenia.

### Edycja konfiguracji przerwała działanie strony

**Objaw i przyczyna:** podczas ręcznej edycji config.php zabrakło zamknięcia tablicy PHP.

**Działanie i status:** użytkownik poprawił składnię, po czym strona wróciła. Nie była to awaria silnika huba ani dowód uszkodzenia bazy. Przed kolejną podmianą konfiguracji trzeba mieć kopię i sprawdzić składnię; nie przesyłać jej zawartości do dziennika.

### Dane dostępowe zostały ujawnione podczas diagnostyki

**Problem:** konfiguracja z sekretami została udostępniona w rozmowie. Samego ukrycia późniejszego widoku nie można traktować jako unieważnienia sekretów.

**Działanie i status:** wymieniono oba tokeny Bearer strony i panelu; późniejsze sprawdzenie parowania działało. Zmianę hasła bazy użytkownik pozostawił do samodzielnego wykonania; brak potwierdzenia jej zakończenia. Nie zapisujemy wartości ani kopii konfiguracji w publicznych artykułach. Kopie plików i bazy nadal wymagają ochrony.

### Parowanie wygasło przed zatwierdzeniem

**Objaw:** administrator nie zdążył zatwierdzić prośby w jej okresie ważności.

**Działanie:** dodano „Ponów wygasłe parowanie”. Mechanizm sprawdza potwierdzone wygaśnięcie i pełny inventory serwera, zachowuje lokalny klucz i wymaga nowego potwierdzenia administratora. Nie ponawia niejednoznacznie wysłanej prośby.

**Weryfikacja:** testy magazynu kluczy i panelu przeszły; przygotowano build 559 i instalator. Użytkownik porównał identyfikator oraz odcisk, zatwierdził parowanie, a strona i panel potwierdziły aktywny klucz wersji 1. Dema nie zawierają workera zamówień i nie były przebudowywane dla tej funkcji.

### Konflikt portów i przekroczenie czasu zatrzymywania podczas zmiany panelu

**Objaw:** DcHub nie startował; wcześniej pojawił się timeout zatrzymywania.

**Ustalenie:** użytkownik stwierdził, że nadal działał WinVerliHub uruchomiony ze starszej wersji panelu. Nie ustalono niezależnie jednej pewnej przyczyny wcześniejszego timeoutu.

**Działanie i status:** po uporządkowaniu uruchomionych instancji użytkownik potwierdził działanie DcHub i połączenie. Nie zmieniano jego kodu w celu tej naprawy. Nowe panele mają blokadę wspólnej listy instancji, ale starsze aplikacje jej nie przestrzegają — nie uruchamiać ich równolegle.

### Worker był zablokowany mimo pustej kolejki zamówień

**Objaw:** po automatycznej próbie pobrania panel wymagał rekoncyliacji; lokalnie istniał PendingOrder. Odczyt bazy pokazał wtedy zero zamówień i zero zużytych claimów.

**Ustalenie:** worker zapisywał zamiar przed żądaniem HTTP. Wyłączone API zwracało 503, a błąd transportu pozostawiał trwały marker. Było to prawdopodobne wyjaśnienie incydentu, nie dowód rozstrzygający wszystkie żądania w locie. Same zera w tabelach nie uzasadniały usunięcia markera.

**Działanie:** dodano availability przed zapisem zamiaru oraz podpisane, idempotentne anulowanie wyłącznie nieodebranego claimu. Serwer atomowo rezerwuje jego ID i zapisuje anulowanie, aby opóźnione żądanie nie zostało później wykonane. Właściwy niejednoznaczny claim nadal blokuje worker.

**Weryfikacja:** testy API, podpisów, magazynu i parowania oraz wyścigu claim/anulowanie na osobnej MariaDB przeszły. Po wdrożeniu tabeli anulowań i plików PHP użytkownik uruchomił build 560, użył przycisku sprawdzenia/anulowania i otrzymał potwierdzenie. Panel rozliczył blokadę, a ponowna kontrola potwierdziła aktywny klucz. Nie resetowano magazynu ani nie instalowano ponownie huba.

### Niewłaściwy adres karty i mylenie nasłuchu z adresem dla klientów

**Problem:** początkowo podany adres karty zawierał literówkę. Lokalna karta i adres udostępniany klientom z Internetu mają różne role.

**Działanie:** po sprawdzeniu interfejsów użytkownik potwierdził właściwy lokalny IPv4. Dodano pole „Adres IPv4 karty”; worker rezerwuje port na tym adresie, a instalator zapisuje i odczytuje listen_ip przed uruchomieniem. Niedostępny lokalny adres powoduje jawny błąd przed claimem. Puste pole zachowuje nasłuch na wszystkich interfejsach.

**Weryfikacja:** testy zapisu, listenera loopback i instalacji na osobnej MariaDB; build 561. Użytkownik potwierdził start pierwszego huba, przekierowanie portu oraz połączenie i logowanie. Nie potwierdzono niezależnie, że próba pochodziła spoza sieci ani że była logowaniem master. Nie zmieniano routera; istniejące huby nie są automatycznie rekonfigurowane.

### Formularz nie dołączał biblioteki bezpiecznych zamówień

**Przyczyna i działanie:** w winverli_orders.php brakowało dołączenia winverli_orders_secure_lib.php. Uzupełniono zależność, przetestowano poprawkę, a użytkownik wgrał ją na hosting.

**Status:** naprawa wdrożona według potwierdzenia użytkownika. Formularz, biblioteki, API i schemat muszą pozostać spójne; sam plik formularza nie jest kompletnym modułem zamówień.

### HTTP 500 po wejściu administratora jako użytkownik

**Objaw:** po potwierdzeniu impersonacji strona konta zwracała HTTP 500.

**Dowód:** log wskazał Unknown column 'public_avatar' in 'SELECT' przy odczycie profilu przez account.php. Brak kolumny potwierdzono w strukturze member_public_profiles. Nie ustalono, dlaczego wcześniejsza automatyczna migracja nie zaszła; nie przedstawiamy przypuszczenia o wersji common.php jako faktu.

**Działanie:** po kopii i osobnej zgodzie użytkownik dodał public_avatar jako TINYINT(1) NOT NULL DEFAULT 0. Zweryfikowano typ i domyślną prywatność.

**Status:** użytkownik potwierdził poprawne otwarcie konta. Nie jest to pełny test wszystkich operacji impersonacji ani publikacji i cofnięcia zgody na zdjęcie. Nie powtarzać ALTER dla istniejącej kolumny.

### HTTP 503 API po rozszerzeniu konfiguracji zamówień

**Objaw:** panel 563 raportował odrzucenie żądania HTTP 503, a strona listy hubów zgłaszała brak schematu.

**Dowód:** log zawierał WinVerliHub order configuration schema unavailable. Sam komunikat mógł oznaczać różne błędy zapytania; dopiero struktura bazy potwierdziła brak winverli_order_configuration. Sprawdzono winverli_orders.id: BIGINT UNSIGNED, PRIMARY oraz InnoDB.

**Działanie:** po zatrzymaniu workera i zgodzie użytkownik utworzył tabelę konfiguracji z kluczem obcym do zamówienia. phpMyAdmin potwierdził powodzenie; „empty result set” przy CREATE TABLE nie oznacza błędu.

**Status:** komunikat strony zniknął, a kolejny zrzut panelu 563 pokazał gotowość workera i brak oczekujących zamówień. Nie ponawiano instalacji. Stary order-1 był zatrzymany, ponieważ użytkownik go nie włączał; to odrębny stan od dostępności API.

### Przeszkody narzędziowe podczas obsługi phpMyAdmin, testów i kompilacji

- Rozbudowane drzewo nawigacji phpMyAdmin obcinało odczyt dostępności przed edytorem SQL. Zmiana adresu w przeglądarce nie gwarantowała załadowania treści; wystąpiły opóźnienia i Internal error: ValueError. Zrzuty użytkownika potwierdzały widok, którego narzędzie nie odczytywało.
- Aktywność użytkownika przerywała operacje interfejsu. Przerwane wprowadzanie nie było traktowane jako wykonanie SQL. Ostatecznie użytkownik wykonywał konkretne zatwierdzone zapytania ręcznie, a wynik sprawdzano przed dalszym krokiem.
- Odczyt information_schema z DATABASE() dał początkowo pusty wynik; jawnie wskazana baza zwróciła strukturę. Nie uznano pierwszego pustego wyniku za dowód braku tabeli users.
- Polityka PowerShell blokowała skrypty kompilacji. Użytkownik świadomie zmienił ustawienie swojego konta; następna kompilacja 562 przeszła. Nie jest to błąd instalatora huba.
- Test panelu przechodził, ale jego sprzątanie zgłaszało problem z pozostawioną DLL. Tę samą próbę wykonano w kontrolowanym katalogu i usunięto konkretne pozostałości. Osobno rozróżniamy wynik testu od wyniku sprzątania.
- Występowały blokady podmiany uruchomionych EXE i archiwów. Przygotowanie nowego ZIP-a lub stagingu nie oznaczało podmiany działającej aplikacji ani przebudowania wszystkich starszych instalatorów.

**Status:** były to przeszkody diagnostyczne i środowiskowe, nie dowody uszkodzenia produkcyjnych zamówień. W tej aktualizacji dokumentacji nie wykonywano SQL, nie zatrzymywano procesów produkcyjnych i nie zmieniano ustawień systemu.

### Podmiana źródła dziennika nie aktualizowała istniejącego artykułu

**Przyczyna:** artykuły CMS są przechowywane w site_articles; początkowe INSERT IGNORE nie nadpisuje istniejącej treści po zmianie pliku Markdown.

**Działanie:** dodano jednorazową, wersjonowaną aktualizację dziennika, statusu i tego rejestru. Dotyczy tylko tytułu, opisu i treści; zachowuje kategorię i status publikacji. Przed podmianą potrzebna kopia, ponieważ treść tych trzech artykułów, również ręczna, zostanie zastąpiona.

**Granice:** wgranie plików pozostaje zadaniem operatora. Lokalny test synchronizacji nie dowodzi publikacji na hostingu. Nie zmieniono pozostałych artykułów w ramach nowego bloku synchronizacji; starsze migracje CMS mają własne znaczniki i zakres.

### Co nadal pozostaje do sprawdzenia

- Jedno kontrolowane produkcyjne zamówienie z kompletem nowych pól i obrazków; zgodność rzeczywistej konfiguracji oraz hasła master.
- TLS nowego huba i bezpieczne logowanie; w pierwszej potwierdzonej próbie hub nie miał TLS. Nie przesyłać hasła master nieszyfrowanym połączeniem.
- Port, DNS, zapora i dostępność obrazków z niezależnej sieci; adnotacja przekierowania i stan instalacji nie zastępują pomiaru.
- Zdjęcie profilu: zapis, dostęp prywatny, zgoda publiczna, cofnięcie zgody i blokada bezpośredniego pliku na hostingu.
- Potwierdzenie kompletnego wdrożenia PHP i bieżącej publikacji artykułów; nie znamy wersji każdego pliku serwera.
- Procedury backupu/odtwarzania, retencji poświadczeń, claimów i obrazków. Wygaśnięcie koperty nie jest schedulerem automatycznego czyszczenia.

## Pinger, harmonogram i statystyki

### Brak listy/statystyk po potwierdzonym handshake'u NMDC
Opcjonalnie w **Pinger → Tag pingera** można włączyć dodatkową sesję pingera w trybie klienta DC. Uruchamia się wyłącznie po pomiarze NMDC/NMDCS zakończonym online bez liczby użytkowników lub share'u; jest oddzielona od aktywnego klienta i nie wysyła zbiorczego pakietu `$GetINFO`. Wynik zależy od tego, jakie informacje hub przekazuje zwykłym klientom. Build 421 skompilowano; wymagana jest weryfikacja na żywym PtokaX.

### Ikona HubINFO ustawiona w panelu aplikacji nie pojawiła się przy zewnętrznym PtokaX
Panel HublistDcHub zapisuje adresy ikony/logo w pliku konfiguracji **wbudowanego silnika**, który wysyła je jako `$SetIcon`/`$SetLogo` po `$BotINFO`. Nie konfiguruje zewnętrznego oryginalnego PtokaX. Dla niego adres ikony należy ustawić w konfiguracji tego serwera. Na Hublist.pl pinger może uzupełnić `icon_url` z `$SetIcon` tylko dla wpisu bez ikony ustawionej ręcznie. Test integracyjny wbudowanego silnika sprawdza ramki ikony/logo; nie jest to potwierdzenie odbioru z zewnętrznego testowego PtokaX.

### Pinger rozłączał się lub API claim zgłaszało deadlock
**Objaw i przyczyna:** działający build 418 raportował połączenie z hubem bez pełnych statystyk, a API sporadycznie zwracało deadlock 1213 podczas przydzielania kolejnego huba. Wysłanie komend po `$Hello` nie odpowiadało kolejności z udanego testu PtokaX: `$GetNickList` poprzedzało własne `$MyINFO`.

**Zmiana lokalna:** pinger wysyła teraz własne `$MyINFO` przed `$GetNickList`, a API ponawia transakcję maksymalnie dwukrotnie tylko po MySQL 1205/1213. Pozostałe wyjątki nie są przechwytywane jako sukces.

**Status:** PHP lint przechodzi. Test DC kompiluje się, lecz jego przebieg zatrzymuje się później na `NullReferenceException` w `DcHubSession.Dispose()`/`TestActiveAdcRespondsToDrcm`; dlatego testy nie są zaliczone. Potrzebny jest pomiar nowym buildem na testowym PtokaX oraz wdrożenie poprawki API, zanim będzie można potwierdzić zapis statystyk w witrynie.

### PtokaX nie otrzymywał `$ValidateNick` po `$Lock`
Pinger czekał na `$Supports` wysłane przez hub, zanim wysłał `$ValidateNick`. Oryginalny PtokaX 0.5.3.0 może wysłać `$Lock` bez osobnego `$Supports`; w takim przypadku handshake zatrzymywał się przed logowaniem i pobraniem listy/statystyk. Klient wysyła teraz `$ValidateNick` bezpośrednio po odpowiedzi na `$Lock`, z ochroną przed powtórzeniem. Potwierdzono na testowym PtokaX `77.163.100.147:4112`: `$Hello`, `$NickList`, `$MyINFO`, `$OpList` i `$HubINFO` odebrane. Test protokołu DC przeszedł 240 asercji. Pełny test huba pozostaje niezaliczony z powodu niezależnego błędu dynamicznej rejestracji bota Aktualności. Pełny build 418 i Demo 419 powstały lokalnie; katalog instalatora 418 jest gotowy, ale ZIP nie powstał z powodu blokady pliku runtime Python. Instalacja oraz wdrożenie wymagają osobnego działania.

## Aktualizacja 15 listopada 2026 — skrypty Lua i widoczność Trivia
Wersja huba zwracana przez `+stats` i wersja tagów botów pochodzą ze wspólnego źródła. Użytkownik potwierdził działający hub `HublistDcHub v600`, więc wspólną wersję w źródle ustawiono na `600`; po przebudowaniu aplikacji ten sam numer trafia do silnika i do skryptów zarządzanych. Nowe instalacje otrzymują aktualny filtr treści i Trivia. Szczegóły: [DcHubList, REG i boty](/article.php?slug=panel-bledy-dchub).

### Boty huba były pokazywane bez znanego tagu klienta

**Objaw:** boty silnika lub skryptów mogły pojawiać się na liście użytkowników bez nazwy klienta i wersji. W ADC bot przekazywał całą wartość tagu w polu `AP`, zamiast rozdzielać nazwę programu i wersję.

**Poprawka:** ustalono oficjalną identyfikację `HublistDcHub V:563,M:A,H:0/0/0,S:0`; NMDC share, ADC `SS` i liczbę slotów `SL` mają wartość 0. ADC przekazuje nazwę w `APHublistDcHub`, wersję w `VE563`; wersja silnika w `IINF` i komunikatach to `HublistDcHub v563`. Ten sam NMDC tag dopisano do opisów botów filtra treści, Aktualności, Trivia i Ollama. Pinger zapisuje tag jako klient `HublistDcHub` i wersję `563`.

**Status:** testy klienta DC przeszły 240 asercji, a testy protokołu huba potwierdzają ramki NMDC/ADC. Pełny test huba zatrzymuje się później na wyjątku Lua `chunk:182: nil`. Dokumentacja PtokaX wskazuje, że opis `RegBot` jest wysyłany w MyINFO; nadal trzeba potwierdzić tagi na żywym hubie i w statystykach Hublist.pl. Pełna wersja (build 390) i demo (build 391) są skompilowane. Nie zakładaj, że zmiana lokalnego kodu automatycznie aktualizuje działające instalacje.

### PtokaX rozłączał pingera przed odebraniem listy użytkowników

**Objaw:** na testowym hubie #406 PtokaX pokazywał `$Version`, `$GetNickList`, `$MyINFO` i `$BotINFO`, po czym usuwał pingera. Zmiana deklarowanego udziału pingera na `$0$` nie zapobiegła rozłączeniu; nie ma dowodu, że hub miał limit share’u lub slotów.

**Przyczyna i poprawka:** w kliencie NMDC timeout pojedynczego odczytu ramki kończył odczyt całego strumienia, mimo że ogólny czas sesji jeszcze trwał. Teraz klient kontynuuje oczekiwanie po takim timeoutcie do upływu deadline'u; share w `$MyINFO` ponownie pochodzi z profilu, aby nie fałszować deklaracji i móc raportować pełne udziały. Weryfikacja obejmuje 237 asercji testów protokołu DC.

**Status:** poprawione lokalnie i skompilowane w buildzie 386. Log z PtokaX nie pokazuje jego odpowiedzi ani przyczyny usunięcia; dlatego poprawka nie jest jeszcze potwierdzona na żywo. Po teście sprawdź, czy pojawia się `$NickList`, czy klient żąda `$GetINFO` i czy docierają `$MyINFO` innych użytkowników. Jeśli nadal następuje rozłączenie, potrzebny jest log diagnostyczny klienta wraz z logiem skryptu/serwera PtokaX. Zobacz też [artykuł o historii prac](/article.php?slug=panel-program-historia).

### Przycisk „Aktualizuj tag” był niewidoczny w zakładce pingera

**Objaw i przyczyna:** mimo obecności przycisku w buildzie 228 nie był widoczny w zakładce **Pinger → Tag pingera**. Panel układu nie dopasowywał wysokości do wszystkich wierszy i mógł obcinać dolny wiersz.

**Rozwiązanie i status:** układ otrzymał automatyczne dopasowanie rozmiaru, a zakładka — przewijanie. Poprawkę skompilowano w buildzie 229; `test-hub-server.ps1` przeszedł z 598 asercjami. **Działająca aplikacja nadal używa builda 228; widoczność poprawki wymaga zainstalowania builda 229 i ponownego uruchomienia.**

### Bot Aktualności nie pobierał The Register (HTTP 302)

**Objaw i przyczyna:** w logu pojawiał się komunikat „Kanał RSS zwrócił HTTP 302”; źródłowy adres The Register przekierowuje do API, a klient kanałów nie podążał za przekierowaniem.

**Powiązanie:** bot RSS wbudowanego DcHubList; szczegóły opisano w [rejestrze błędów DcHubList](/article.php?slug=panel-bledy-dchub).

**Rozwiązanie i status:** domyślny i aktywny adres zmieniono na końcowy endpoint API, a klient otrzymał bezpieczną obsługę ograniczonych przekierowań wyłącznie do HTTPS na porcie 443. Kanał zwraca HTTP 200 i poprawny XML. Testy lokalne przeszły, a poprawka jest skompilowana w buildzie 228; **wdrożenie aplikacji na działającym hubie pozostaje do potwierdzenia**.

### Wynik pomiaru docierał do huba, ale zapis API kończył się błędem

**Objaw i przyczyna:** pomiar połączenia z hubem mógł się udać, lecz zapis wyniku zwracał HTTP 500. Log serwera wskazał, że akcja `result` przekazywała `null` do funkcji odczytującej opcjonalny reklamowany port.

**Powiązanie:** API pingera, `common.php`, `pinger_api.php`; problem zapisu był odrębny od połączenia TCP i handshake'u huba.

**Rozwiązanie i status:** funkcja została zabezpieczona na brak opcjonalnego adresu, dodano test regresyjny, poprawiono również migrację starszej tabeli dzierżaw, której brakowało kolumny `queued_at`. Poprawka przeszła lint PHP. **Poprawione lokalnie; wdrożenie i test na produkcyjnej bazie trzeba potwierdzić.**

### Nieudany pomiar zerował wcześniej zebrane statystyki

**Objaw i przyczyna:** błąd połączenia albo późniejszy timeout był zapisywany jako 0 użytkowników, 0 share i 0 operatorów. Zero wyglądało jak prawidłowy pomiar, więc zastępowało ostatnie znane dane.

**Powiązanie:** zapis historii pomiarów i widoki katalogu.

**Rozwiązanie i status:** nieobecne metryki offline są reprezentowane jako `NULL`, a zapis nieudanego pomiaru nie nadpisuje ostatnich statystyk huba. Historia odróżnia „brak odczytu” od rzeczywistego zera. **Zmiana lokalna przeszła lint i test funkcji wartości; pełny test zapisu na bazie produkcyjnej nie został wykonany.**

### Dodatkowe metadane lub nieudane logowanie blokowały widoczność pomiaru

**Objaw i przyczyna:** niektóre ścieżki wymagały danych HubINFO/IINF, listy użytkowników albo pełnego logowania, mimo że główny endpoint odpowiadał. Dodatkowy port czy deklaracja protokołu mogły też odciągnąć pomiar od hosta i portu zgłoszonych do katalogu.

**Powiązanie:** pinger PHP, pinger Windows, parsery NMDC/ADC i zapisywanie endpointów.

**Rozwiązanie i status:** wynik online opiera się na handshake'u głównego, skonfigurowanego endpointu. Dane użytkowników/share i informacje o oprogramowaniu są dodatkowymi metrykami; brak tych danych nie powinien sam zmieniać działającego huba w offline. Automatyczna próba innego wariantu protokołu pozostaje na tym samym zapisanym hoście i porcie — nie skanuje innych portów. Pusty NMDC `NickList` oznacza poprawne zero użytkowników. **Testy lokalne i protokołowe istnieją; pełna macierz rzeczywistych hubsoftów nadal wymaga testów.**

### Właścicielski pinger nie docierał do huba wskazanego przez nazwę hosta

**Objaw i przyczyna:** DNS lub plik `hosts` mógł rozwiązać domenę do prywatnego adresu, a pinger traktował ją jak publiczne zgłoszenie i odrzucał. W innych przypadkach reklamowane dane huba mogły podmienić port źródłowy.

**Powiązanie:** rozwiązywanie nazw, prywatne huby właściciela, API claimów i endpoint główny.

**Rozwiązanie i status:** pinger Windows może użyć prywatnego adresu rozwiązanego dla huba przypisanego do sparowanego właściciela; wyjątek nie daje ogólnego dostępu prywatnym adresom dla publicznych wpisów. Główny port pozostaje portem zgłoszonym. Błąd pobrania kraju nie blokuje samego zgłoszenia. **Poprawki przeszły testy lokalne; publiczny DNS, sieć właściciela i produkcyjny endpoint wymagają oddzielnej weryfikacji.**

### Kolejka pomiarów opóźniała ręczne pingi

**Objaw i przyczyna:** ręczne sprawdzenie mogło czekać za kolejką, a długie przetwarzanie i ponowne próby utrudniały przewidywanie momentu pomiaru. Dodatkowo cron strony i aplikacja Windows mogły próbować mierzyć te same huby.

**Powiązanie:** wcześniejsza kolejka `hub_ping_queue`, panel administratora/właściciela, pinger Windows, API oraz cron WWW.

**Rozwiązanie i status:** kolejka zleceń pomiarowych została usunięta. Automatyczne pingi wyznacza interwał, a kliknięcie huba uruchamia pomiar bezpośrednio. Lease pozostał wyłącznie blokadą współbieżności dla tego samego huba — nie przechowuje kolejki. Zakładka „Do sprawdzenia” jest podglądem hubów z wymagalnym terminem, a nie kolejką FIFO: usunięcie pojedynczego wpisu lub wyczyszczenie listy zapisuje wykluczenie dla sparowanej aplikacji Windows. Wykluczone huby można przywrócić; wpisy w katalogu i pomiary WWW pozostają bez zmian. Nie należy przywracać logiki priorytetów ani oczekiwania w kolejce. Współpraca aplikacji Windows z cronem i jej zachowanie na produkcji wymagają sprawdzenia po wdrożeniu; wcześniejsze testy kolejki opisują historyczny stan, nie obecne działanie.

### Długi pomiar jednego huba blokował sprawdzanie pozostałych

**Objaw i przyczyna:** `WorkerLoop` czekał na zakończenie jednego pełnego pomiaru przed pobraniem następnego huba. Dodatkowo `HubPingClient` trzymał wspólną blokadę podczas całej komunikacji sieciowej, więc równoległe wywołania również czekały na siebie. Timeouty, ponowienia i sprawdzanie endpointów mogły przez to opóźniać aktualizację innych hubów.

**Miejsce i poprawka:** `desktop-pinger/HublistPinger.cs`. Blokadę sieciową rozdzielono per endpoint, a harmonogram uruchamia do czterech workerów; każdy pobiera własną dzierżawę z API. Ograniczenie współbieżności zapobiega nieograniczonemu mnożeniu połączeń.

**Status:** build lokalny 189 skompilował się. Automatyczne pomiary na produkcyjnej aplikacji i serwerze wymagają aktualizacji aplikacji oraz sprawdzenia po jej uruchomieniu. Testy klienta DC nie zakończyły się pełnym PASS w dwóch próbach, zatrzymując się na testach ADC w plikach `DcHubSession`; nie potwierdzają ani nie obalają zmiany harmonogramu.

### Duplikaty tego samego endpointu mogły zajmować wszystkie workery

**Objaw i przyczyna:** kilka wpisów katalogu z tym samym hostem i portem mogło dostać osobne dzierżawy API. Klient Windows serializuje połączenia do tego samego endpointu, więc równoległe workery mogły czekać na tę samą blokadę zamiast pobierać inne huby. Sam licznik „do sprawdzenia” nie uwzględniał wcześniej aktywnej dzierżawy innego wpisu o tym samym endpointzie.

**Miejsce i poprawka:** `pinger_api.php`. API pomija teraz hub, gdy inny hub o tym samym hostcie i porcie ma aktywną dzierżawę; liczniki gotowych pomiarów stosują tę samą regułę. Ogranicza to jałowe zajmowanie workerów bez zwiększania liczby równoległych połączeń.

**Status:** poprawka lokalna; trzeba wgrać `pinger_api.php` na hosting. Nie potwierdzono, że duplikaty endpointu były przyczyną opóźnienia konkretnego huba #355; po wdrożeniu należy obserwować, czy licznik gotowych pomiarów spada i czy odświeża się jego „Ostatni ping”.

### Trudno było ustalić, na którym etapie pinger przerywa pomiar

**Objaw i przyczyna:** sama historia wyników pokazywała stan końcowy, ale nie wyjaśniała, czy aplikacja dostała dzierżawę, rozpoczęła połączenie, zestawiła TCP/TLS, przeszła handshake, ponawiała próbę czy przerwała cykl. Przy gwałtownym zamknięciu aplikacji nie było też zdarzenia końcowego.

**Miejsce i poprawka:** `common.php`, `pinger_api.php`, `hub.php` i `desktop-pinger/HublistPinger.cs`. Dodano tabelę zdarzeń z retencją 7 dni, wysyłanie buforowanych etapów razem z wynikiem albo zgłoszonym wyjątkiem i widok na szczegółach huba ograniczony do administratora oraz zatwierdzonego właściciela.

**Status:** build Windows 192 skompilował się; lint PHP przeszedł. Zmiany lokalne wymagają wdrożenia plików WWW i aplikacji. Gdy proces lub połączenie z API zniknie bez raportu końcowego, serwis może wykryć niekompletny cykl po wygaśnięciu dzierżawy, ale nie zna dokładnej przyczyny.

### Huby, których termin pomiaru minął, trudno było pominąć

**Objaw i przyczyna:** licznik „do sprawdzenia” nie pokazywał wygodnej, szczegółowej listy gotowych wpisów ani sposobu, by wyłączyć z dalszych automatycznych przydziałów hub zapętlający ponowienia lub niepotrzebny w danej instalacji.

**Miejsce i poprawka:** aplikacja Windows ma zakładkę „Do sprawdzenia” z terminowymi wpisami, ostatnim wynikiem, komunikatem i stanem dzierżawy. Można pominąć wybrany hub albo całą bieżącą listę. API zapisuje wykluczenia per sparowany klient w `remote_pinger_exclusions`, pomija je przy automatycznym przydziale i licznikach oraz umożliwia przywrócenie z zakładki „Pominięte”.

**Granice i status:** pominięcie nie usuwa wpisu z katalogu ani nie wyłącza pingera WWW. Bieżące połączenie może się zakończyć, zanim zmiana zacznie działać. Build standardowy 194 i lint PHP przeszły; migracja bazy i działanie na hostingu nie były jeszcze sprawdzone.

### Czasy pomiarów i logów wydawały się przesunięte

**Objaw i przyczyna:** serwer, baza, API i aplikacja używały różnych domyślnych stref lub znaczników czasu bez jawnego offsetu.

**Rozwiązanie i status:** API przekazuje czasy UTC ze znacznikiem `Z`, a aplikacja pokazuje je w strefie Warszawy. Pozostawały również wpisy logów serwera, których czas wyglądał na późniejszy niż zegar lokalny; nie ustalono dla nich niezależnie, czy przyczyną jest strefa, formatowanie czy zegar hostingu. **Format czasu API został poprawiony; zgodność zegara i strefy serwera wymaga sprawdzenia.**

### Nick pingera nie mógł być ustawiony osobno dla każdego huba

**Objaw i przyczyna:** formularz edycji huba nie udostępniał pola nicku, więc hub wymagający konkretnego prefiksu/nicku nie mógł otrzymać własnego profilu pingera.

**Powiązanie:** kolumna `hubs.pinger_nick`, formularze w `admin.php`, zapis i odczyt w `pinger_api.php` oraz `pinger.php`.

**Rozwiązanie i status:** dodano pole per hub i obsługę znaków `[]`, tak aby można było zapisać np. `[Eur]Hublist-pinger`; migracja dodaje brakującą kolumnę bez kasowania hubów. Zmiany przeszły lint PHP i ukierunkowany test reguł nicku. **Zmiana jest lokalna; po wdrożeniu trzeba potwierdzić zapis/odczyt na stronie i dopiero potem dodać Silesialan.**

## Wcześniejsze etapy projektu

Poniższe wpisy uzupełniają problemy z początkowych prac nad silnikiem huba, mostkiem protokołów, rejestracją i pomiarami. Szczegóły kolejnych prób oraz numery buildów pozostają w dzienniku prac i checkpointach.

### ADC/ADCS nie współdzieliło użytkowników i czatu z DcHubList

**Objaw i przyczyna:** pierwsza implementacja działała jako osobny serwer, a nie jako dodatkowy protokół istniejącego huba. Próby mostkowania blokowały też różnice uwierzytelniania: ADC HPAS nie jest zwykłym hasłem NMDC.

**Miejsce i poprawka:** mostek ADC/ADCS został powiązany z sesjami DcHubList; dodano obsługę HPAS i przechowywanie wymaganych danych uwierzytelniania przez DPAPI. Kolejne błędy dotyczące kolejności ramek i wspólnego stanu korygowano w kodzie mostka i testach integracyjnych.

**Status:** testy potwierdziły wspólną listę i czat, a późniejszy zestaw obejmował 565 asercji, w tym logowanie ADCS. To nie jest dowód pełnej zgodności każdego klienta, transferu i hubsoftu.

### REG DcHubList odrzucał zgłoszenia lub wysyłał zły endpoint

**Objaw i przyczyna:** klucz `$Key` zgodny z upstream PtokaX zależy od locka i portu źródłowego; standardowy wariant NMDC nie wystarczał. Osobny błąd pobierał losowy port wewnętrzny loopback zamiast publicznego portu huba.

**Miejsce i poprawka:** kod rejestracji aplikacji, odpowiedź REG i integracja `!hublist`. Dopasowano walidację klucza oraz przekazywanie skonfigurowanego publicznego hosta/portu; dodano testy dla złego portu i dokładnego zgłoszonego endpointu.

**Status:** logika przeszła testy lokalne, w tym testy integracyjne. Osiągalność listenera REG z Internetu nadal zależy od DNS, routera, zapory i uruchomionej usługi.

### Pinger oznaczał hub offline mimo odpowiedzi na głównym porcie

**Objaw i przyczyna:** brak opcjonalnych metadanych, pusty NMDC `NickList`, nieudane późniejsze logowanie, timeout po częściowej odpowiedzi lub dodatkowy reklamowany port bywały traktowane jak brak głównego huba. W ADC pomijano część `IINF` albo używano niewłaściwego SID.

**Miejsce i poprawka:** parsery NMDC/ADC w pingerze PHP i Windows oraz zapis metryk. Rozdzielono status głównego handshake'u od metryk dodatkowych, poprawiono obsługę `IINF` z SID i bez niego oraz zachowywanie danych odebranych przed późniejszym timeoutem. Próby wariantów protokołu ograniczono do zapisanego hosta i portu.

**Status:** przypadki brzegowe mają testy parsera i integracyjne; rzeczywiste hubsofty nadal wymagają osobnych testów. Odmowa TCP, DNS i brak odpowiedzi nie są sukcesem i trzeba je diagnozować jako dostępność endpointu.

### PingerDC zgłaszał share 0 i hub go odrzucał

**Objaw i przyczyna:** klient przedstawiał pusty profil share mimo skonfigurowanych plików, a niektóre huby odrzucały go. Początkowa implementacja deklarowała rozmiar, lecz nie zapewniała jeszcze list plików ani pełnej ścieżki P2P.

**Miejsce i poprawka:** indeks share i deklaracje NMDC/ADC klienta DC. Sumę rozmiarów powiązano z jawnie wybranymi folderami, dodano trwały indeks TTH, obsługę list plików, wyszukiwania i wybranych transferów.

**Status:** indeks i symulowane ścieżki mają testy. Poprawna deklaracja share nie gwarantuje połączenia zwrotnego ani udanego transferu; rzeczywisty transfer z niezależnym peerem pozostaje wymaganym testem.

### Handshake NMDC i deklaracje rozszerzeń powodowały rozłączenia

**Objaw i przyczyna:** błędna kolejność ramek, kodowanie bajtowego klucza jako UTF-8 lub deklarowanie nieobsługiwanych `$Supports` kończyły się odrzuceniem przez hub/peer albo fałszywym rozpoznaniem klienta jako uszkodzonego bota.

**Miejsce i poprawka:** handshake w pingerze i kliencie DC oraz obsługa P2P; poprawiono kolejność, kodowanie bajtowe i listę faktycznie obsługiwanych rozszerzeń. Dodano testy symulowanych hubów i peerów.

**Status:** testy lokalne przeszły. Połączenie TCP z hubem i pozytywny test loopback nie zastępują próby z niezależnym klientem przez rzeczywistą sieć.

### Testy i wydania mogły dawać mylący wynik

**Objaw i przyczyna:** pełny zestaw PHP zatrzymywał się na wcześniejszej asercji rozpoznawania oprogramowania. W osobnej zmianie kompilator C# wykrył użycie `await` w niedozwolonym kontekście `catch`; poprawiono ścieżkę asynchroniczną, a build 188 zakończył się pomyślnie. Test C# potrafił też użyć błędnego zapisu znaku sterującego, a uruchomiony plik mógł blokować kopiowanie paczki lub ZIP.

**Miejsce i poprawka:** `pinger_protocols.php`, skrypty testowe/buildowe i proces pakowania. Wybrane regresje uruchamiano oddzielnie, a dziennik zapisywał rzeczywisty status kompilacji, testu i pakowania; błędu pakowania nie uznawano za poprawnie wydany artefakt.

**Status:** nie wszystkie znane problemy testowe są zamknięte. Pełny test zatrzymujący się przed regresją nie może być raportowany jako pełny PASS, a build lokalny nie dowodzi wdrożenia na hostingu.

## Protokoły huba i logowanie

### ADC/ADCS tworzyło osobny stan użytkowników zamiast wspólnego huba

**Objaw i przyczyna:** pierwsza implementacja ADC/ADCS działała jako osobny serwer, niezależny od silnika PtokaX, więc obecność i czat nie były wspólne z NMDC/NMDCS. Późniejszy mostek miał też problem z uwierzytelnianiem, ponieważ ADC HPAS nie jest zwykłym hasłem NMDC.

**Rozwiązanie i status:** mostek ADC/ADCS został połączony z wewnętrznymi sesjami tego samego PtokaX. Zaimplementowano weryfikację HPAS, zarządzanie hasłami potrzebne dla ADC przez magazyn DPAPI oraz kolejność wiadomości logowania. Test integracyjny wykazał wspólną listę użytkowników i czat, a późniejszy zestaw przeszedł **565 asercji**, w tym logowanie konta przez ADCS. **To potwierdza testowane ścieżki, nie pełną zgodność każdego klienta i wszystkich funkcji ADC; wyszukiwanie, transfery i rzeczywiste scenariusze sieciowe wymagają osobnej walidacji.**

### Ramki ADC różniące się identyfikatorem sesji były pomijane

**Objaw i przyczyna:** część hubów wysyła `IINF` bez SID. Inny błąd używał losowego SID klienta zamiast SID przydzielonego w `ISID`, przez co hub mógł zamknąć sesję przed wysłaniem statystyk.

**Rozwiązanie i status:** parsery zostały dostosowane do SID otrzymanego od huba i wariantów `IINF` z SID lub bez niego; dane już odebrane są zachowywane również przy późniejszym timeoutcie. Parser używany przez pinger Windows ma testy obu wariantów. Test rzeczywisty ADCS potwierdził odczyt 46 użytkowników i share'u. **Pozostaje weryfikować zgodność z różnymi hubsoftami, a nie tylko z parserem i pojedynczym endpointem.**

### Błędne kodowanie klucza NMDC psuło handshake P2P

**Objaw i przyczyna:** bajtowy klucz NMDC zawiera znaki spoza ASCII, ale część ramek była kodowana i dekodowana jako UTF-8. Peer odrzucał klucz, mimo że hub i port były osiągalne.

**Rozwiązanie i status:** ramki klucza NMDC używają kodowania bajtowego zgodnego z protokołem; dodano regresję dla bajtów spoza ASCII. **Testy z symulowanym peerem przeszły; rzeczywisty peer z Internetu pozostaje osobnym testem.**

### Klient był błędnie rozpoznawany jako wadliwy bot

**Objaw i przyczyna:** klient pingerDC deklarował rozszerzenia NMDC, których nie obsługiwał, więc hub mógł oznaczyć go jako nieprawidłowego Pingera.

**Rozwiązanie i status:** lista `$Supports` została ograniczona do faktycznie obsługiwanej funkcji; rozszerzenia automatycznego pingera pozostały w jego własnej ścieżce. Testy klienta i huba przeszły.

## Zgłoszenia REG i widoczność katalogu

### Zgłoszenie DcHubList REG było odrzucane na walidacji klucza

**Objaw i przyczyna:** odpowiedź `$Key` zgodna z upstream PtokaX zależy od locka oraz portu źródłowego; standardowy wariant NMDC nie wystarczał.

**Rozwiązanie i status:** implementację dostosowano do formuły `$Key` upstream PtokaX i kodowania NMDC. Test obejmował poprawny klucz oraz odrzucenie klucza powstałego dla innego portu; odnotowano 579 asercji. **Lokalna rejestracja przeszła; osiągalność listenera z niezależnego Internetu nie została przez to dowiedziona.**

### `!hublist` zgłaszało wewnętrzny port zamiast adresu publicznego

**Objaw i przyczyna:** adapter DcHubList bazujący na upstream PtokaX używa losowego portu loopback do komunikacji z mostkiem. Kod zgłoszenia pobierał port silnika zamiast publicznego endpointu NMDC.

**Rozwiązanie i status:** skonfigurowany host i port publiczny są przekazywane silnikowi i używane w zgłoszeniu; test integracyjny sprawdza dokładny endpoint. **Naprawione i pokryte testem lokalnym.**

### Oczekujący hub nie był widoczny w publicznym katalogu

**Przyczyna:** zgłoszenia `pending` przechodzą moderację i z założenia nie trafiają do publicznej listy zatwierdzonych hubów.

**Rozwiązanie i status:** zmieniono czytelność zakładek i liczników w aplikacji, ale nie zniesiono moderacji. **To reguła publikacji, a nie błąd pomiaru.** Sam pomiar online nie zatwierdza automatycznie nowego zgłoszenia.

### REG nie docierał do skonfigurowanego serwera

**Objaw i przyczyna:** diagnostyka wykazała, że skonfigurowana nazwa/port rejestracji nie miały działającego listenera lub połączenie kończyło się timeoutem/odmową.

**Rozwiązanie i status:** poprawiono użycie jawnie skonfigurowanego portu i dodano prywatne raportowanie rzeczywistych wyników `!hublist`. **Otwarte po stronie infrastruktury:** trzeba uruchomić i udostępnić właściwy serwer REG; samo potwierdzenie listy adresów nie oznacza, że rejestracja doszła do skutku.

## TLS i certyfikaty

### Samopodpisany certyfikat działał, ale klient mu nie ufał

**Przyczyna:** szyfrowanie TLS nie oznacza automatycznie zaufania. Certyfikat self-signed może być ważny czasowo i zawierać poprawną nazwę, a mimo to nie mieć zaufanego łańcucha.

**Rozwiązanie i status:** dodano możliwość wygenerowania pięcioletniego samopodpisanego PFX wspólnego dla NMDCS i ADCS oraz jawne ostrzeżenia. Klient może zaakceptować tylko certyfikat spełniający kontrolę ważności i nazwy, po wyświetleniu ostrzeżenia o łańcuchu. **Certyfikat pozostaje niezaufany publicznie; test lokalnego TLS nie dowodzi dostępności portu z Internetu.**

### DNS-01 Let’s Encrypt używał niewłaściwej nazwy lub nieaktualnego tokenu

**Objaw i przyczyna:** rekord TXT trafiał pod złą nazwę lub zachowywał token z poprzedniej próby. Po kilku błędnych walidacjach Let’s Encrypt nałożył czasowy limit.

**Rozwiązanie i status:** wyjaśniono właściwy względny rekord `_acme-challenge` dla subdomeny i dodano instrukcje w aplikacji. Token jest zależny od bieżącego zamówienia; stary tokenu nie należy ponawiać. **Otwarte:** publiczny DNS musi zawierać aktualny TXT, zanim rozpocznie się kolejną walidację. Nie potwierdzono poprawnego wystawienia certyfikatu Let’s Encrypt.

### Zaufanie odciskowi certyfikatu wymagało zakończonego pomiaru

**Objaw i rozwiązanie:** administrator nie mógł przypiąć certyfikatu odczytanego podczas niedokończonego pomiaru, mimo że jego odcisk został pobrany z endpointu. Zmieniono lokalny warunek: jawne zaufanie administracyjne może dotyczyć świeżo odczytanego odcisku również bez statusu online.

**Granica bezpieczeństwa:** zatwierdzenie dotyczy odcisku odczytanego przez pinger, a nie wartości podanej przez zgłaszającego; nie zmienia globalnego zaufania TLS i nie naprawia niezgodności nazwy. **Wdrożenie zmiany na hostingu wymaga osobnego potwierdzenia.**

## Klient DC, transfery i sieć

### Połączenie z hubem działało, ale lista plików lub transfer nie

**Przyczyny:** sesja do huba nie gwarantuje połączenia peer-to-peer. Brakowało kolejnych funkcji klienta: ConnectToMe, list zdalnych plików, kolejkowania, anulowania, wznawiania i walidacji pobranych danych. Błędy kodowania klucza mogły dodatkowo przerwać połączenie zwrotne.

**Rozwiązanie i status:** dodano aktywną ścieżkę NMDC, kolejkę, anulowanie, wznowienia przez `.part` i sprawdzanie TTH, a testy symulują transfer. **Nie wszystkie tryby i protokoły są równoważne; transfer z rzeczywistym drugim klientem i niezależnej sieci nie jest potwierdzony samym testem loopback.**

### Reguła Zapory Windows nie otwierała połączeń z Internetu

**Przyczyna:** lokalny listener, Windows Firewall, zapora routera, NAT i przekierowanie portu to osobne warstwy. Otwarcie reguły na komputerze nie tworzy przekierowania na routerze.

**Rozwiązanie i status:** aplikacja odczytuje skonfigurowane porty i zarządza regułami lokalnej zapory. **Otwarte dla każdej sieci:** potwierdzić publiczny adres, regułę routera, tryb aktywny/pasywny i test z drugiego łącza. Nie diagnozować odmowy TCP jako błędu parsowania.

### Różne porty publiczne prowadziły do innych hubów

**Objaw:** lokalny hub za proxy i publiczne endpointy na tym samym adresie nie zawsze oznaczały tę samą usługę. Odpowiedź protokołu mogła pochodzić z innego huba lub innego oprogramowania.

**Rozwiązanie i status:** przed zmianą wpisu trzeba porównać dokładny host, port i handshake. **Infrastruktura i przekierowanie muszą być potwierdzone przez właściciela; nie wolno wnioskować o docelowym hubie z samej wspólnej nazwy/IP.**

## Testy, publikacja i nierozwiązane sprawy

### Testy protokołów miały wcześniejszą niepowiązaną awarię

Pełny `pinger_protocols.php` zatrzymywał się na asercji rozpoznawania sufiksu oprogramowania (m.in. „Verlihub clone”), zanim dochodził do części testów protokołów. Wybrane regresje i linty przechodziły osobno. **Do zamknięcia:** naprawić test/klasyfikację i uruchomić cały zestaw; wynik częściowego testu nie może być przedstawiany jako pełny PASS.

### Zdarzyła się awaria UI podczas natywnej inspekcji

Windows Event Log zarejestrował `System.AccessViolationException` w `comctl32.dll` podczas wcześniejszej automatycznej inspekcji interfejsu. Aplikację później uruchomiono ponownie, ale przyczyna nie została jednoznacznie ustalona. **Otwarte:** obserwować stabilność i odtwarzać wyłącznie w kontrolowanym teście; sam restart nie jest dowodem naprawy.

### Kod lokalny i hosting nie zawsze były w tej samej wersji

**Objaw i przyczyna:** poprawki PHP, API, artykułów i migracji bazy wymagały osobnego wdrożenia. Zbudowanie EXE lub paczki instalatora nie publikuje automatycznie kodu na Hublist.pl.

**Stan:** źródła i kopie strony w pakiecie instalatora można porównać sumami kontrolnymi, lecz nie są one dowodem na wersję aktualnie działającą na hostingu. **Każde wdrożenie wymaga listy plików, wykonania uploadu i testu produkcyjnego.** Użytkownik wskazał, że Pinger WWW ma być wyłączony, a pomiary ma wykonywać aplikacja Windows; ustawienie to również trzeba potwierdzić na stronie.

### Zewnętrzny feed HublistGlobal zwracał błąd

Diagnostyka zdrowia witryny wykazała HTTP 403 od jednego ze źródeł i nieaktualny czas synchronizacji. **Otwarte po stronie źródła/integracji:** sprawdzić dostępność feedu i termin synchronizacji; nie jest to dowód awarii bazy danych ani lokalnego pomiaru.

## Najważniejsze kwestie do dalszego potwierdzenia

1. Wgrać zatwierdzone pliki PHP na hosting i wykonać pomiar testowy z aplikacji Windows; potwierdzić, że wynik zapisuje się bez utraty ostatnich statystyk. Nie włączać przy tym pingera WWW, jeśli ma działać wyłącznie aplikacja.
2. Sprawdzić, czy ręczny pomiar startuje bezpośrednio, automatyczny interwał działa zgodnie z ustawieniem i wyłączony pinger WWW nie wykonuje równoległych pomiarów.
3. Przetestować nick per hub po wdrożeniu; następnie dodać Silesialan z nickiem `[Eur]Hublist-pinger`.
4. Przetestować NMDC/NMDCS/ADC/ADCS z rzeczywistymi hubami, zwłaszcza parsery ADC oraz logowanie kont, a transfer P2P sprawdzić z drugiego klienta i zewnętrznej sieci.
5. Rozwiązać dostępność serwera REG i poprawność publicznego TXT DNS przed kolejną próbą Let’s Encrypt.
6. Naprawić znaną asercję testu sufiksów, sprawdzić źródło przesunięcia czasu serwera i nadal obserwować stabilność UI po wcześniejszej awarii.

Wyniki testów opisane w tym artykule dotyczą konkretnych etapów i wersji zapisanych w dzienniku prac. Nie są gwarancją, że hosting, router, klienci DC ani wszystkie instalacje Windows zostały zaktualizowane.

## Najnowsze prace: szybki ping WWW i wdrożenia

### Pełny test protokołów nie kończy się powodzeniem

**Objaw:** uruchomienie `pinger_protocols.php` zatrzymuje się na asercji `Unrecognized software suffixes should not be misidentified` w teście rozpoznawania suffixów oprogramowania (linia 321). Nie jest to wynik testów szybkiego pingu WWW ani dowód awarii połączenia z hubem.

**Status:** przyczyna wymaga osobnej analizy i poprawki; nie raportować pełnego zestawu jako PASS. Ukierunkowane testy handshake NMDC/ADC i zakresu share 100 GB–10 TiB przeszły, podobnie jak lint zmienionych plików PHP.

### Lokalna zmiana nie była jeszcze widoczna na stronie

**Objaw i przyczyna:** weryfikacja panelu wykazała, że serwer podawał starsze pliki strony, dlatego przycisk „Pinguj WWW” nie był widoczny mimo obecności zmian lokalnie. Samo skopiowanie plików do głównego folderu projektu nie publikuje ich na hostingu.

**Wymagane pliki i status:** należy porównać i w razie potrzeby wgrać aktualne pliki WWW, w tym `admin.php`, `hub_owner.php`, `hub.php`, `hub_ping.php`, `common.php` i `index.php`. Sekcja „Najnowsze zgłoszenia” pokazuje zgłoszenia REG przez 24 godziny od utworzenia oraz szybkie pingi WWW i administratora przez 3 minuty. Zwykłe pomiary aplikacji Windows nie tworzą wpisów w tej sekcji; zgłoszenie REG oczekujące nadal wymaga decyzji moderatora. Ten sam host i port występuje najwyżej raz, z najnowszego zdarzenia. Przed uznaniem funkcji za wdrożoną trzeba sprawdzić zapis źródeł, migrację bazy, ping wszystkimi ścieżkami i deduplikację adresów.

### Brak pomiaru WWW nie powinien być mylony z działaniem aplikacji Windows

Szybki ping z przycisku w witrynie jest osobną ścieżką PHP i nie korzysta z harmonogramu pingera Windows ani z crona. Nie zmienia uprawnień użytkownika huba ani jego obecności w katalogu. Z kolei limit pięciu minut dotyczy kolejnych szybkich pomiarów tego samego huba. Test wejścia GET na endpoint chroniony metodą POST nie jest testem pomiaru — do niego potrzebny jest poprawny formularz i token CSRF.
