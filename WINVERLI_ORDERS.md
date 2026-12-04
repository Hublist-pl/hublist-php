# WinVerliHub — zamówienia i worker Windows

Kod łączy formularz zatwierdzonego użytkownika z workerem w panelu WinVerliHub: tworzy zaszyfrowane zamówienie, worker uwierzytelnia claim, instaluje osobną bazę i hub, dodaje go do panelu, uruchamia go i zgłasza wynik. `success` oznacza wyłącznie `awaiting_access`; nie potwierdza publicznej dostępności ani działania logowania. Nie istnieje status `ready`.

Przed włączeniem zamówień administrator musi zatwierdzić schematy, sekrety, host, zasady retencji, procedury odzyskiwania i test końcowy. Przeprowadzono ograniczone testy instalacji i działania huba; nie potwierdzają one niezawodności wszystkich zamówień. Błędy, niejednoznaczne claimy i wygaśnięte lease wymagają ręcznej rekoncyliacji.

## WinVerliAdmin — pierwsza wersja zarządzania

### Rozbudowa konfiguracji — katalog silnika

Nowa zakładka „Pełna konfiguracja” obejmuje katalog 325 ustawień bieżącego silnika, podzielony na dziewięć kategorii. To rozszerzenie konfiguracji, **nie zakończony odpowiednik VHCP**: zarządzanie kontami, banami, moderacją na żywo, triggerami i skryptami wymaga kolejnych modułów.

- Katalog `winverli_admin_settings.json` jest wspólny dla PHP i workera (zasób w EXE). Generator CLI `winverli_admin_settings_schema.php` odtwarza go ze źródeł silnika i przerywa przy nieznanym typie. Nie generować go na hostingu i nie edytować ręcznie.
- Worker raportuje faktycznie zapisane ustawienia; brakujących rekordów nie zastępuje wartościami domyślnymi. Raport zawiera skrót wersji katalogu i osobną rewizję ustawień. Starsze raporty z builda 565 nadal działają, ale nie odblokowują nowej zakładki do edycji.
- Właściciel zapisuje jedną kategorię zatrzymanego huba, ze świeżym raportem i zgodną rewizją. Worker ponownie sprawdza te warunki. SQL aktualizuje tylko rzeczywiście zmienione pola; kopia zachowuje poprzednie wartości. Nie uruchamia się huba automatycznie.
- Typy: tekst CP1250, bool 0/1, int32, uint32 i skończony double (kropka dziesiętna). Tekst może mieć wiele linii; siedem podstawowych pól nadal podlega wcześniejszym zasadom nazw/nicków. Zachowano limit użytkowników 1–6000 dla zmienianych limitów głównego huba i stref.
- Porty, nasłuch, TLS, ścieżki certyfikatów, kodowanie, serwery zewnętrzne oraz wybrane wspólne limity zasobów są tylko do odczytu. Właściciel huba nie uzyskuje uprawnień administratora Windows. Nie obsługujemy zmiany tych pól przez spreparowany POST.
- Limity: 4096 bajtów UTF-8 na wartość, 45000 na mapę ustawień i 60000 na cały snapshot. Większy raport kończy się jawnym błędem, nie obcięciem. Transport zarządzania ma limit 256 KiB dla koperty; dotychczasowe zamówienia zachowują 64 KiB. Istniejące kolumny TEXT wystarczają; ta rozbudowa nie wymaga ALTER TABLE.

Wdrożenie dopiero po kopii i rozliczeniu trwających operacji: aktualizować razem `winverli_admin.php`, `winverli_admin_lib.php`, `winverli_admin_api.php`, nowy `winverli_admin_settings.php` i `winverli_admin_settings.json`, a następnie zgodny worker Windows. Zachować wcześniejszy wyjątek API w `common.php`. Nie podmieniać samodzielnie PHP na starszą wersję po wdrożeniu nowego workera. Najpierw odczyt, potem kontrolowany zapis pojedynczej wartości zatrzymanego huba i porównanie drugiej instancji.

#### Aktualizacja działającego WinVerliAdmin z builda 565 do 566

Pakiet `WinVerliAdmin-WWW-build566.zip` zawiera wyłącznie pięć powyższych plików, bez dodatkowego podkatalogu. Jest aktualizacją już działającej strony, nie instalatorem całej witryny.

1. Wykonać kopię tych plików na hostingu i bazy strony. Rozliczyć bieżące operacje i wstrzymać worker na czas aktualizacji. Nie kasować dzienników ani ponownie wykonywać SQL do rozliczenia wcześniejszych operacji.
2. Rozpakować komplet pięciu plików do głównego katalogu działającej strony, obok jej `config.php`, nadpisując istniejące odpowiedniki. Nie wgrywać ZIP-a Windows do katalogu publicznego. Nie zmieniać `config.php`, sekretów, magazynów kluczy ani danych użytkowników.
3. Ten pakiet zakłada obecność działających bibliotek zamówień, parowania i hostingu, odnośnika zarządzania oraz poprawki cookies dla `winverli_admin_api.php` z wcześniejszego wdrożenia. Nie trzeba ponownie podmieniać `common.php` ani `winverli_orders.php`, jeżeli działający WinVerliAdmin z buildem 565 korzysta już z tych poprawek. Przy starszej instalacji zastosować kompletną instrukcję wdrożenia poniżej zamiast samego pakietu aktualizacyjnego.
4. Ta aktualizacja nie tworzy tabel i nie wymaga ALTER TABLE ani uruchamiania generatorów na hostingu. Nie wgrywać katalogów testów, źródeł C#, generatorów schematu ani całego projektu.
5. Osobno zaktualizować program na Windows ze standardowej paczki builda 566, po kopii i kontrolowanym zatrzymaniu. Zachować rejestr hubów, instancje, tożsamość workera i dotychczasowe parowanie; nie tworzyć nowego workera. Nie włączać izolacji rzeczywistych hubów w ramach samej podmiany plików.
6. Wznowić worker z włączonym WinVerliAdmin i w WWW zlecić „Odczyt stanu”. Dopiero nowy raport z builda 566 udostępnia edycję „Pełnej konfiguracji”; wcześniejszy raport nadal może być wyświetlany bez tej możliwości. Zapis testować na zatrzymanym hubie i porównać drugą instancję.

Testy lokalne objęły zgodność katalogu ze źródłami, typy i zakresy, blokadę pól hostingu, CP1250, dotychczasowe raporty, własność, idempotencję, rewizje, kolejkę oraz rzeczywisty odczyt wszystkich 325 ustawień i zapis/przywrócenie trzech pól na osobnej bazie MariaDB. Fixture przeglądarkowy sprawdził dwa własne huby, poprawne ID formularzy, zablokowany nasłuch, pracujący hub, starszy raport i 404 obcego ID. Powłoka/logowanie były testowe; nie potwierdza to wdrożenia na produkcji.

### Lua i SFTP — granica izolacji

Obsługiwane są dwa warianty wdrożenia strony: na własnym serwerze albo na zewnętrznym hostingu. W obu zachowujemy logiczny podział: baza SQL strony przechowuje konta, zamówienia, kolejkę i raporty, a silniki WinVerliHub korzystają z osobnych baz i kont w XAMPP na Windows. Obecna produkcyjna strona działa na zewnętrznym hostingu. Worker przenosi polecenia i wyniki przez wychodzący HTTPS/API; nie łączy się bezpośrednio z bazą strony, a strona nie łączy się z bazami hubów. Tak samo działa wariant z WWW na własnym serwerze. Ewentualny SFTP dla skryptów należy umieścić po stronie wykonującej huby, nie w katalogach strony WWW. Nie wymaga to udostępniania MySQL/XAMPP w Internecie.

SFTP może ograniczyć przesyłanie plików do katalogu danego huba, ale **nie ogranicza uprawnień uruchomionego skryptu**. Obecny moduł Lua otwiera biblioteki standardowe i udostępnia m.in. SQL, komendy huba i HTTP. Nie wolno uznać samego katalogu SFTP, blokady ścieżek uploadu ani usunięcia `io`/`os` za izolację tego modułu.

Zaimplementowano lokalny, opcjonalny etap izolacji bez VM: osobne nieadministracyjne konto wykonawcze Windows na hub, osobne ACL i konto bazy oraz limity procesu. Nie jest to jeszcze kompletny sandbox dla niezaufanych klientów. Serwer SFTP jest osobną usługą; obecność XAMPP nie oznacza jego dostępności. FTP i FTPS nie są SFTP. Konto do transferu nie może modyfikować EXE, DLL, `dbconfig`, danych uwierzytelniających ani plików sterujących workera.

#### Opcjonalna izolacja konta Windows

- Lokalny przycisk „Izolacja konta Windows” wymaga uprawnień administratora, zatrzymanego huba, kopii danych i osobnego potwierdzenia. Dotyczy instancji `instances\order-ID` lub `instances\hub-ID` w standardowym katalogu danych `%APPDATA%\HublistPinger\WinVerliHub`; nie zmienia ACL dowolnego katalogu, profilu użytkownika ani całego dysku. W DEMO jest niedostępny. Nowe zamówienia i istniejące huby nie są migrowane automatycznie.
- Wymagane są niepuste hasło administratora XAMPP oraz sprawdzone konto SQL huba z prawami tylko do własnej bazy. Chroniony profil przypina bazę i konto SQL niezależnie od metadanych instancji. Kontrola odmawia przygotowania/startu, jeśli konto wykonawcze może odczytać lub zapisać sprawdzane sekrety workera, klucze i dostępne pliki administracyjne XAMPP.
- Konto `wvh_...` ma losowe hasło zabezpieczone DPAPI CurrentUser poza katalogiem huba. Profil wymaga tej samej tożsamości Windows; skopiowanie samych plików na inne konto nie odtwarza dostępu. Przygotowanie ustawia prywatne ACL danych sterujących, prawa do własnych danych oraz tylko odczyt/wykonanie metadanych i pluginów. Wspólny runtime ma dla tego SID jawną odmowę zapisu, usuwania i zmiany uprawnień, także przy szerszych odziedziczonych prawach.
- Konto nie ma praw administratora. Przypisano odmowę logowania sieciowego, wsadowego, jako usługa i przez Remote Desktop. To konto wykonawcze, nie konto SFTP.
- Proces startuje wstrzymany na właściwym koncie, jest przypisywany do Job Object i dopiero potem wznawiany. Limit: jeden proces, 512 MiB pamięci procesu/joba, 5% CPU całego systemu, bez breakaway. Próba uruchomienia procesu potomnego jest blokowana. Zamknięcie panelu nie ma zabijać huba; limity pozostają aktywne. Zatrzymanie korzysta z eventu z kontrolowanym ACL. Ukryty proces nie dostarcza dotychczasowych danych odczytywanych z tytułu okna.
- Wymaganie izolacji jest zapisywane przed przygotowaniem konta. Brak lub błąd profilu nie powoduje powrotu do wspólnego konta. Przy błędzie po utworzeniu konta przygotowanie próbuje je wyłączyć i jawnie zgłasza także błąd wyłączenia. Profil i dostępna kopia DACL huba/runtime (`.acl-backup.json`) pozostają do ręcznej weryfikacji; nie jest to pełny rollback ani backup wszystkich wcześniejszych ACL katalogu sterującego.

Po nieudanym przygotowaniu nie usuwać flagi, profilu ani konta na próbę. Zatrzymać worker i hub, zachować profil oraz kopie, sprawdzić nazwę i SID konta, jego wyłączenie, stan bazy oraz ACL. Przywracanie ACL, usuwanie konta i ponowne przygotowanie wymagają kontrolowanej naprawy przez administratora; nie ma jeszcze automatycznej procedury odzyskania. Nie przywracać starego programu, który ignoruje wymaganie izolacji.

Za osobną zgodą użytkownika wykonano testy na dwóch tymczasowych kontach `wvt_...`, kopii runtime i osobnej bazie MariaDB nasłuchującej wyłącznie na loopback. Rzeczywiste Lua nie odczytało ani nie nadpisało plików drugiego huba i workera, nie zmieniło/usunęło własnego `dbconfig`, nie nadpisało EXE ani nie utworzyło pliku we wspólnym runtime/katalogu sterującym. Sprawdzono odmowę dostępu do bazy drugiego huba, logowanie master, bezpieczny stop oraz faktyczne limity Job Object i odmowę procesu potomnego. Zweryfikowano przypisane prawa LSA i odmowę LogonUser typów 3/4/5/8 z błędem 1385; nie wykonywano rzeczywistej sesji RDP ani SFTP. Końcowa pełna regresja konfiguracji i izolacji przeszła, a konta, katalogi i procesy testowe usunięto.

Nie zmieniono produkcyjnych kont, ACL ani instancji i nie skonfigurowano SFTP. Brakuje izolacji sieci/outbound HTTP/lokalnych usług i limitów dysku/bazy; interpreter Lua nadal udostępnia biblioteki systemowe oraz API silnika. Publiczny upload/uruchamianie Lua z WWW pozostaje niedostępny. Ten etap nie zapewnia izolacji równej VM i nie uprawnia do udostępnienia niezaufanego kodu na publicznym hostingu.

Własny panel WWW, inspirowany funkcjami VHCP, bez kopiowania jego kodu ani instalowania starego PHP 4/5. Właściciel wybiera jeden ze swoich hubów; zakładki Podsumowanie, Konfiguracja i Historia zachowują jego stałe ID. Nagłówek stale pokazuje nazwę, ID i adres. Link „Zarządzaj — WinVerliAdmin” znajduje się przy zamówieniu. Pole właściciela w konfiguracji jest opisem, nie przenosi własności zamówienia.

Zakres zatwierdzony dla tej wersji:

- odczyt stanu, start, stop i restart instancji zainstalowanej z zamówienia;
- edycja siedmiu pól tekstowych: `hub_name`, `hub_desc`, `hub_topic`, `hub_owner`, `hub_category`, `hub_security`, `opchat_name`;
- konfiguracja wyłącznie zatrzymanego huba, ze świeżym raportem i zgodną rewizją; zapis nie uruchamia huba;
- ostatnie 50 operacji wybranego huba, potwierdzenie formularza, CSRF, idempotencja i ponowne sprawdzenie własności po stronie serwera.

Pierwszy zakres rozszerzono lokalnie o opisany wyżej katalog konfiguracji. Nadal nie ma uploadu DLL/Lua, zarządzania plikami, kompletnego panelu VHCP per konto ani zmiany haseł, portów, TLS i ścieżek przez WWW. Huby bez świadomie włączonej izolacji nadal używają wspólnego konta Windows, które nie izoluje wykonywalnych pluginów między klientami. Nie wystawiać MySQL, XAMPP ani katalogów instancji do Internetu.

### Transport, stan i blokady

WWW zapisuje zadanie do osobnej kolejki. Otwarty panel Windows pobiera je wychodzącym HTTPS, wykonuje i odsyła raport. WinVerliAdmin wymaga osobnego włączenia po obu stronach; domyślnie jest wyłączony. Nie jest usługą Windows ani monitoringiem live. Otworzenie lub przeładowanie strony pokazuje ostatni raport, a nie odpytuje silnika. Raport starszy niż 10 minut nie pozwala edytować. Status procesu dotyczy rozpoznanego procesu tego panelu, nie zewnętrznego testu portu.

Każdy cykl workera sprawdza najwyżej jedno zadanie zarządzania, następnie dotychczasowe zamówienia. Działania są serializowane z lokalnym startem/stopem i instalacją; zwykłe zamknięcie panelu jest wtedy blokowane. Wyłączony albo niedostępny endpoint zarządzania nie zatrzymuje sprawdzania kolejki zamówień — panel pokazuje oddzielny błąd. Nierozstrzygnięte zamówienie nadal wymaga dotychczasowego odzyskiwania i może blokować cały worker.

Bearer zamówień uzupełnia podpis RSA-SHA256 aktywnego klucza. Podpis obejmuje domenę `winverli-admin-v1`, worker ID, wersję, losowe ID żądania, czas i SHA256 dokładnego tekstu JSON pola `payload`, oddzielone LF, bez końcowego LF. Tolerancja czasu wynosi 300 sekund. Zużyte nonce są zapisywane transakcyjnie. Odpowiedź claim zawiera jednorazowy token rozliczenia; w bazie przechowywany jest jego skrót.

Jedna nierozstrzygnięta operacja blokuje tylko dany hub. `queued` wygasa po 10 minutach; `claimed` nigdy nie jest automatycznie wydawane ponownie, nawet po awarii lub utracie odpowiedzi. Wynik `failed` także zachowuje blokadę. Inne huby mogą być obsługiwane dalej. Zmiana właściciela, cofnięcie zatwierdzenia konta albo niezgodny worker uniemożliwiają claim.

Przed skutkami ubocznymi Windows tworzy i utrwala plik `admin-journal\<worker-id>\<job-id>.json` obok rejestru hubów. Istniejący plik uniemożliwia ponowne wykonanie. Plik `.json.result` opisuje wynik lokalny, nie dowodzi dotarcia potwierdzenia do WWW. Nie usuwać dziennika ani przywracać go niezależnie od bazy strony. Ścieżka instancji jest wyliczana lokalnie jako `instances\order-<ID>` i musi być na liście panelu; WWW nie przesyła ścieżek ani poleceń powłoki.

Zapis konfiguracji korzysta z istniejącego, sprawdzonego połączenia XAMPP. Sprawdza lokalne przypisanie bazy, zachowuje tekst w CP1250, tworzy `winverliadmin-<job-id>.backup.json`, zapisuje tylko dozwolone pola i ponownie je odczytuje. Kopia nie zawiera haseł. Błąd w trakcie zapisu nie oznacza automatycznego rollbacku — sprawdzić bazę i kopię przed odblokowaniem. Huby zarządzane przez WWW uruchamiać wyłącznie przez tę listę panelu; wykryty nierozpoznany proces tego samego silnika blokuje zarządzanie. Nie uruchamiać równolegle starych paneli ani instancji ręcznie.

Silnik może zapisać pusty tekst jako SQL `NULL`. Czytnik musi traktować go jako pustą wartość, ale zachować literalny tekst „NULL”. Build 564 nie obsługiwał tego poprawnie i mógł zakończyć odczyt błędem; poprawiony worker wymaga aktualizacji Windows, nie migracji bazy. Zadanie zakończone błędem pozostaje zablokowane do kontrolowanej rekoncyliacji — sama podmiana EXE go nie odblokowuje.

### Wdrożenie na hosting i Windows

Ta implementacja nie jest automatycznie wdrożona na hostingu i nie aktualizuje uruchomionego programu.

1. Wykonać backup bazy i plików strony. Rozliczyć bieżące operacje i zatrzymać worker przed zmianą schematu lub programu.
2. Sprawdzić istniejące `users.id` i `winverli_orders.id`: `BIGINT UNSIGNED`, PRIMARY KEY, InnoDB. Wymagane są dotychczasowe tabele zamówień, ich przypisanie w `winverli_order_credentials` i zatwierdzone klucze workera.
3. Lokalnie wykonać `php winverli_admin_schema.php`. Po kontroli wykonać wypisany SQL we właściwej bazie hostingu. Generator sam nie łączy się z bazą. Powstają trzy nowe tabele: `winverli_admin_jobs`, `winverli_admin_state`, `winverli_admin_requests`. Nie kasować istniejących tabel ani danych.
4. Wgrać razem do głównego katalogu strony: `winverli_admin.php`, `winverli_admin_api.php`, `winverli_admin_lib.php`, zmieniony `winverli_orders.php` oraz aktualny `common.php`. Ten ostatni dodaje API zarządzania do wyjątków bramki zgody na cookies; bez niego worker otrzymuje HTTP 302 na `/about.php?continue=%2Fwinverli_admin_api.php` zamiast JSON. Nie wyłączać bramki globalnie ani nie włączać przekierowań w workerze. Wymagane są istniejące biblioteki zamówień, parowania i hostingu oraz `WinVerliOrderCrypto.php`. Generatory schematu i rekoncyliacji są narzędziami CLI; nie trzeba wystawiać ich przez WWW.
5. W istniejącej tablicy zwracanej przez produkcyjny `config.php` dodać osobny element `'winverli_admin' => ['enabled' => true],`. Nie zastępować całego pliku i nie zmieniać sekretów. Endpoint używa efektywnego Bearer zamówień z ustawień hostingu, również gdy przyjmowanie nowych zamówień jest wyłączone. Zachować HTTPS, brak logowania treści/autoryzacji i wyłączone publiczne błędy PHP.
6. Zaktualizować standardowy pakiet Windows do builda 565 lub nowszego z poprawionym odczytem SQL NULL w WinVerliAdmin, po zamknięciu starego panelu i backupie rejestru, kluczy oraz instancji. Pakiet to `desktop-pinger\PanelDirectConnect-Windows.zip`; poprzednie ZIP-y zachować jako kopie. Build wykonywać w osobnym stagingu, bez podmiany uruchomionego programu. W „Zamówienia web” zaznaczyć „Włącz WinVerliAdmin”. Nie tworzyć nowej tożsamości i nie usuwać istniejących kluczy.
7. Najpierw zlecić wyłącznie odczyt istniejącego huba. Porównać ID, adres, stan i siedem pól z Windows. Następnie w uzgodnionym oknie testowym sprawdzić stop, start, restart i zmianę jednego pola; upewnić się, że drugi hub pozostaje bez zmian. Osobno sprawdzić odmowę dostępu do obcego ID.

Przed wyłączeniem bramki zarządzania zaczekać na rozliczenie operacji i zatrzymać worker; wyłączenie blokuje także `complete` WinVerliAdmin. Nie cofać tylko jednej strony protokołu, nie usuwać tabel z historią ani lokalnego dziennika.

### Ręczne rozliczenie błędu lub nieznanego wyniku

Nie klikać restartu ponownie, nie zerować `busy_order` i nie kasować markerów na próbę. Administrator:

1. Zatrzymuje odbiór poleceń, czeka na zakończenie trwających działań, zamyka panel Windows i sprawdza faktyczny proces, właściwą instancję oraz jej konfigurację. Rozliczany hub musi być zatrzymany.
2. Porównuje ID zadania i zamówienia w historii/bazie, lokalny dziennik odbioru/wyniku oraz ewentualną kopię konfiguracji. W razie potrzeby przywraca właściwe wartości lokalnie, bez zgadywania. Kopiuje dane przed naprawą.
3. Generuje lokalnie SQL, np. `php winverli_admin_reconcile.php --job=123 --order=1 --operator=admin:1 --note="Sprawdzono zatrzymany hub i konfiguracje lokalnie" --verified-stopped`. Parametry muszą odpowiadać rzeczywiście sprawdzonemu zadaniu; przykład nie jest poleceniem do wykonania bez kontroli.
4. Po kontroli wykonuje SQL w bazie hostingu. Aktualizuje tylko zgodne `claimed` lub `failed` dla podanej pary job/order. `reconciled_expect_one` musi wynosić `1`; `0` wymaga sprawdzenia, nie szerokiego UPDATE. Zachowuje wynik pierwotny i dodaje operatora, notatkę oraz datę rekoncyliacji. Usuwa tylko ostatni raport tego huba, aby wymusić nowy odczyt.
5. Wznawia panel i zleca nowy odczyt. Nie wznawia starego zadania. Lokalnego dziennika nie usuwa.

Historia, kopie konfiguracji i dziennik pozostają bez automatycznej retencji. Zużyte nonce można usuwać zatwierdzonym zadaniem utrzymaniowym dopiero po dłuższym okresie niż 300 sekund (np. po 24 godzinach), przy poprawnych zegarach i bez rollbacku bazy; nie ma wbudowanego schedulera. Kopie, odtwarzanie obu stron, limity i retencję trzeba ustalić operacyjnie. Rollback bazy nie jest zwykłym sposobem odblokowania zadania.

### Potwierdzone testy lokalne i ograniczenia

Lint PHP, testy kolejki na osobnej MariaDB oraz testy Windows potwierdzają własność, niezależność dwóch hubów, podpisy, replay, token rozliczenia, wygasanie nieodebranych zadań, blokadę błędów, świeżość i rewizję konfiguracji. Test rzeczywistego silnika potwierdził odczyt, kopię, zapis polskich znaków i przywrócenie poprzednich wartości, a także dotychczasowe start/stop, logowanie i izolację kont baz. Nie używano działającej bazy XAMPP ani hostingu.

Przeglądarkowy fixture potwierdził przełączanie dwóch hubów i docelowych ID formularzy, 404 obcego ID, POST/303 do historii, 400 przy braku CSRF i zablokowany formularz konfiguracji bez raportu. Powłoka strony i logowanie w fixture były zastąpione testowymi; nie sprawdzano pełnego wyglądu produkcyjnego CMS. Generator rekoncyliacji przetestowano na rzeczywistej izolowanej bazie wraz z audytem operatora i usunięciem nieaktualnego raportu.

Nie jest to potwierdzenie produkcyjnego HTTPS, pracy przy awariach zasilania ani pełnego cyklu WWW–Internet–Windows. Przed udostępnieniem właścicielom wykonać powyższy test wdrożeniowy. Upload dodatków i izolacja wykonywalnego kodu wymagają osobnego etapu.

## Aktualizacja dziennika WWW — 4 grudnia 2026

### HTTP 500 przy brakujących plikach treści CMS

Log z hostingu z 4 grudnia 2026 potwierdził brak `content-pages\program\historia-i-funkcje.md` oraz bazowych stron HTML. `panel_guides.php` zgłaszał wyjątek podczas `upgrade_site_content`, wywoływanego przez `db()`. To przerywa inicjalizację także stron hostingu, logowania i API; nie jest dowodem braku tabel WinVerliAdmin. Nie uruchamiać generatorów SQL ani nie zmieniać danych połączenia w celu naprawienia tego konkretnego błędu.

Pakiet `Hublist-CMS-content-pages-fix.zip` zawiera cały lokalny katalog `content-pages` (16 plików: HTML, osiem artykułów programu i obrazy), bez PHP, konfiguracji i SQL. Po kopii istniejących plików oraz bazy strony rozpakować go w głównym katalogu witryny, zachowując ścieżkę `content-pages\program\historia-i-funkcje.md`. Nie rozpakowywać do dodatkowego katalogu `content-pages\content-pages` i nie usuwać istniejących treści. Po uzupełnieniu plików odświeżyć stronę i sprawdzić najnowszy log. Przy pierwszym poprawnym odczycie mogą wykonać się oczekujące aktualizacje CMS opisane poniżej, w tym zastąpienie treści wybranych artykułów; dlatego zachować kopię bazy. Samo przygotowanie paczki nie oznacza naprawy hostingu.

### Podmiana dziennika, statusu i rejestru błędów

Przed wgraniem wykonaj kopię bazy oraz podmienianych plików. Aktualizacja zastępuje treść, tytuł i opis trzech artykułów CMS: `panel-program-historia`, `panel-program-status` i `panel-program-bledy`, także jeśli były ręcznie edytowane. Zachowuje ich kategorię i status publikacji. Nie zmienia zamówień ani konfiguracji istniejących hubów.

Do katalogu głównego działającej witryny wgraj:

- `common.php` — aktualny wspólny kod i jednorazowa synchronizacja trzech artykułów;
- `panel_guides.php` — definicje i odczyt źródeł artykułów;
- `content-pages\program\historia-i-funkcje.md` — szczegółowy dziennik;
- `content-pages\program\status-i-dalsze-prace.md` — aktualny stan i dalsze testy.
- `content-pages\program\bledy-i-rozwiazania.md` — szczegółowe incydenty, przyczyny, próby napraw i wyniki.

Zachowaj strukturę katalogów oraz pozostałe istniejące pliki `content-pages`. `panel_guides.php` odczytuje także inne artykuły tego katalogu; nie zastępuj całego katalogu pustym zestawem trzech plików. Wgraj najpierw treści i `panel_guides.php`, a `common.php` na końcu. Ten zestaw zakłada obecną wersję strony z wdrożonymi zależnościami; przy wcześniejszej wersji uzupełnij poniższe grupy plików.

Po podmianie otwórz stronę korzystającą z CMS, następnie:

- `article.php?slug=panel-program-historia`;
- `article.php?slug=panel-program-status`.
- `article.php?slug=panel-program-bledy`.

Sprawdź widoczność wpisu z 4 grudnia 2026, polskie znaki i dalszą, starszą część historii. Synchronizacja zapisuje w `app_settings` znacznik `site_winverli_history_docs_version=2`, dzięki czemu kolejne otwarcia nie nadpisują ponownie późniejszych edycji. Wersja 2 uzupełnia także rejestr błędów i zaktualizuje artykuły po wcześniejszym wdrożeniu wersji 1; nie trzeba ręcznie usuwać znacznika. Nie usuwaj go rutynowo. Jeśli artykuł jest szkicem, zachowa status szkicu; sprawdź go w panelu administratora. Przy błędzie sprawdź aktualny log PHP — nie uznawaj samego skopiowania plików za potwierdzenie publikacji. Starsze migracje CMS mają własne znaczniki i mogą aktualizować swój zakres, jeśli nigdy wcześniej ich nie wdrożono.

`desktop-pinger\WORK_LOG.md` i ten dokument są dziennikiem technicznym dla operatora; nie są wymagane do publicznego wyświetlenia artykułów. Aktualizacja nie tworzy nowej paczki Windows ani nie aktualizuje istniejących kopii plików w ZIP-ach lub katalogach instalatorów.

### Jeśli nie wgrano jeszcze kompletu ostatnich funkcji

Poniższe grupy są zależnościami wcześniejszych zmian, nie dodatkowymi warunkami samej treści artykułu. Nie nadpisuj `config.php`, sekretów, magazynu kluczy, danych użytkowników ani istniejących obrazków.

- Menu i widoki administratora: `admin.php`, `admin_navigation.php`, `hub_ping.php`, `common.php`.
- Zdjęcia profilu: `account.php`, `member_profile.php`, `member_avatar.php`, `hub.php`, `common.php` oraz `uploads\avatars\.htaccess`. Reguły `.htaccess` muszą być obsługiwane przez hosting, a prywatny magazyn poza katalogiem publicznym musi być dostępny do zapisu dla PHP. Publiczny dostęp i cofnięcie zgody wymagają testu na hostingu.
- Rozszerzona konfiguracja zamówień: `winverli_orders.php`, `winverli_orders_secure_lib.php`, `winverli_orders_api.php` oraz `uploads\winverli-hubs\.htaccess`; zachowaj istniejące pliki obrazków. Wymagane są tabela konfiguracji, publiczny HTTPS w `site_base_url`, prawa zapisu oraz zgodny panel Windows 563. Generator schematu uruchamia się lokalnie w CLI; nie trzeba wystawiać go przez WWW.
- Wcześniejsze widoki hostingu i odzyskiwania wymagają istniejących `winverli_hosting_lib.php`, `winverli_hosting_admin_view.php`, `winverli_recovery.php`, `hosting.php`, `sitemap.php` i odpowiednich tabel. Szczegóły pozostałych zależności znajdują się w dalszych sekcjach tego dokumentu.

Nie wdrażaj części biblioteki i formularza przy działającym workerze. Najpierw rozlicz zadania i zatrzymaj panel; wyłączenie zamówień blokuje także API `claim` i `complete`, dlatego nie rób tego w trakcie instalacji. Wznów dopiero po sprawdzeniu spójności plików i schematu.

### Stan bazy potwierdzony w tej sesji

Administrator wykonał na hostingu po kopii i zatwierdzeniu:

```sql
ALTER TABLE member_public_profiles
    ADD COLUMN public_avatar TINYINT(1) NOT NULL DEFAULT 0;
```

Potwierdzono poprawną strukturę kolumny oraz otwarcie konta po wcześniejszym HTTP 500. Nie powtarzaj `ALTER TABLE` — istniejąca kolumna spowoduje błąd. Domyślne `0` nie udziela zgody na publikację zdjęć.

Po potwierdzeniu braku tabeli konfiguracji, zgodności klucza `winverli_orders.id` i zatrzymaniu workera wykonano również:

```sql
CREATE TABLE IF NOT EXISTS winverli_order_configuration (
    order_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    configuration TEXT NOT NULL,
    CONSTRAINT fk_wvo_configuration_order FOREIGN KEY (order_id) REFERENCES winverli_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

phpMyAdmin potwierdził sukces. Zniknął komunikat strony o braku schematu lub połączenia z bazą. Następny zrzut panelu 563 pokazał gotowość workera i brak oczekujących zamówień zamiast HTTP 503. Nie ma potrzeby ponawiania tej migracji na tej samej bazie; na innym środowisku najpierw sprawdź strukturę i zależności, zamiast zakładać identyczny stan.

Istniejący `order-1` pozostał zatrzymany — użytkownik go nie uruchamiał. Nie usuwano go ani nie instalowano ponownie. Gotowość API nie potwierdza logowania do huba, dostępności portu z Internetu ani pełnego produkcyjnego zamówienia z nowymi polami.

### Kontrola po wdrożeniu

1. Sprawdź dziennik i status pod powyższymi adresami oraz działanie nawigacji administratora.
2. Sprawdź konto, widok użytkownika i powrót do administratora. Dla zdjęcia przetestuj upload, prywatny dostęp, publikację i cofnięcie zgody, również bez zalogowania.
3. Sprawdź listę zamówień i aktualny stan workera. Nie usuwaj markerów ani kluczy, aby ominąć niejednoznaczny wynik wcześniejszego zadania.
4. Dopiero w kontrolowanym teście złóż jedno nowe zamówienie, porównaj rzeczywistą konfigurację huba z formularzem, sprawdź hasło master i pobieranie obrazków przez HTTPS.
5. Osobno potwierdź połączenie z zewnętrznej sieci. Ręczna adnotacja o przekierowaniu portu nie zastępuje tej próby.

## Hasło master i przebieg

Użytkownik wybiera **osobne hasło master** w formularzu. Formularz ma CSRF i wymaga zatwierdzonego konta, limitu zamówień oraz konfiguracji serwera. PHP szyfruje hasło do publicznego klucza przypisanego do worker ID i wersji; claim przesyła kopertę, nie jawne hasło. Worker odszyfrowuje je tylko w pamięci i wywołuje `InstallForOrder`; hasło nie jest zapisywane jako `master.dpapi` ani wyświetlane operatorowi. Instalator weryfikuje utworzone konto i skrót MD5, ale nie sprawdza późniejszego logowania.

Worker działa **wyłącznie, gdy główny panel Windows jest otwarty**. Co 30 sekund sprawdza ustawienia XAMPP i kolejkę, weryfikuje inventory kluczy oraz rezerwuje wolny port przed claimem. Po instalacji tworzy katalog `order-<id>`, rejestruje i uruchamia hub, a następnie wysyła pojedyncze `complete`. Przy niejednoznacznym wyniku claimu/complete zapisany lokalnie marker blokuje kolejne zamówienia — nie ponawiaj ani claimu, ani instalacji; sprawdź stan w bazie i katalog na serwerze. W razie błędu instalacji wysyłany jest wynik `failed`, który wymaga ręcznej rekoncyliacji. Nie ma usługi Windows ani trybu unattended.

Pole **Adres IPv4 karty** w ustawieniach workera dotyczy nowych hubów zamawianych przez stronę. Puste pole zachowuje dotychczasowe nasłuchiwanie na wszystkich interfejsach IPv4; wpisany lokalny adres jest używany do rezerwacji portu oraz zapisywany jako `listen_ip` huba przed uruchomieniem. Jeśli adres nie jest dostępny na komputerze, worker nie pobierze zamówienia. Nie zmienia to istniejących hubów ani instalacji ręcznych. WinVerliHub używa konkretnego `listen_ip` także jako adresu źródłowego połączeń wychodzących.

Przed zapisaniem zamiaru claimu worker wysyła uwierzytelnione `availability`. Odpowiedź potwierdza włączoną konfigurację zamówień, pasujące worker ID, skonfigurowany host, wersję protokołu oraz odczyt wymaganej tabeli konfiguracji; nie jest pełnym testem bazy, dostępności huba ani gwarancją, że kolejny claim się powiedzie. Błąd sprawdzenia nie zapisuje zamiaru. Stan może się zmienić po sprawdzeniu; niejednoznaczny wynik właściwego claimu nadal blokuje worker. Nowy panel wymaga aktualnego API strony.

Hasło musi mieć 6–256 drukowalnych znaków ASCII i nie może zawierać `|` ani `$`. Podczas odbioru i szyfrowania występuje przejściowo w pamięci PHP; nie może trafiać do logów, URL, sesji ani APM. Ustaw `zend.exception_ignore_args=1`, wyłącz wyświetlanie błędów oraz rejestrowanie treści i nagłówków żądań w całym stosie. Adnotacja `SensitiveParameter` od PHP 8.2 nie zastępuje ochrony logów ani zarządzania kopiami w pamięci.

Koperta wygasa po siedmiu dniach. `wvo_purge_expired_credentials` usuwa ją logicznie po wywołaniu, a zadania `queued` i `claimed` kieruje do ręcznej rekoncyliacji. **Nie ma schedulera**; sam upływ terminu nie usuwa danych. Logi bazy, backupy i wcześniejsze usunięcie po zakończeniu wymagają osobnej polityki.

`wvo_claim_authenticated_order` w API weryfikuje podpis RSA-SHA256 aktywnego klucza i jednokrotnie zapisuje ID żądania przed pobraniem zamówienia. Podpis obejmuje ASCII `winverli-order-claim-v1\n<worker_id>\n<key_version>\n<claim_request_id>\n<unix_seconds>` bez końcowego LF; ID ma 64 losowe małe znaki hex, czas musi być zgodny z czasem bazy w granicach 300 sekund. Odpowiedź `empty` także zużywa ID. Konflikt bazy, utracona odpowiedź, restart lub lease po terminie wymagają ręcznej rekoncyliacji. Podpis nie zastępuje HTTPS ani ochrony tokenów i logów.

Tabela `winverli_worker_claim_requests` wymaga schematu `winverli_worker_claim_schema.php` i zachowuje zużyte identyfikatory bez automatycznego usuwania. Przed produkcją potrzebne są limity, polityka retencji i kopii oraz procedura awarii/rollbacku bazy; odtworzenie starej kopii może umożliwić replay. Sam podpis nie zabezpiecza przed cofnięciem bazy ani nie jest dowodem działania usługi.

`InstallForOrder` przyjmuje nazwę z zamówienia i wybrane hasło; zapisuje hub bez pliku `master.dpapi`. Weryfikuje utworzone konto master i skrót MD5, ale nie sprawdza logowania. Instalator i warstwa tworzenia zamówienia wymagają 6–256 drukowalnych znaków ASCII bez `|` i `$`; format koperty dopuszcza szerszy zakres.

W teście izolowanym potwierdzono logowanie NMDC hasłem wybranym podczas instalacji oraz odrzucenie błędnego hasła. Test nie obejmuje TLS, usługi Windows ani zamawiania przez stronę.

## Konfiguracja nowego huba

Formularz użytkownika przyjmuje opis, temat, nazwę właściciela, kategorię, nazwę bota i OpChatu, opcjonalne obrazki ikony i logo oraz opcjonalne limity użytkowników i minimalnego share w MiB. Puste nazwy botów dają odpowiednio `HubBot` i `OpChat`; nazwy nie mogą kolidować ze sobą ani z nickiem master `HubAdmin`. Tekst konfiguracji musi być dostępny w CP1250 i nie może zawierać znaków protokołu `|` i `$`. Puste limity zachowują domyślne wartości silnika. Limit użytkowników (1–6000) ustawia `max_users` i `max_users0`, a minimalny share (0–1048576 MiB) ustawia `min_share`. Dane dotyczą tylko nowo instalowanego huba; instalator weryfikuje zapis przed jego uruchomieniem. Pole właściciela jest informacją o hubie, nie tworzy konta.

Obrazki PNG, JPG, GIF i WebP do 2 MB i 2000 × 2000 px trafiają do publicznego `uploads/winverli-hubs`; adresy powstają z ustawienia `site_base_url`, które musi być poprawnym publicznym HTTPS. Serwer WWW musi poprawnie udostępniać pliki, nie uruchamiać ich jako kodu i obsługiwać limity uploadu. Adresy są zapisywane jako `hub_icon_url` i `hub_logo_url`. Hub wysyła je obsługującym klientom; nie każdy klient wyświetla ikonę. Sprawdź dostępność obrazków z zewnątrz. Przeglądarki odwiedzających mogą je pobierać bezpośrednio. Przy niejednoznacznym błędzie zapisu zamówienia pliki mogą pozostać bez zamówienia; przed ręcznym usunięciem sprawdź, czy nie są używane. Potrzebna jest polityka retencji obrazków.

Pinger Windows może odczytać nazwę, opis, temat, właściciela, kategorię, ikonę i logo, jeśli hub je wyśle. Istniejący wpis ikony na Hubliście nie jest automatycznie nadpisywany przez późniejszą zmianę w hubie. Nazw bota i OpChatu pinger nie synchronizuje. Osobny opis katalogowy strony nie jest tym samym polem co opis HubINFO. Złożenie zamówienia samo w sobie nie potwierdza publikacji w katalogu ani zewnętrznej dostępności.

### Wdrożenie rozszerzonego formularza

Po kopii bazy i rozliczeniu zamówień zatrzymaj worker oraz wyłącz zamówienia. Po sprawdzeniu schematu zastosuj SQL wypisany przez `php winverli_order_configuration_schema.php`. Wgraj razem `winverli_orders.php`, `winverli_orders_secure_lib.php`, `winverli_orders_api.php` oraz katalog `uploads/winverli-hubs` z `.htaccess`, a następnie zaktualizuj panel Windows. Weryfikuj publiczny HTTPS i uprawnienia katalogu przed ponownym włączeniem. Nowe API zwraca wersję konfiguracji w `availability`: starszy worker nie przejdzie kontroli i nie powinien pobierać zadań; nowy panel nie współpracuje ze starym API. Jeśli stary worker był już po kontroli `availability` podczas wdrożenia, może odebrać nowe zadanie i zatrzymać się do ręcznej rekoncyliacji, dlatego trzeba go zatrzymać przed zmianą. Wcześniejsze zadania bez rozszerzonych danych zachowują dotychczasowe ustawienia. W razie cofania zmian rozlicz zadania z konfiguracją i zatrzymaj worker; nie przywracaj starego API, gdy takie zamówienia czekają, bo stary worker mógłby je zainstalować bez wybranych ustawień.

## Parowanie workera zamówień

Parowanie jest niezależne od DcHub. Endpoint `winverli_worker_pair_api.php` wymaga HTTPS, POST JSON i osobnego Bearer skonfigurowanego w `config.php['winverli_worker_pairing']`; panel `winverli_worker_pair_admin.php` wymaga administratora, HTTPS, CSRF i ręcznego porównania identyfikatora oraz fingerprintu z zaufanym serwerem Windows. Parowanie jest domyślnie wyłączone. Przycisk **Zamówienia web** w standardowym panelu Windows zapisuje tokeny przez DPAPI dla bieżącego konta, tworzy tożsamość, rozpoczyna parowanie i sprawdza jego zatwierdzenie. Worker nie jest dodany do buildów DEMO.

* `wvp_begin(PDO, worker_id, public_key)` przyjmuje identyfikator instancji jako 32 małe znaki hex i publiczny klucz RSA SPKI PEM co najmniej 2048 bitów. Zwraca identyfikator prośby, identyfikator workera, odcisk SHA-256 kanonicznego DER SPKI i losowy challenge (64 znaki hex); do bazy zapisuje tylko hash challenge. Prośba wygasa po 10 minutach czasu bazy.
* Dowód posiadania to podpis RSA PKCS#1 v1.5 z SHA-256 nad dokładnym UTF-8 `winverli-order-worker-pair-v1\n<pairing_id>\n<worker_id>\n<fingerprint>\n<challenge>` bez końcowego znaku nowej linii, przesłany jako base64. `wvp_prove` sprawdza podpis i zużywa challenge; osobne `wvp_approve` sprawdza identyfikator i odcisk porównane przez administratora. Prośby wygasają, próby są limitowane.
* Nowa wersja otrzymuje `active`, starsza `retiring` i nadal istnieje. Numery wersji i wybór klucza dla zamówienia są chronione tą samą blokadą transakcyjną. `pair_status: approved` oznacza historyczne zatwierdzenie, nie gwarantuje obecnego stanu `active`. API ma osobny, pełny endpoint inventory; ekran administracyjny nadal pokazuje najwyżej 100 kluczy.

Jeśli potwierdzona prośba wygasła, **Ponów wygasłe parowanie** sprawdza jej stan i pełny inventory, zachowuje lokalny klucz i wysyła nową prośbę. Należy ponownie porównać i zatwierdzić identyfikator oraz odcisk przed upływem terminu. Niepewny wynik wysłania lub niezgodność inventory wymagają ręcznej rekoncyliacji; nie usuwaj magazynu kluczy.

### Nierozstrzygnięte pobranie

Po backupie i wdrożeniu nowego API oraz schematu `winverli_worker_claim_cancellation_schema.php` operator może w panelu **Zamówienia web** użyć przycisku **Sprawdź i anuluj nieodebrany claim**. Parowanie musi pozostać włączone; zamówienia mogą pozostać wyłączone. Panel sprawdza komplet kluczy i podpisuje prośbę. Serwer atomowo rezerwuje ID w tabeli wykorzystanych claimów i zapisuje oznaczenie anulowania. Dzięki temu opóźniony claim nie może później zostać odebrany. Lokalny marker jest usuwany z dziennika dopiero po ścisłym sprawdzeniu potwierdzenia serwera.

Anulowanie nie powiedzie się, jeśli claim został już odebrany, ma przypisane zamówienie, klucze się nie zgadzają lub stan jest inny niż oczekiwanie na claim; w takich przypadkach potrzebna jest osobna ręczna rekoncyliacja zamówienia i ewentualnej instalacji. W przypadku utraty odpowiedzi można ponownie wybrać ten sam przycisk: zapisane wcześniej anulowanie jest rozpoznawane idempotentnie. Nie dotyczy to ponawiania samego claimu. Nie usuwać ręcznie rekordu ID, tabeli anulowań ani magazynu kluczy. Cofnięcie bazy do starej kopii może cofnąć również blokadę ID i wymaga osobnej procedury.

**Utrzymanie:** nadal potrzebne są procedury utrzymania/utraty prywatnych kluczy, kompromitacji, backupu/rollbacku, retencji claim ID i ręcznej rekoncyliacji. Zachowanie publicznych rekordów kluczy samo nie gwarantuje obsługi zadań. Nie ujawniać challenge, podpisów ani Bearer w URL/logach.

## Hosting w panelu administratora

W **Hosting → WinVerliHub** dostępne są osobne widoki **Dodaj hub**, **Huby** i **Zgłoszenia**. Konfiguracja znajduje się w **Ustawienia → WinVerliHub**. Administrator może złożyć zamówienie dla wybranego zatwierdzonego użytkownika; obowiązuje jego limit, HTTPS i istniejące szyfrowanie poświadczeń. Hub trafia do kolejki workera, a nie jest tworzony natychmiast. Właściciel musi otrzymać hasło master bezpiecznym kanałem. Lista obejmuje również zamówienia oczekujące i wymagające weryfikacji, z filtrami oczekujących na port i niepotwierdzonych przekierowań. Ustawienia zawierają odnośniki do ekranów parowania i limitów; zakres portów, adres nasłuchiwania oraz sam worker nadal konfiguruje się w panelu Windows.

Automatyczna instalacja nowych hubów w panelu Windows kopiuje dostarczone z tym samym silnikiem moduły Plugman i Lua do katalogu wtyczek huba. Lua jest środowiskiem skryptów, a nie zestawem gotowych funkcji; wykonuj wyłącznie zaufane skrypty. Istniejące huby nie są zmieniane.

Przed wdrożeniem wykonaj kopię bazy i świadomie zastosuj SQL wypisany przez `php winverli_port_forwarding_schema.php`. Wgraj najpierw nowe pliki `winverli_hosting_lib.php` i `winverli_hosting_admin_view.php`, a następnie zmienione pliki `admin.php`, `winverli_orders.php`, `winverli_orders_api.php`, `winverli_orders_admin.php`, `winverli_worker_pair_api.php` i `winverli_worker_pair_admin.php`. Wdrożenie tych zależnych plików najlepiej wykonać w oknie serwisowym; bez wymaganych bibliotek witryna lub API może zgłosić błąd. Samo zastosowanie schematu nie zmienia konfiguracji ani istniejących zamówień.

Stan przekierowania jest wyłącznie ręczną adnotacją administratora, przypisaną do konkretnego portu zamówienia. Nie zmienia ustawień routera, nie otwiera zapory i nie potwierdza dostępności z internetu. Zmiana portu unieważnia poprzednią adnotację. Wcześniejsze huby są niepotwierdzone, dopóki administrator ich nie oznaczy; brak portu nie oznacza, że worker na pewno go nie zarezerwował. Niejednoznacznych zadań nie wolno automatycznie ponawiać.

Do pierwszego zapisu panel korzysta z istniejącego `config.php`. Zapis tworzy transakcyjny zestaw ustawień w `app_settings` i odtąd ma on pierwszeństwo przed plikiem. Tokeny są szyfrowane istniejącym mechanizmem `encrypt_secret_value`, a puste pola tokenów zachowują obecne wartości; panel nie wyświetla zapisanych tokenów. Stare tokeny mogą nadal znajdować się w `config.php` i jego kopiach. Kopie bazy i konfiguracji wymagają ochrony; do odszyfrowania ustawień potrzebny jest ten sam `app_secret` (lub dotychczasowy klucz zgodności używany przez projekt).

Przed zmianą tokenu zamówień albo worker ID wyłącz zamówienia, zatrzymaj panel Windows i rozlicz zadania `queued`, `claimed` oraz `reconciliation_required`. Zmiana tokenu podczas wykonywania żądań lub cofnięcie bazy może unieważnić lease i wymaga ręcznej rekoncyliacji. Przed zmianą tokenu parowania wyłącz parowanie i rozlicz oczekujące prośby. Po zmianie tokenów zaktualizuj je również w panelu Windows. Nie usuwaj rekordów workera ani markerów, aby obejść blokady.

## Menu użytkownika i prośby o odzyskanie

Publiczna strona **Hosting** prezentuje WinVerliHub także niezalogowanym. Do formularza zamówienia prowadzi zalogowanych z zatwierdzonym kontem; obowiązują istniejące limity i weryfikacja dostępności.

Menu **WinVerliHub** prowadzi do listy zamówionych hubów, formularza zamówienia i formularza prośby o odzyskanie. Zgłoszenie jest wyłącznie prośbą do administratora, nie resetuje hasła, nie przenosi własności i nie odtwarza huba automatycznie. Użytkownik może zgłosić tylko własne zamówienie i mieć jedno otwarte zgłoszenie dla danego huba. Nie należy podawać haseł ani tokenów w opisie. Administrator widzi zgłoszenia i zamyka je w **Hosting → WinVerliHub**; użytkownik widzi status swoich zgłoszeń. Administrator musi ustalić sposób kontaktu, obsługi i retencji opisów zgłoszeń.

Przed wdrożeniem wykonaj kopię bazy i zastosuj SQL wypisany przez `php winverli_recovery_schema.php`. Wgraj nowy `winverli_recovery.php` oraz zaktualizowane `winverli_hosting_lib.php`, `winverli_hosting_admin_view.php`, `admin.php`, `common.php` i `winverli_orders.php`. Wdrażaj zależne pliki razem w oknie serwisowym. Nie zmieniaj `config.php`, kluczy ani istniejących danych zamówień.

## Zależności i schemat

Pakiet witryny musi zawierać w katalogu głównym `WinVerliOrderCrypto.php`, `winverli_orders_secure_lib.php`, `winverli_orders_lib.php` i `winverli_worker_pairing_lib.php`. Nie potrzebuje katalogu `desktop-pinger`: `build-installer.ps1` pomija go przy kopiowaniu witryny. Standardowy build Windows zawiera panel parowania i workera oraz zależność Bouncy Castle; build nie wykonuje migracji ani nie aktywuje funkcji po stronie witryny.

Przed włączeniem formularza należy wyłączyć wyświetlanie błędów oraz zapisywanie argumentów wyjątków (`zend.exception_ignore_args=1`), a także rejestrowanie treści i nagłówków żądań w całym stosie. Adnotacja `SensitiveParameter` chroni argument hasła w śladach PHP od wersji 8.2; nie zastępuje konfiguracji PHP 8.1, ochrony logów ani zarządzania kopiami w pamięci. Wywołujący musi stosować bezpieczną obsługę błędów.

Dla nowej, wybranej przez administratora bazy z istniejącą tabelą `users` kolejność drukowania schematu to `php winverli_worker_pairing_schema.php`, `php winverli_orders_schema.php`, następnie `php winverli_order_credentials_schema.php`, `php winverli_worker_claim_schema.php` i `php winverli_worker_claim_cancellation_schema.php`. Każdy tylko wypisuje SQL; świadome wykonanie SQL po backupie należy do administratora. W istniejącej bazie `CREATE TABLE IF NOT EXISTS` nie modyfikuje dawnych tabel: dla starszej wersji parowania trzeba po sprawdzeniu jej kolumn rozważyć jednorazowy SQL z `winverli_worker_pairing_migration.php`, a następnie schemat poświadczeń. Migracja parowania nie jest idempotentna dla już dodanej kolumny. Tabela poświadczeń zawiera klucze obce do zamówienia i konkretnej wersji klucza; wcześniejsze zamówienia bez niej pozostają bez koperty i nie można ich bezpiecznie realizować. Dla istniejącej tabeli `winverli_orders` uruchom również `php winverli_order_install_result_migration.php` i ręcznie zastosuj wygenerowany SQL po sprawdzeniu kolumn.

Panel konta pokazuje limit i statusy; administrator ustawia limit 0–100 per ID w `winverli_orders_admin.php`, domyślnie 1. Wszystkie zamówienia zajmują limit, również po błędzie, wygaśnięciu i zgłoszeniu sukcesu. Zmiana limitu nie usuwa instancji. Formularz ma CSRF; POST ponownie sprawdza zatwierdzenie użytkownika i limit. Formularz pozostaje niedostępny, gdy baza, worker ID lub host nie są skonfigurowane albo `enabled` nie jest `true`. W tej kopii projektu nie uruchomiono migracji ani nie zmieniono konfiguracji witryny.

Schemat to wynik skryptów `php winverli_worker_pairing_schema.php`, `php winverli_orders_schema.php`, `php winverli_order_credentials_schema.php`, `php winverli_worker_claim_schema.php` i `php winverli_worker_claim_cancellation_schema.php`; każdy tylko wypisuje SQL. Dla istniejącej tabeli zamówień `winverli_order_install_result_migration.php` wypisuje SQL dodający wynik host/port. Migracje wykonuje świadomie administrator w wybranej bazie po backupie; wymagane InnoDB oraz istniejąca tabela `users`. `CREATE TABLE IF NOT EXISTS` nie modyfikuje dawnych tabel.

Warianty instalacji to położenie witryny: na tym samym serwerze Windows co huby albo na zewnętrznym hostingu cPanel. Nie są to opcje wybierane przy zamówieniu. Administrator ustawia `hub_server_host` jako DNS lub IP bez portu; to adres, który witryna pokaże po udanym zgłoszeniu, a nie test zewnętrznej dostępności. Adres prywatny karty, np. `192.168.2.5`, nie jest publicznym adresem do połączeń przez internet. Dla dostępu z internetu administrator musi zapewnić poprawny publiczny DNS/IP, przekierowanie portów i reguły zapory oraz wykonać test z zewnętrznej sieci. Worker potrzebuje również bazowego adresu HTTPS instalacji witryny.

Jeżeli wcześniejszy schemat został już ręcznie zastosowany, po backupie administrator powinien przed zastosowaniem nowego kodu wykonać **tylko wtedy**, gdy istnieje dawna kolumna `hosting`:

```sql
ALTER TABLE winverli_orders MODIFY hosting VARCHAR(16) NULL;
```

Pole to pozostanie w starej tabeli wraz ze swoimi danymi, lecz nie jest już odczytywane ani wymagane. W nowej tabeli w ogóle go nie ma. `CREATE TABLE IF NOT EXISTS` samo nie zmienia istniejącej tabeli. Żadnej migracji nie wykonano.

Konfiguracja **wyłącznie po stronie serwera**, w istniejącym chronionym `config.php`. Podczas przygotowania pozostaw `enabled` wyłączone:

```php
'winverli_orders' => [
    'enabled' => false,
    'bearer_secret' => '64-losowe-male-znaki-hex-wygenerowane-na-serwerze',
    'worker_id' => 'id-z-panelu-windows',
    'hub_server_host' => 'hub.example.test',
],
'winverli_worker_pairing' => [
    'enabled' => false,
    'bearer_secret' => 'inny-64-znakowy-sekret-hex',
],
```

Wartości w przykładzie nie są prawidłowymi sekretami: wygenerować oddzielne 32-losowe-bajtowe sekrety i zakodować hex, przechowywać poza repozytorium i dostępem WWW. `worker_id` musi dokładnie odpowiadać ID utworzonemu w panelu. Sekrety współdzielone są tylko z dedykowanym workerem; nie umieszczać ich w URL ani logach serwera/proxy. Nie wpisywać haseł bazy ani master do konfiguracji. Rotacja order Bearer unieważnia aktywne lease — przed rotacją wymagają ręcznej rekoncyliacji.

## Przygotowanie workera (bez włączania zamówień)

1. Wykonaj backup i przygotuj izolowaną bazę testową. Wydrukuj schematy powyżej, sprawdź różnice względem istniejących tabel i zastosuj SQL świadomie. Nie testuj na aktywnej bazie strony ani produkcyjnym XAMPP.
2. Skonfiguruj HTTPS i oddzielne sekrety; włącz `winverli_worker_pairing.enabled`, pozostawiając `winverli_orders.enabled=false`. W standardowym panelu Windows otwórz **WinVerliHub → Zamówienia web**, podaj HTTPS bazowego URL witryny, oba Bearery i zakres portów; utwórz tożsamość. Skopiuj wyświetlony worker ID do `winverli_orders.worker_id`.
3. Rozpocznij parowanie. Na stronie administratora porównaj worker ID oraz pełny SHA-256 fingerprint z panelem Windows niezależnym kanałem, zatwierdź i wróć do panelu Windows, by sprawdzić approval/inventory. Nie zatwierdzaj fingerprintu otrzymanego wyłącznie przez tę samą, niezweryfikowaną witrynę.
4. Skonfiguruj i sprawdź XAMPP w panelu. Przeprowadź pełny test na izolowanej stronie i bazie: formularz, claim, instalacja, nazwa hubu, port, start procesu, zgłoszenie wyniku, hasło master oraz niejednoznaczne błędy. Zweryfikuj dostęp z zewnętrznej sieci osobno; `awaiting_access` nie jest takim testem.
5. Przed aktywacją zamówień zatwierdź retencję kopert/claim ID i backupów, monitoring, procedurę rekoncyliacji oraz odzyskiwanie kluczy i XAMPP. Dopiero po odbiorze całej ścieżki administrator może świadomie zmienić `winverli_orders.enabled` na `true`.

Panel musi pozostać otwarty dla pollingu. Ustawienia i klucze są związane z bieżącym profilem Windows/DPAPI; worker nie działa jako usługa ani przy innym koncie.

## Kontrakt v1

Adres jest względny: `winverli_orders_api.php` na faktycznej domenie instalacji. Wyłącznie POST `application/json`, bezpośredni HTTPS (także lokalny z prawidłowo skonfigurowanym TLS); `Authorization: Bearer <64 małe znaki hex>`. Nagłówki `X-Forwarded-*` nie są zaufane. Proxy TLS wymaga jawnego i bezpiecznego oznaczenia HTTPS w konfiguracji serwera WWW; nie wystarczy nagłówek klienta. Limit treści 4096 bajtów. Dodatkowe pola są odrzucane, w tym wszelkie hasła.

* Claim podpisany: `{"action":"claim","worker_id":"<32 hex>","key_version":1,"claim_request_id":"<64 hex>","signed_at":<unix-seconds>,"signature":"<base64>"}`. Odpowiedź `empty` albo `claimed` zawsze zużywa ID; nie ponawiaj tego samego claimu. Odpowiedź `claimed` zawiera zamówienie, zaszyfrowaną kopertę, lease token i termin lease.
* `{"action":"complete","id":1,"lease_token":"<64 hex>","result":"success","port":411}` korzysta z `hub_server_host` po stronie serwera i zwraca `200 {"status":"awaiting_access"}`. `result:"failed"` nie zawiera pola `port` i zwraca `200 {"status":"reconciliation_required"}`. Ten sam wynik z tym samym tokenem jest idempotentny po stronie API; worker celowo nie ponawia niejednoznacznego complete. Inny wynik daje `409 result_conflict`.
* Lease trwa 10 minut. Wygaśnięcie nie zwraca zamówienia do kolejki. Powtórzenie claim albo complete po wygaśnięciu daje `409 lease_expired_reconciliation_required`. Konieczne jest ręczne ustalenie, czy instancja już powstała; nigdy nie tworzyć ponownie bez jawnej, przetestowanej idempotencji po ID zamówienia. Nie ma automatycznej rekoncyliacji odebranych claimów ani interfejsu do ponownego kolejkowania.

Błędy JSON: `403 https_required`, `401 unauthorized`, `503 not_configured`, `503 temporarily_unavailable`, `400 invalid_request`, `413 request_too_large`, `415 json_required`, `405 method_not_allowed`, oraz `409 invalid_lease`, `result_conflict`, `claim_reconciliation_required`, `worker_reconciliation_required` lub `lease_expired_reconciliation_required`. API nie loguje treści żądań, tokenów ani szczegółów wyjątków. Skonfiguruj również infrastrukturę tak, aby nie logowała nagłówka Authorization ani treści żądań. Brak danych logowania w odpowiedziach i tabelach funkcji.
