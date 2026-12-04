## Najnowszy stan — 4 grudnia 2026, WinVerliHub i naprawy wdrożenia

Przygotowano pełny panel Windows build 563 z przekazywaniem konfiguracji zamówienia do instalatora WinVerliHub. Formularz obejmuje nazwę, opis, temat, właściciela, kategorię, nazwy bota i OpChatu, ikonę, logo oraz opcjonalne limity użytkowników i minimalnego share. Automatyczne nowe instalacje otrzymują Plugman i Lua; istniejące huby nie są zmieniane. Worker działa tylko przy otwartym panelu, niezależnie od stanu konkretnego huba.

Izolowane testy potwierdziły zapis i pobranie konfiguracji, upload obrazków oraz rzeczywistą instalację i ogłaszanie danych przez hub na oddzielnej MariaDB. Testy nie zastępują zamówienia produkcyjnego ani próby połączenia z zewnętrznej sieci.

Na hostingu po zgodzie administratora uzupełniono brakującą kolumnę zgody na publikację zdjęcia i tabelę konfiguracji zamówień. Potwierdzono poprawne otwarcie konta, zniknięcie komunikatu o niedostępnym schemacie oraz komunikat gotowości workera bez oczekujących zamówień w panelu 563. Istniejący order-1 był zatrzymany, ponieważ użytkownik go nie uruchamiał. Nie potwierdzono tym testem jego publicznej dostępności.

Dodano również osobne widoki menu administratora z zachowaniem pozycji przewijania oraz zdjęcia profilu z domyślnie wyłączoną publikacją. Kontrola dostępu do zdjęć i migracja przeszły testy lokalne; pełny upload, publikacja i cofnięcie zgody na hostingu pozostają do sprawdzenia.

- Przed dalszą aktualizacją wykonać kopię, sprawdzić stan zamówień i zatrzymać worker; nie przerywać API podczas realizacji.
- Wgrać spójne pliki formularza, bibliotek i API oraz reguły katalogów obrazków. Zweryfikować schemat i publiczne adresy HTTPS.
- Wykonać jedno kontrolowane zamówienie, porównać ustawienia działającego huba z formularzem, sprawdzić logowanie, obrazki i połączenie z zewnątrz.
- Nie ponawiać niejednoznacznych instalacji ani nie usuwać markerów workera. Sprawdzić stan serwera i lokalnej instancji.

Szczegóły znajdują się w [dzienniku rozwoju](article.php?slug=panel-program-historia). Poniższe wpisy są historyczne, a ich numery buildów i ograniczenia dotyczą wskazanych dat.

### Zakończone etapy i siła potwierdzenia

- Pierwsze osiem tabel: istnienie potwierdzone zapytaniem odczytowym po ręcznej migracji.
- Wygasłe parowanie: lokalne testy i build 559; późniejsze zatwierdzenie aktywnego klucza potwierdzone na stronie i w aplikacji.
- Nierozstrzygnięty claim: build 560, testy podpisów i wyścigu na izolowanej bazie; użytkownik potwierdził anulowanie i rozliczenie blokady na serwerze.
- Nasłuch nowego huba: build 561 i testy loopback; użytkownik potwierdził pierwszą instalację i połączenie. Zewnętrznej sieci, master i TLS nie potwierdzono tym wynikiem.
- Hosting: zapis ustawień i adnotacji portu, odczyt availability oraz inventory sprawdzone produkcyjnie w tamtym etapie. Tabela ustawień ma pierwszeństwo przed konfiguracją plikową.
- Odzyskanie: użytkownik potwierdził wysłanie oraz zamknięcie zgłoszenia; nie resetuje ono hasła.
- Plugman/Lua: build 562, trzy izolowane huby i potwierdzona aktualizacja panelu przez użytkownika. Istniejący hub nie otrzymał automatycznie modułów.
- Rozszerzone zamówienie: build 563 i testy instalatora/konfiguracji lokalnie; produkcyjna gotowość API potwierdzona po uzupełnieniu schematu, nie pełne nowe zamówienie.
- Błędy po drodze: składnia konfiguracji, konflikt portów, wygaśnięcie parowania, trwały marker claimu, brak dołączenia biblioteki, brak kolumny profilu, brak tabeli konfiguracji oraz przeszkody phpMyAdmin/testów są opisane w [rejestrze błędów](article.php?slug=panel-program-bledy).

### Bieżąca praca i brakujące potwierdzenia

Obecnie uzupełniamy dokumentację i mechanizm publikacji trzech artykułów. Nie prowadzimy w tle instalacji huba ani testów produkcyjnych. Zmiany nie zostały automatycznie przesłane na hosting i nie przebudowują paczek Windows.

Nie potwierdzono wersji każdego pliku PHP na serwerze, pełnego cyklu nowych pól zamówienia i zdjęć, publicznego TLS oraz testu spoza sieci. Rotację tokenów potwierdzono we wcześniejszym etapie; wykonanie odłożonej, samodzielnej zmiany hasła bazy nie jest potwierdzone. Nie pokazujemy sekretów w artykułach.

Nowsze poprawki pingera i klienta z 2–3 grudnia mają testy lokalne; ograniczony test publicznego ADCS nie potwierdza całej macierzy hubów. Pełne testy transferów P2P, NAT/VPN, aktualizacji, retencji i odtwarzania pozostają oddzielnymi zadaniami.

## Stan odnotowany — 1 grudnia 2026, rozszerzenia klienta DC

Dodano lokalne pluginy Lua i ustawienia certyfikatu P2P klienta DC. Testy rozszerzeń przeszły 9 asercji, a test protokołu 307. Pełna wersja to build 469 (`v2026.12.01.190716245`), a Demo build 470 (`v2026.12.01.190735141`); odświeżono paczki Windows i pakiet instalatora z pełnym EXE. Nie uruchomiono instalatora i nie wykonano testów z rzeczywistym hubem ani peerem. Artykuły są lokalnymi źródłami CMS i ich synchronizacja wymaga wdrożenia aktualizacji strony.

Certyfikat PFX służy wyłącznie do przyjmowania szyfrowanych połączeń TLS transferu P2P; nie uwierzytelnia logowania do huba ani nie konfiguruje TLS dla wychodzących pobrań. Pluginy Lua są uruchamiane ręcznie i nie są odizolowane od uprawnień użytkownika.

## Stan odnotowany — 14 listopada 2026, poprawki Ollama i metadanych pingera

W skrypcie Lua bota Ollama dodano obsługę pojedynczego aktywnego żądania, usuwanie starej odpowiedzi przed nowym pytaniem i timeout 240 sekund, po którym kolejka jest odblokowywana komunikatem dla użytkowników. Następnie przywrócono metadane `$BotINFO` pingera: dokładny URL wyszukiwania katalogu po hoście (z `polish=1` dla polskiej listy) oraz aktualny numer kompilacji. Pełna aplikacja z tą korektą została zbudowana jako build **366** (`v2026.11.14.142655383`), a Demo jako build **367** (`v2026.11.14.142728337`). Test serwera nadal zatrzymuje się przed testami tych ścieżek na asercji `TestHubContentFilterScript` (linia 169). Działanie należy potwierdzić na hubie po uruchomieniu nowej pełnej wersji.

## Stan z 13 listopada 2026 — profile, wykresy pingera i kompilacje

Panel administratora pokazuje aktywne, zalogowane konta jako linki do profilu; rola administratora jest oznaczona. Użytkownik może samodzielnie ustawić opis, publiczny e-mail i publiczny link kontaktowy. Profil nie ujawnia danych, których właściciel nie oznaczył jako publiczne.

Statystyki huba otrzymały wykresy czasu odpowiedzi dla 13 zakresów od 1 godziny do 5 lat. Każdy punkt odpowiada zapisanemu pomiarowi, a brak odpowiedzi jest oznaczony czerwonym punktem. Retencję historii pingera zwiększono do 1826 dni; historyczne dane usunięte wcześniej po 90 dniach nie są możliwe do odzyskania. Końcowe buildy pełnej aplikacji to **339** (`v2026.11.13.151158020`), a demo **340** (`v2026.11.13.151222836`). Ich pliki EXE i ZIP-y przygotowano lokalnie. Instalator dla pełnej wersji zbudowano w `installer-package-release-20261113-1610`, a ZIP utworzono przez `tar`, ponieważ `Compress-Archive` nie mógł odczytać zablokowanego pliku `python314.zip`. Instalatora nie uruchomiono. Niezależny test klienta DC przeszedł 237 asercji, a test silnika PtokaX przeszedł start, próbę NMDC lock, zatrzymanie i ponowny start. Test hub-server zatrzymuje się na asercji Lua `TestHubContentFilterScript` przed testami protokołów. PHP CLI nie jest dostępny. Nie wdrażano plików na hosting ani na urządzenie użytkownika.

W DCHub → Użytkownicy obok flagi widoczna jest pełna nazwa kraju. Zmiany PHP i C# pozostają lokalne do czasu wgrania strony i instalacji nowej wersji aplikacji.

## Wcześniejszy stan — 13 listopada 2026, przebudowa pobieralni

Mostek ADC/ADCS buforuje teraz komunikaty informacyjne huba do czasu opublikowania własnego BINF klienta, a tekst ostrzeżenia o nieszyfrowanym połączeniu wskazuje ADC/ADCS zamiast wewnętrznego NMDC. Zmiana wspólna dla wersji pełnej i demo; kompilacja oraz testy są w toku.

Dodano nową, widoczną na górze sekcję oficjalnych wydań AirDC++, DC++ i Verlihub. Linki prowadzą do stron autorów, które wskazują aktualne wersje; numery nie są wpisane na stałe. Dotychczasowy katalog zachowano w rozwijanej sekcji „Starsze pliki i pełny katalog społeczności” razem z wyszukiwaniem, kategoriami i narzędziami administracyjnymi. Zmiana lokalna w `download.php`; nie wdrożono jej na hosting. PHP CLI nie jest dostępne, więc nie uruchomiono lintu.

## Wcześniejsza aktualizacja — skróty do detali na stronie głównej

Pięć małych, kolorowych, pikselowych ikon SVG inspirowanych estetyką Windows 98/XP prowadzących do widoków Informacje, Pomiary pingera, Użytkownicy, Statystyki huba oraz Oceny i komentarze umieszczono w pierwszej kolumnie po lewej, w jednej linii z etykietą statusu „Działa”/„Nie działa”. Grafiki są oryginalne, nie są kopiami ikon Microsoft. Zmiana jest lokalna; wdrożenia wymagają `index.php` oraz pięciu plików SVG w `assets`.

## Wcześniejsza aktualizacja — poprawka widoczności okna

Po zgłoszeniu, że po około 30 sekundach słychać dźwięk aplikacji, ale ekran logo pozostaje, zmieniono watchdog startowy. Przywraca on okno główne, pokazuje je na pasku zadań i aktywuje, a następnie zamyka ekran startowy po potwierdzeniu widoczności. Zmiana obejmuje pełny build **331** (`v2026.11.13.132155339`) i demo **332** (`v2026.11.13.132225616`); wymaga testu uruchomienia na komputerze użytkownika.

## Aktualizacja ADC/NMDC — 13 listopada 2026

Mostek ADC/ADCS przekazuje teraz klientowi komunikaty silnika PtokaX, w tym „Twoje informacje”, i zmienia widoczną nazwę wewnętrznego protokołu na ADC lub ADCS zależnie od połączenia. Wcześniejsze testy huba zatrzymały się na asercji skryptu filtra Lua przed uruchomieniem testu mostka; kompilacja aplikacji jest wykonywana niezależnie od tego testu. `adc://...:1511` pozostaje połączeniem nieszyfrowanym, a nie ADCS.

Pełną aplikację skompilowano jako build **329** (`v2026.11.13.131441967`), a demo jako build **330** (`v2026.11.13.131759717`). Odświeżono ZIP-y Windows i instalator. Pliki pozostają lokalne — nie są wdrożone na hosting ani na urządzenie użytkownika.

## Najnowszy stan — 13 listopada 2026, pełny build 324 i demo 326 przygotowane lokalnie

Rozszerzono nadzór pełnej wersji nad instalacjami demo: API zapisuje skonfigurowane porty TCP i informację o uruchomieniu huba, a karta KontrolaDemo pokazuje te dane obok IP i statusu. Demo informuje użytkownika o tym raporcie; dane są wysyłane przy heartbeat przez HTTPS. Raport pokazuje konfigurację, nie potwierdza dostępności portów z zewnątrz. Zmiana API wymaga wdrożenia `demo_api.php` i `common.php`; baza migruje się automatycznie przy kolejnym żądaniu do API.

Po potwierdzeniu, że główne okno było już dostępne z zasobnika, ale ekran startowy nadal tkwił na 95%, dodano drugi, niezależny sposób wykrywania gotowości: timer sprawdza widoczność i stan głównego okna oprócz zdarzenia `Shown`. Po wykryciu widocznego okna ekran startowy powinien zakończyć się. Najnowsze wydania to pełny build **322** i demo **323**; nadal wymagają testu na komputerze użytkownika.

Najnowsze paczki odświeżono ponownie: pełna aplikacja to build **324**, a demo build **326**. W demo pominięto odtwarzanie katalogów klienta DC i wczytywanie dużego indeksu share; nie testowano jeszcze uruchomienia instalatora ani długiego startu. Niczego nie wdrażano na komputer użytkownika ani hosting.

Szczegóły huba dzielą się na pięć widoków: informacje, pomiary, użytkowników, statystyki i oceny/komentarze. W widoku użytkowników klient jest podany przy nicku tylko wtedy, gdy hub go ujawnił. Rozszerzono zapis po stronie WWW i API; dotyczy to `hub.php`, `common.php`, `pinger.php` i `pinger_api.php`. PHP CLI nie jest dostępny, więc lint i test runtime PHP nie zostały uruchomione. Zmiany witryny nie zostały wgrane na hosting.

## Stan aplikacji przed buildem 309

Witryna ma ustawioną strefę `Europe/Warsaw`. Wyświetlane godziny i kalendarzowy dzień odwiedzin odpowiadają czasowi polskiemu, z automatycznym przejściem CET/CEST; czas w bazie pozostaje UTC. Zmiana PHP jest lokalna i wymaga wgrania `common.php` na hosting.

W zakładce **DcHub → Użytkownicy** kolumna kraju pokazuje teraz osadzoną ikonę flagi wyznaczoną z adresu IP, zamiast kodu tekstowego (np. `PL`). Jeśli adres jest nieprawidłowy albo lokalizacja nie jest dostępna, flaga pozostaje pusta; bot systemowy nie otrzymuje kraju.

Dodano ekran uruchamiania z animowanym paskiem ładowania, widocznym podczas inicjalizacji aplikacji. Zmianę skompilowano w pełnym buildzie **297**, demo **298** oraz instalatorze; nie została jeszcze wdrożona na komputerze użytkownika.

Zrzut AirDC++ ujawnił dosłownie widoczny prefiks `MS` przed wiadomościami ADC/ADCS. Usunięto go z wiadomości wychodzących w hubie, mostku PtokaX i kliencie; odbiór starszego wariantu pozostaje zgodny. Test klienta DC przeszedł 237 asercji. Zbudowano pełny build **299**, demo **300**, ZIP-y i instalator; poprawka nie została jeszcze wdrożona na komputerze użytkownika.

Uzupełniono naprawę przełącznika bota **Aktualności**: kliknięcie checkboxa natychmiast zapisuje samą flagę `enabled`, a brak pliku ustawień lub flagi `enabled=true` oznacza wyłączenie. Skrypt Lua nadal rejestruje bota na hubie, ale w stanie wyłączonym nie ogłasza aktywności, nie pobiera kolejki i niczego nie wysyła. Po ponownym włączeniu zachowana kolejka może być kontynuowana bez restartu.

Log klienta z `adc://...:1511` oznacza połączenie ADC bez TLS; nie jest to ADCS. Wykryto też błąd komunikatu powitalnego: silnik określał protokół tylko na podstawie TLS, więc ADC bez TLS opisywał jako NMDC. Poprawiono rozpoznawanie NMDC/NMDCS/ADC/ADCS z identyfikatora protokołu sesji. Zbudowano silnik, test cyklu życia PtokaX przeszedł, a następnie zbudowano pełną wersję **307**, demo **308** i instalator. Nie wykonano jeszcze próby ADC z nowym buildem na hubie użytkownika.

Treści artykułów i dziennik są zapisane lokalnie; aktualizacja plików nie oznacza ich publikacji na serwerze WWW.

## Najnowszy stan — 10 listopada 2026, build 229 przygotowany lokalnie
Naprawiono błąd RSS The Register: endpoint `www.theregister.com/headlines.atom` przekierowywał odpowiedzią HTTP 302, której pinger nie obsługiwał. Bieżąca konfiguracja RSS wskazuje już bezpośrednio działający endpoint `api.theregister.com`; aplikacja obsługuje także ograniczone, bezpieczne przekierowania HTTPS. Feed sprawdzono: HTTP 200, poprawny XML, 50 wpisów, 299 270 bajtów. Zmiana konfiguracji aktywnej nie wymaga restartu.

Skompilowano standardowy build 228 (`v2026.11.10.135824822`), SHA-256 EXE `3CAB08548BA0DE50D9B3D9867B017C6FEDDE65F91800C84375530C062384B597`. EXE i pakiet znajdują się lokalnie w `%TEMP%\PanelDirectConnect-Standard-Build`; build **nie został jeszcze zainstalowany ani uruchomiony**. Artykuły są zapisane lokalnie i wymagają osobnego wgrania na hosting.

Po zgłoszeniu braku przycisku **Aktualizuj tag** poprawiono układ zakładki, który mógł ucinać jej dolny wiersz. Build 229 (`v2026.11.10.141053627`, SHA-256 `8E4D997B4A087C343DA95D672AC14AF2D97BE240B415F22E0A0FD8283CDBE410`) jest już skompilowany i przechodzi 598 asercji testu huba. Działający proces nadal używa builda 228; build 229 wymaga podmiany plików i restartu, co może rozłączyć użytkowników.

W karcie Pinger dodano przycisk **Aktualizuj tag**: wpisane zmiany stają się aktywne dopiero po zatwierdzeniu i obejmują następne pomiary. Tag NMDC/NMDCS oraz nazwa i wersja ADC/ADCS są osobnymi ustawieniami; należy używać pól odpowiednich dla protokołu huba. `test-dc-client.ps1` przeszedł z 237 asercjami.

Skrócono osobny komunikat przy logowaniu, aby nie zajmował tak długiej linii: `HublistDcHub v... (Win10) (Czas pracy: ... / HublistDCHUB mod ...)`. Testy potwierdziły, że statystyki nadal pozostają w MOTD i `!staty`; test silnika przechodzi z 593 asercjami.

W karcie Pinger dodano lokalne ustawienia pełnego tagu NMDC/NMDCS oraz nazwy i wersji ADC/ADCS. Nadpisania są zapisywane lokalnie, działają dla pomiarów ręcznych, automatycznych i globalnych, a walidacja zachowuje tożsamość HublistPinger. `test-dc-client.ps1` przeszedł z 237 asercjami.

Pełną aplikację Windows skompilowano jako build 226 (`v2026.11.10.132638761`), SHA-256 EXE `F2FCAB5EC6CA64668DA22A84372D62BEE3AA1E318302CFB8D6C6B5E04D1492F0`. Utworzono paczkę `PanelDirectConnect-Windows.zip`. Zatrzymano poprzednią lokalną instancję, zachowano kopię zapasową EXE, zaktualizowano pliki aplikacji i uruchomiono build 226; nowy proces odpowiada i pokazuje wersję 226. Nie wdrażano aplikacji na inne komputery ani plików strony na hosting.

Bot Aktualności obsługuje do 100 kanałów RSS. Do działającej konfiguracji dodano osiem źródeł AI/IT: Hugging Face, MIT Technology Review AI, Cloudflare, Docker, GitHub Changelog, The Register, Ubuntu i AntyWeb. Aktywna lista ma 20 kanałów; sprawdzone odpowiedzi nowych źródeł zawierają poprawny XML, wpisy z tytułem i linkiem HTTPS oraz mieszczą się w limicie 512 KB. OpenAI News pominięto, bo odpowiedź przekracza limit. Nowe kanały są również w domyślnej konfiguracji builda 226.

Treści artykułów opisujących zmiany są zapisane lokalnie w plikach `content-pages/program/historia-i-funkcje.md` i `content-pages/program/status-i-dalsze-prace.md`. **Nie zostały jeszcze wgrane na hosting**; ich publikacja wymaga osobnego wdrożenia tych dwóch plików. DcHubList bazuje na kodzie upstream PtokaX; zachowujemy jego oznaczenia autorstwa i licencję.

Szybki ping WWW działa osobno od aplikacji Windows: właściciel może mierzyć swój hub, administrator dowolny. W Ustawienia → Pinger administrator może także jednorazowo sprawdzić jeden wskazany publiczny adres; test nie wysyła zapisanego hasła i nie zachowuje listy użytkowników. Jeśli adres pasuje do huba lokalnego, jego status, statystyki i historia pomiarów zostaną zaktualizowane. Szybkie pingi WWW i administratora są widoczne w zakładce Oczekujące przez 24 godziny, skąd można usunąć sam wpis pomiaru; zgłoszenie huba usuwa się osobną akcją. Na stronie głównej „Najnowsze zgłoszenia” ma osobne reguły: zgłoszenia oznaczone źródłem `reg` pozostają przez 24 godziny od utworzenia, a szybkie pingi WWW i administratora przez 3 minuty. Zwykły ping aplikacji Windows nie tworzy tam wpisu. Zgłoszenie REG nadal czeka na moderację; ping nie zatwierdza go. Host i port są deduplikowane, a szybsze/nowsze zdarzenie zastępuje starsze w widoku. Po wygaśnięciu wpis znika z sekcji, nie z katalogu ani kolejki moderacji. Zmiany PHP i migracje są lokalne i wymagają wgrania oraz testu na hostingu.

Dziennik z 6 listopada 2026 r. odnotowuje wcześniejsze wyniki 217 asercji `test-dc-client.ps1` i 502 `test-hub-server.ps1`; nowsze wyniki powyżej zastępują je dla build 195. Testy obejmują wybrane scenariusze protokołów, handshake'ów, transferów symulowanych peerów i zarządzania silnikiem DcHubList. Nie zastępują testów każdej kombinacji hubsoftu, zewnętrznego transferu P2P ani wdrożenia produkcyjnego.

Test z symulowanym peerem potwierdza konkretną ścieżkę kodu, ale nie dowodzi, że każdy hub i klient zewnętrzny zachowa się tak samo. Samo pomyślne logowanie do huba nie potwierdza pobrania pliku ani dostępności portu z Internetu.

## Najważniejsze dalsze testy
1. **Rzeczywisty transfer P2P:** użyć dwóch rzeczywistych klientów i pliku obecnego w zaindeksowanym share; sprawdzić listę plików, pobranie, hash TTH, anulowanie i wznowienie tam, gdzie jest obsługiwane. W dzienniku ostatnia próba transferu zakończyła się żądaniem pliku spoza indeksu, więc udanego pobrania rzeczywistego pliku nie uznano za potwierdzone.
2. **Sieć zewnętrzna:** przetestować tryb aktywny i pasywny, połączenia zwrotne, router/NAT, przekierowanie P2P oraz działanie z drugiego łącza. Pętla lokalna nie weryfikuje zachowania publicznego Internetu ani NAT loopback.
3. **Wiele hubów:** sprawdzić równoczesne sesje, odłączanie pojedynczej karty, czaty i oddzielne porty P2P z prawdziwymi hubami, a nie wyłącznie symulacją.
4. **Macierz protokołów i portów:** zweryfikować NMDC 411, NMDCS 1411, ADC 1511 i ADCS 1512 z ustawieniami odbiegającymi od wartości domyślnych, lokalną zaporą oraz — osobno — routerem. Testy obejmują wybrane ścieżki; nie zastępują zgodności z różnymi hubsoftami.
5. **Wdrożenie i aktualizacje:** sprawdzić instalator i świeżą aktualizację pełnej aplikacji oraz Demo, zachowanie danych użytkownika, konfiguracji PtokaX, certyfikatów i reguł zapory. Osobno potwierdzić wymagane pliki PHP i migracje bazy na kopii wdrożenia.
6. **Walidacja serwisu WWW:** lint zmienionych plików PHP przeszedł lokalnie. Nadal należy przetestować migrację `remote_pinger_exclusions` i `remote_pinger_events`, endpointy API oraz stronę na kopii MySQL/MariaDB i z cronem.
7. **Pinger i nick per hub:** po wdrożeniu sprawdzić pomiar po kliknięciu, interwał, wykluczenie i przywrócenie wpisu oraz zapis/odczyt nicku `[Eur]Hublist-pinger`; dopiero potem dodać Silesialan.
8. **Treści CMS:** przy tej aktualizacji sprawdzić, czy cztery artykuły (`panel-pinger`, `panel-program-bledy`, `panel-program-historia` i `panel-program-status`) zostały zapisane oraz są dostępne publicznie. Utrzymać zgodność treści CMS z plikami źródłowymi w `content-pages/program/` i przewodnikiem `panel_guides.php`.
9. **Szybki ping WWW:** po wgraniu sprawdzić migrację `website_quick_ping_at`, uprawnienia właściciela i administratora, limit 5 minut oraz zapis wyniku. Na stronie głównej potwierdzić ekspozycję szybkiego pingu przez 3 minuty, niezależnie od 24-godzinnego okresu zgłoszenia REG; sprawdzić też deduplikację hosta/portu i oczekiwanie zgłoszeń REG na moderację.

## Rzeczy do poprawy według wyniku testów
- Ostrzeżenie kompilatora `CS0649` dla `DcSearchResult.Protocol` zostało odnotowane w dzienniku; należy sprawdzić, czy nadal występuje w aktualnym źródle i usunąć je tylko po ustaleniu właściwego źródła wartości.
- Scenariusze zewnętrznych klientów, routerów i rzeczywistych peerów wymagają testów w kontrolowanym środowisku. Należy zapisywać wersję aplikacji, protokół, tryb sieciowy, port i wynik, nie tylko informację „działa/nie działa”.
- Status wydania trzeba ustalić na podstawie zbudowanych paczek i wdrożonych plików. Lokalny licznik buildów ani zmiana w źródłach nie dowodzą, że hosting lub komputery użytkowników zostały zaktualizowane.
- Dziennik pingera nie może podać przyczyny nagłego zamknięcia procesu, utraty zasilania ani przerwania sieci przed wysłaniem zdarzenia końcowego; pokazuje wtedy niekompletny cykl, nie zgaduje powodu.
- „Do sprawdzenia” jest listą wpisów wymagalnych według interwału, a nie kolejką FIFO. Wykluczenie z aplikacji Windows nie wstrzymuje pomiaru WWW ani aktywnego lease.
- Aktualizacja treści CMS jest niezależna od wdrożenia kodu aplikacji/API; artykuły mogą już opisywać funkcję, której kod nie został jeszcze opublikowany.

## Kryterium gotowości
Przed uznaniem kolejnej wersji za gotową powinny przejść testy automatyczne, build wariantów objętych zmianą, test aktualizacji na kopii danych oraz próba z rzeczywistym hubem i peerem. Należy również odnotować znane ograniczenia, sprawdzić licencje zależności i potwierdzić konfigurację portów na komputerze oraz routerze. Artykuł nie ogłasza wdrożenia ani pozytywnego testu produkcyjnego — to wymaga osobnego sprawdzenia.

## Rejestr błędów i diagnoz
Historyczne problemy z całego projektu, ich objawy, przyczyny, miejsca w kodzie, poprawki i otwarte sprawy zebrano w osobnej kategorii [Błędy](/articles.php?category=bledy), w artykule [Błędy projektu: przyczyny, poprawki i otwarte sprawy](/article.php?slug=panel-program-bledy). Rejestr rozróżnia testy lokalne od wdrożeń i sprawdzeń wymagających huba, hostingu lub sieci zewnętrznej.
