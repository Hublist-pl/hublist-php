## Dziennik rozwoju — Hublist.pl, HublistDcHub i klient DC

Ten dziennik zbiera najważniejsze etapy budowy całego ekosystemu: od katalogu hubów i pomiarów, przez własny hub i jego boty, po samodzielnego klienta Direct Connect. Poniżej opisujemy również ostatnie prace nad wydajnością, statystykami i lokalną sztuczną inteligencją. Starsze wpisy pozostają w artykule jako chronologiczny zapis decyzji, diagnoz i ówczesnego stanu testów. Nowsze wyniki mogą zastępować wcześniejsze informacje o niezaliczonych testach lub numerach kompilacji.

### 4 grudnia 2026 — WinVerliHub, zamówienia WWW i panel Windows 563

Rozwijaliśmy osobny moduł WinVerliHub, niezależny od osadzonego HublistDcHub opartego na PtokaX. Automatyczna instalacja WinVerliHub korzysta z lokalnej bazy MySQL/MariaDB w XAMPP i tworzy osobną bazę oraz konto dla każdego nowego huba. Panel pozwala również korzystać z kreatora ręcznego. Nie oznacza to automatycznej instalacji oddzielnej usługi MariaDB.

- Worker zamówień działa przy otwartym głównym panelu Windows; nie jest usługą Windows. Sprawdza konfigurację, dostępność API i klucze sparowanego workera, rezerwuje port i dopiero pobiera zadanie.
- Parowanie workera zamówień jest oddzielne od parowania kont DcHub. Administrator porównuje identyfikator i odcisk klucza, a hasło master jest szyfrowane do klucza workera i odszyfrowywane podczas realizacji zamówienia. Tokeny i klucze nie są elementem publicznego dziennika.
- Hasło master użytkownik wybiera wyłącznie dla nowego huba. Konto master instalatora ma nick HubAdmin; nazwa właściciela wpisana w formularzu nie tworzy dodatkowego konta.
- Nowe automatyczne instalacje otrzymują dostępne w pakiecie moduły Plugman i Lua. Lua jest środowiskiem skryptów, a nie zestawem kilkunastu gotowych botów. Istniejące huby oraz kreator ręczny nie są automatycznie zmieniane.
- Ustawienie lokalnego adresu IPv4 karty dotyczy rezerwacji portu i nasłuchu nowych hubów. Nie przekierowuje portu routera i nie zmienia konfiguracji istniejących instancji.

### Rzeczywista konfiguracja huba z formularza zamówienia

Rozszerzony formularz jest połączony z API, workerem oraz instalatorem, zamiast przechowywać dane jedynie jako opis na stronie. Przygotowano pełny panel Windows build 563.

- Nazwa huba trafia do hub_name, opis do hub_desc, temat do hub_topic, a nazwa właściciela do hub_owner. Formularz przyjmuje również kategorię.
- Nazwa bota ustawia hub_security, a nazwa czatu operatorów opchat_name. Puste pola używają HubBot i OpChat. Nazwy nie mogą kolidować ze sobą ani z nickiem HubAdmin.
- Opcjonalne obrazki ikony i logo są przesyłane na stronę jako PNG, JPG, GIF lub WebP, do 2 MB i 2000 × 2000 pikseli. Ich publiczne adresy HTTPS trafiają do hub_icon_url oraz hub_logo_url. Klient DC musi obsługiwać te informacje, aby je wyświetlić.
- Opcjonalny limit użytkowników od 1 do 6000 ustawia max_users i max_users0. Minimalny share od 0 do 1048576 MiB ustawia min_share. Puste pola zachowują domyślne wartości silnika.
- Teksty konfiguracji muszą być zapisywalne w CP1250 i nie mogą zawierać separatorów protokołu. Instalator zapisuje oraz sprawdza konfigurację przed uruchomieniem nowego huba.
- Dane dotyczą nowych instalacji. Nie nadpisują istniejących hubów. Pinger odczytuje to, co działający hub faktycznie wyśle; nie synchronizuje nazw bota i OpChatu, a wcześniejsza ikona wpisu katalogowego nie jest automatycznie zastępowana.

W izolowanym środowisku testowym potwierdzono zapis zamówienia i konfiguracji, upload obrazków, przekazanie danych przy pobraniu zadania, rzeczywistą instalację na osobnej MariaDB oraz odczyt bota, tematu, HubINFO, ikony i logo z działającego huba. Sprawdzono także kodowanie i walidację. Nie jest to potwierdzenie pełnego produkcyjnego zamówienia z nowym kompletem pól ani dostępności portu z Internetu.

### Hosting i obsługa użytkowników w serwisie

Publiczna strona Hosting przedstawia ofertę WinVerliHub i prowadzi do logowania lub formularza zamówienia. Użytkownik ma pozycje Moje huby, Zamów hub i Odzyskaj hub. Odzyskanie oznacza zgłoszenie do administratora, nie automatyczny reset hasła, przeniesienie własności ani ponowną instalację.

Administrator otrzymał widoki Dodaj hub, Huby i Zgłoszenia, a konfiguracja znajduje się w Ustawienia → WinVerliHub. Zamówienie składane dla zatwierdzonego użytkownika trafia do tego samego workera i podlega limitowi tego konta. Ręczne oznaczenie przekierowania portu jest adnotacją administratora, nie operacją na routerze ani zewnętrznym testem.

Menu administratora podzielono na osobne widoki z podmenu, zachowując starsze adresy. Profil i kontakt znajduje się pod Użytkownicy. Usunięto osobny pasek przewijania bocznego menu i dodano odtwarzanie pozycji przewijania po kliknięciu; układ sprawdzono lokalnie na szerokości desktopowej i mobilnej.

### Zdjęcia profilu i kontrola publikacji

Dodano możliwość przesłania własnego zdjęcia. Publikacja w profilu i przy opiniach hubów wymaga osobnej zgody, domyślnie wyłączonej również dla istniejących kont. Właściciel może zobaczyć prywatne zdjęcie. Publiczny odczyt przechodzi przez kontrolowany endpoint; nowe pliki są przechowywane poza bieżącym katalogiem publicznym, a dawny katalog awatarów otrzymał blokadę bezpośredniego dostępu.

Lokalne testy objęły kontrolę dostępu, magazyn obrazków oraz migrację schematu z zachowaniem danych i domyślnej prywatności. Nadal trzeba sprawdzić pełny upload, publikację i cofnięcie zgody na docelowym hostingu, w tym działanie reguł serwera WWW.

### Naprawy wdrożenia potwierdzone 4 grudnia

- HTTP 500 po użyciu funkcji wejścia jako użytkownik wynikał z odczytu nieistniejącej kolumny public_avatar w tabeli profili. Po sprawdzeniu struktury i zgodzie administratora dodano kolumnę z domyślną wartością 0. Administrator potwierdził poprawne otwarcie konta. Nie oznacza to pełnego testu publikacji zdjęć.
- HTTP 503 API workera powiązano z brakującą tabelą rozszerzonej konfiguracji zamówień. Sprawdzono zgodność klucza tabeli nadrzędnej, a administrator wykonał zatwierdzone utworzenie tabeli konfiguracji z kluczem obcym do zamówienia.
- phpMyAdmin potwierdził powodzenie zapytania. Po odświeżeniu strony zniknął komunikat o braku schematu lub połączenia z bazą. Następny zrzut panelu 563 pokazał stan: Worker zamówień gotowy — brak oczekujących zamówień.
- Istniejący hub order-1 pozostał zatrzymany; użytkownik wyjaśnił, że go nie włączał. Gotowość workera nie wymaga uruchomienia tego huba i nie dowodzi jego dostępności.

### Bezpieczna aktualizacja i pozostałe próby

Strona, schemat bazy i worker muszą obsługiwać tę samą wersję konfiguracji. Przed aktualizacją trzeba wykonać kopię, rozliczyć zadania i zatrzymać worker. Nie należy wyłączać API w trakcie realizacji zadania ani cofać go do starej wersji, gdy czekają zamówienia z rozszerzonymi danymi.

Przy niejednoznacznym wyniku pobrania lub zakończenia zamówienia nie ponawiamy instalacji i nie usuwamy markerów ani kluczy. Najpierw porównujemy stan zamówienia, lokalny katalog instancji i bazę huba. Potwierdzenie instalacji oznacza oczekiwanie na sprawdzenie dostępu, a nie automatyczny dowód gotowości publicznej.

Pozostają do wykonania: kontrolowane zamówienie produkcyjne z nowymi polami i obrazkami, logowanie do utworzonego huba, sprawdzenie jego konfiguracji oraz test połączenia i publicznych obrazków spoza sieci serwera. Osobno należy potwierdzić działanie zdjęć profilu oraz aktualizacji i odtwarzania kopii. Starsze wpisy poniżej opisują historyczny stan projektu.

### Uzupełniona chronologia uruchamiania WinVerliHub

Poniżej rozdzielamy zakończenie wcześniejszych etapów od rzeczy nadal otwartych. Jest to zestawienie zapisanych prac, nie deklaracja wykonania testów, których brak w historii.

- Przygotowanie: potwierdzono brak początkowych tabel, zgodny typ klucza users.id i po kopii utworzono osiem tabel WinVerliHub. Generatory same nie wykonują migracji. Użytkownik poprawił brak zamknięcia tablicy podczas edycji konfiguracji strony.
- Build 559: dodano bezpieczne ponowienie wygasłego parowania z zachowaniem klucza. Testy magazynu i panelu przeszły, zweryfikowano paczkę i instalator. Użytkownik zakończył parowanie; aktywny klucz został potwierdzony po obu stronach.
- Podczas zmiany aplikacji wystąpił konflikt portów i timeout zatrzymywania. Użytkownik wykrył starszą, nadal działającą instancję WinVerliHub i później potwierdził działanie DcHub. Nie ustalono pewnej przyczyny każdego wcześniejszego timeoutu.
- Build 560: dodano kontrolę availability przed zapisem zamiaru claimu oraz podpisane anulowanie nieodebranego żądania. Testy obejmowały także wyścig claim/anulowanie na osobnej MariaDB. Po migracji i wdrożeniu użytkownik otrzymał potwierdzenie anulowania i rozliczenia lokalnej blokady; nie resetowano kluczy.
- Ustawienia dostępowe: wymieniono oba tokeny Bearer strony i panelu, a parowanie sprawdzono ponownie. Zmianę hasła bazy pozostawiono użytkownikowi; nie ma potwierdzenia jej wykonania. Sekrety i ich wartości nie są częścią publicznego dziennika.
- Build 561: dodano wybór lokalnej karty IPv4, rezerwację portu i zapis listen_ip nowego huba. Poprawiono brak dołączenia bezpiecznej biblioteki w formularzu i użytkownik wgrał poprawkę. Pierwszy hub uruchomił się; użytkownik potwierdził przekierowanie, połączenie i logowanie. Nie potwierdzono niezależnie zewnętrznej sieci ani logowania master. TLS odłożono do dalszej konfiguracji.
- Panel hostingu: zastosowano tabelę ręcznych potwierdzeń portów, wdrożono widoki i potwierdzono trwałość adnotacji. Użytkownik zapisał ustawienia przez panel; produkcyjne sprawdzenie availability i inventory działało. Ustawienia w app_settings odtąd mają pierwszeństwo przed config.php.
- Odzyskanie: po dodaniu menu i tabeli zgłoszeń użytkownik potwierdził wysłanie prośby i zamknięcie jej przez administratora. Nie wykonuje ona resetu ani reinstalacji.
- Build 562: automatyczne nowe instalacje otrzymały Plugman i Lua. Trzy izolowane huby potwierdziły kopiowanie i załadowanie modułów oraz wcześniejsze testy kont, haseł i połączeń. Zaktualizowano aplikację po zatrzymaniu workera; użytkownik potwierdził panel, istniejący hub i połączenie, a zamówienia ponownie włączono.
- Menu i zdjęcia: lokalne testy objęły widoki, przewijanie desktop/mobile, dostęp do awatarów, prywatny magazyn oraz migrację domyślnej zgody. Nie ma potwierdzenia pełnego produkcyjnego testu zdjęć.
- Build 563: połączono rozszerzony formularz z bazą, API, workerem i rzeczywistym zapisem konfiguracji silnika. Później na hostingu uzupełniono public_avatar oraz tabelę konfiguracji; konto i gotowość workera potwierdzono. To nie jest test nowego zamówienia ze wszystkimi dodatkowymi polami.

Szczegółowe objawy, przyczyny, próby nieudane i wyniki napraw są w [rejestrze błędów i rozwiązań](article.php?slug=panel-program-bledy). Chronologia nie usuwa wcześniejszych wpisów z ich ówczesnymi ograniczeniami.

### Uzupełnienie prac 2–3 grudnia — pinger, klient i paczki

- Pomiary Windows i klient rozpoznają fatalne ADC ISTA 2xx, poprawny format IINF bez SID oraz komunikaty IMSG/BMSG/DMSG/EMSG. PHP odpowiada HPAS na IGPA. Dodatkowy klient używa SID przydzielonego przez ISID, zamiast własnego losowego identyfikatora; izolowany test wymagający zgodnego SID przeszedł po poprawce.
- W jednorazowej próbie klient zalogował się jako gość do publicznego huba ADCS dc24h.eu. Krótka obserwacja zawierała tylko sesję testową; nie dowodzi braku innych kont, kompletności listy użytkowników ani działania ostatniej poprawki SID na publicznym hubie.
- Share oznacza sumę rzeczywiście odczytanych udziałów, również częściowych. Odczytane zero jest wynikiem, a brak odczytu pozostaje nieznany. Boty mogą być uwzględnione, jeśli są widoczne; jawna suma serwera ADC nie jest dodawana drugi raz. Dodatkowa sesja nie zastępuje sprzecznych danych pierwszego pomiaru.
- Gdy brak zapisanej sumy, strona może pokazać sumę dostępnych wartości snapshotu nie starszego niż 24 godziny. Dane mogą pochodzić z różnych chwil; nie są gwarantowanym pełnym udziałem huba. Opis statystyk wyjaśnia te ograniczenia.
- Testy NMDCS/ADCS, tagów, częściowych informacji, zera, rozłączeń i dodatkowej sesji przeszły lokalnie. Test klienta miał przejściowy timeout; powtórzenie bez równoległej kompilacji przeszło 400 asercji. Testy PHP parserów i warunków zapisu nie zastąpiły pełnego endpointu na produkcyjnej bazie.
- Statystyki HublistDcHub otrzymały trzykolumnowy układ z licznikami użytkowników, ruchu, komend, TLS i krajów. Testy silnika przeszły 620 asercji, a układ sprawdzono dla kilku szerokości. Nie są to liczniki transferu wszystkich plików P2P; RAM silnika jest częścią procesu panelu.
- Dema otrzymały sekcję aktualizacji z rozróżnieniem wersji lokalnej i wydania serwera. Pobranie archiwum wymaga zgody i kontroli integralności; instalacja pozostaje ręczna. Zgodność metadanych, rozmiaru i SHA-256 testowano lokalnie, nie pełne wdrożenie aktualizacji przez Internet.
- Przy pakowaniu blokada działającego EXE nie oznaczała podmiany tej aplikacji. Nowy ZIP, katalog publikacji i instalator trzeba rozróżniać. Późniejszy build pełnego panelu nie oznacza automatycznej przebudowy obu dem ani wszystkich starszych instalatorów.

### Co robimy teraz, a co czeka

Bieżąca praca obejmuje uzupełnienie dziennika, statusu i rejestru błędów oraz przygotowanie ich spójnej synchronizacji z CMS. Nie oznacza wykonywania nowych zamówień, migracji produkcyjnych ani uruchamiania testów obciążenia w tle. Podmiana i publikacja na hostingu pozostają osobnym krokiem operatora.

Po wdrożeniu dokumentacji priorytetem jest kontrolowany test rozszerzonego zamówienia, zdjęć i dostępności zewnętrznej. Dalej pozostają procedury retencji, backupu/odtwarzania, aktualizacji i awarii oraz próby rzeczywistych transferów P2P, NAT/VPN, TLS i większego obciążenia. Wcześniejsze lokalne PASS nie potwierdzają tych otwartych scenariuszy.

### Jeden projekt, kilka współpracujących elementów
Hublist.pl to publiczny katalog i zaplecze administracyjne. Panel Direct Connect jest aplikacją Windows z pingerem, klientem DC, narzędziami sieciowymi i wbudowanym hubem. HublistDcHub korzysta z silnika DcHubList opartego na kodzie PtokaX 0.5.3.0; zachowujemy informacje o autorach i licencję oryginalnego projektu. Oddzielne wersje demonstracyjne pozwalają wypróbować hub albo klienta, a instalator przygotowuje składniki wybrane przez użytkownika. Nie wszystkie moduły pełnej aplikacji występują w każdym wariancie demo.

### Hublist.pl — katalog i informacje o hubach
W serwisie rozwijaliśmy zgłaszanie i moderację hubów, publiczny katalog, listy XML i BZip2 oraz odrębny katalog HublistGlobal z zewnętrznymi źródłami. Import źródła zewnętrznego nie oznacza automatycznego zatwierdzenia huba w katalogu głównym. Właściciele i administratorzy otrzymali narzędzia do zarządzania wpisami, a użytkownicy widoki informacji, wyników pomiarów, listy użytkowników, statystyk oraz ocen i komentarzy.

Dodaliśmy skróty do szczegółów huba, flagi i nazwy krajów tam, gdzie dostępne są dane, oraz wykresy czasu odpowiedzi dla zakresów od godziny do pięciu lat. Historia pomiarów ma retencję do 1826 dni; danych usuniętych przed zmianą nie można odtworzyć samym wydłużeniem retencji. Profile użytkowników pozwalają wybrać informacje kontaktowe przeznaczone do publicznego pokazania. W pobieralni wyróżniono odnośniki do oficjalnych wydań wybranych programów Direct Connect, zachowując starszy katalog.

### Pinger — pomiary, diagnostyka i zgodność
Pinger strony i aplikacji Windows obsługuje NMDC, NMDCS, ADC i ADCS. Ich przełączniki działania są niezależne, a aplikacja Windows może prowadzić do czterech pomiarów równolegle. Widok „Do sprawdzenia” pokazuje wpisy, których termin pomiaru już nadszedł; pominięcie wpisu w aplikacji nie usuwa go z katalogu ani nie wyłącza osobnego pingera strony.

Wprowadziliśmy dokładniejszy dziennik prób, informacji o połączeniu, handshake'u i ponowień, ustawienia tożsamości pingera oraz ręczne zatwierdzanie zmian jego tagu. Pinger może przekazywać informacje o wersji i odnośnik do wpisu badanego huba, o ile dana ścieżka protokołu obsługuje te metadane. Naprawialiśmy kolejność komunikatów NMDC i obsługę serwerów PtokaX, które rozpoczynają połączenie od Lock bez osobnej ramki Supports. Istnieje też opcjonalna dodatkowa, krótka sesja klienta po niepełnym pomiarze; nie gwarantuje ona danych, których hub nie udostępnia.

Szybki pomiar WWW i jednorazowy pomiar administratora nie zastępują moderacji zgłoszenia. Widoczność w sekcji najnowszych zdarzeń zależy od rodzaju zdarzenia i jego czasu życia. Historia oraz status są tak wiarygodne, jak dane otrzymane od badanego huba — brak odpowiedzi nie powinien być przedstawiany jako kompletny pomiar.

### HublistDcHub — wspólny hub dla różnych klientów
Wbudowany hub udostępnia NMDC/NMDCS, a most aplikacji łączy klientów ADC/ADCS ze wspólnym stanem silnika. Rozwijaliśmy ustawienia portów i certyfikatów, konta i profile, komendy, menu operatorów, MOTD, historię czatu, moderację, logi, kopie zapasowe oraz integrację skryptów Lua i Python. Pamiętamy przy tym, że ADC i NMDC mają różne formaty danych, kolejność logowania i sposób przedstawiania informacji o użytkownikach.

Poprawialiśmy przekazywanie komunikatów po zalogowaniu, identyfikację sesji, format czatu ADC i widoczność informacji o kliencie. Ostatnia poprawka mostka ADC/ADCS zachowuje wcześniej otrzymane pola przy częściowej aktualizacji BINF, dzięki czemu niepełna aktualizacja nie powinna usuwać danych potrzebnych do prawidłowego tagu po stronie silnika. Sposób prezentacji pełnego tagu nadal zależy od ustawień widoczności PtokaX.

Hub i klient mogą korzystać z tras sieciowych systemu, również gdy użytkownik używa VPN. Nie oznacza to jednak gwarancji połączenia z każdego VPN: dostępność portów przychodzących, przekierowanie na routerze, zapora i polityka dostawcy VPN są odrębnymi warunkami. Do ich potwierdzenia potrzebna jest próba z zewnętrznej sieci.

### Nowe statystyki HublistDcHub
Statystyki są teraz zbierane bezpośrednio w działającym silniku i prezentowane w poleceniu +staty oraz w zakładce Statystyki Panelu Direct Connect, pod danymi pingera. Oba widoki korzystają z tego samego podsumowania; panel pobiera je asynchronicznie co pięć sekund. Nie instalowaliśmy Ledokola: jego rozwiązanie jest przeznaczone dla Verlihub i MySQL, natomiast nasz hub korzysta z osadzonego PtokaX.

- Połączenia zaakceptowane i logowania zakończone sukcesem są osobnymi wartościami. Unikalne adresy IP dotyczą udanych logowań i nie są liczbą osób: kilka osób może korzystać z jednego adresu, a jedna osoba z wielu.
- Reconnect oznacza kolejne udane logowanie znanego wcześniej nicku podczas bieżącej pracy huba. Liczniki błędnych haseł i nałożonych banów pomagają obserwować zdarzenia związane z dostępem.
- Podejrzani użytkownicy to unikalne nicki oznaczone przez istniejące kontrole podejrzanych informacji o kliencie. Jest to sygnał do sprawdzenia, nie dowód nadużycia.
- Błędy nawiązywania TLS są rozdzielone na NMDCS i ADCS. Pokazujemy również użytkowników online i szczyt ich liczby, bieżącą sumę zadeklarowanego share oraz jej szczyt.
- Osobno widoczne są wiadomości czatu głównego i prywatne, bajty odebrane i wysłane przez hub oraz bieżąca przepustowość. Jest to ruch samego huba, a nie licznik całych plików przesłanych bezpośrednio między klientami.
- Dla krajów zestawiamy udane logowania i unikalne adresy IP według dostępnych danych lokalizacyjnych. Nieznana lokalizacja nie powinna być traktowana jako pewna identyfikacja kraju.

Są to liczniki od uruchomienia huba, resetowane przy restarcie, a nie trwała baza historii. Hub jest osadzony w procesie panelu, więc jego pamięć zawiera się w prezentowanym RAM procesu; osobnej wiarygodnej wartości RAM wyłącznie dla silnika nie deklarujemy.

### Konta strony i huba
Rozwijaliśmy połączenie kont Hublist.pl z lokalnymi kontami huba. Tabela w panelu zestawia konta strony i PtokaX, pokazuje ich obecność na hubie oraz zachowuje zaznaczenie podczas odświeżania. Zarządzanie rolą lub usuwanie konta huba dotyczy kont rzeczywiście istniejących w PtokaX; rola administratora strony nie staje się automatycznie rolą administratora huba.

Parowanie inicjuje się z panelu i zatwierdza w przeglądarce przez zalogowanego administratora. Nowe rejestracje mogą trafić do szyfrowanej kolejki dla sparowanego huba, a klucz prywatny po stronie Windows jest chroniony dla bieżącego konta. Istniejących haseł nie da się odzyskać ze skrótów zapisanych w bazie strony: powiązanie istniejącego konta wymaga potwierdzenia hasła. Przy aktualizacji istniejącego konta PtokaX zachowywany jest jego profil. To synchronizacja kont, a nie uniwersalne pojedyncze logowanie; wymaga poprawnie wdrożonych składników strony, parowania i oddzielnego sprawdzenia całego przepływu.

### Bot Ollama — lokalne modele w rozmowie na hubie
W pełnej aplikacji dodaliśmy bota Ollama oraz osobną kartę wyboru modelu. Skrypt Lua odbiera pytanie na hubie, a współpracujący proces Python przekazuje je do lokalnej usługi Ollama i zwraca odpowiedź przez kolejkę plikową. Lista modeli pochodzi z lokalnego API; nazwa i dostępność wybranego modelu mogą być ogłoszone na hubie dopiero po potwierdzeniu przez usługę.

Poprawiliśmy dekodowanie polskich znaków z UTF-8 i lokalnego kodowania Windows, obsługę zajętej kolejki oraz sytuację, w której przeładowanie skryptów pozostawiało stare wątki. Przy zatrzymaniu są one kończone, a wspólna blokada ogranicza konkurencję instancji o generowanie i plik odpowiedzi.

Dla dużych modeli wydłużyliśmy limit żądania do 1800 sekund, a watchdog Lua do 1860 sekund; użytkownik otrzymuje informację, że odpowiedź może potrwać kilka minut. Żądanie ogranicza kontekst do 4096 tokenów i długość odpowiedzi do 96 tokenów; dla Qwen3.5 wyłączono tryb thinking. W lokalnym teście wybrany duży model odpowiedział przez API po około 520 sekundach. Nie był to pełny test rozmowy na działającym hubie, a czas zależy od modelu i sprzętu. Sama integracja nie zapewnia modelowi dostępu do Internetu ani aktualnych wyników wyszukiwania. Bot nie jest funkcją demo huba.

### Pozostałe boty i życie społeczności
Bot Aktualności pobiera kanały RSS w tle, aby nie blokować pracy huba. Obsługuje konfigurację wielu źródeł, kolejkę oraz publikowanie nowych nagłówków z linkami; pierwszy odczyt zapamiętuje istniejącą zawartość zamiast od razu wysyłać cały stary zestaw. W trakcie prac poprawialiśmy również obsługę przekierowań, stan przełącznika i diagnostykę nieprawidłowych źródeł.

Trivia ma rozbudowaną bazę pytań i kategorii oraz komendy wyboru tematu; część automatycznie przygotowanych pytań nadal wymaga redakcji. Bot Bucard publikuje lekkie żarty według ustawionego interwału, nie powtarzając bezpośrednio poprzedniego. Jego opisana pula liczy 105 żartów, a nie 20 000. Panel pozwala zarządzać dostępnymi skryptami i ich ustawieniami.

### Klient DC — od połączenia do wygodnej pracy z wieloma hubami
Klient otrzymał osobne karty hubów, czat i listę użytkowników dla sesji, oddzielną kartę Połącz oraz ustawienia profilu i ulubionych hubów. Ulubione mogą przechowywać własny nick, ustawienia i hasło chronione przez Windows DPAPI. Dla NMDC można wybrać kodowanie globalnie albo dla konkretnego ulubionego huba; ADC/ADCS używa UTF-8.

Lista użytkowników pokazuje dostępne dane, takie jak nick, opis, udział, tag, IP, kraj czy CID. Dostępność pól zależy od informacji przekazanych przez hub i uprawnień użytkownika. Sortowanie uwzględnia operatorów; zamknięcie karty X dotyczy tylko wybranego połączenia. Dodaliśmy też kartę aktywnych użytkowników, ustawienie sposobu pokazywania PM, odpowiedź Away i komendy czatu, między innymi /help, /join, /pm i /search.

### Publiczne hublisty, share i transfery
Klient może pobierać publiczne listy hubów z własnych adresów HTTP/HTTPS, czytać format XML i BZip2 w ramach limitów rozmiaru, filtrować wyniki i łączyć się z wybranym hubem. Usprawniliśmy lokalne indeksowanie udostępnionych plików i obliczanie TTH, stosując większy bufor oraz równoległą pracę nad plikami bez zmiany rozmiaru liścia protokołu. Dostępne są tryby oszczędny, zrównoważony i szybki, a podczas pracy widoczny jest postęp bieżącego pliku.

Kolejka obsługuje konfigurowalną liczbę równoległych pobrań, osobne katalogi plików częściowych i ukończonych, ponowienie oraz weryfikację TTH, gdy hash jest dostępny. Osobne limity wysyłania i pobierania można przypisać peerom. Poprawiliśmy także kolejność handshake'u połączenia P2P NMDC. Testy z symulowanym peerem potwierdzają konkretne ścieżki, ale nie zastępują rzeczywistego transferu między różnymi klientami przez Internet.

### Wydajność, lista użytkowników i sieć
Na dużych hubach ograniczyliśmy koszt odświeżania: zdarzenia są łączone w partie, istniejące wiersze i zmienione komórki są aktualizowane zamiast każdorazowego odtwarzania całej listy, a sortowanie wykonuje się wtedy, gdy jest potrzebne. Zachowanie pozycji i zaznaczenia oraz natywne podwójne buforowanie mają ograniczać skoki i migotanie. Skuteczność zależy od rzeczywistego ruchu i wymaga sprawdzenia na dużym hubie.

Łączenie, TLS, odczyt i oczekiwanie między ponowieniami w sesji klienta przeniesiono na operacje asynchroniczne; bezczynna sesja nie wymaga osobnego stale zablokowanego wątku odczytu. Wysyłanie pozostało synchroniczne. Nie wykonaliśmy pomiaru 300 jednoczesnych hubów i nie obiecujemy konkretnej maksymalnej liczby sesji ani całkowitego braku opóźnień.

W połączeniach P2P IPv4 dostępne są tryby aktywny ręczny, automatyczny UPnP/NAT-PMP i pasywny. Istniejące mapowanie UPnP jest ponownie używane tylko wtedy, gdy pasuje do lokalnego adresu i portu; nie jest nadpisywane. Konfiguracja sama w sobie nie dowodzi osiągalności z Internetu, dlatego potrzebny jest test rzeczywistego routera, VPN i drugiej sieci.

### Bezpieczeństwo i rozszerzenia klienta
Klient potrafi wczytać lub wygenerować certyfikat PFX dla przyjmowanych szyfrowanych połączeń P2P. Nie jest to certyfikat logowania do huba ani automatyczne włączenie TLS dla wychodzących pobrań. Dla ulubionego huba można świadomie przypiąć odcisk certyfikatu konkretnego endpointu.

Dodano ręcznie ładowane pluginy Lua reagujące na wybrane zdarzenia klienta. Działają z uprawnieniami bieżącego użytkownika, nie w odizolowanym środowisku: należy uruchamiać wyłącznie zaufane skrypty. Ochrona zapory Windows, ustawienia routera i certyfikaty rozwiązują różne problemy i nie zastępują się wzajemnie.

### Wersje demo, instalator i weryfikacja
Demo huba i osobne Demo klienta DC mają rozdzielone przeznaczenie i licencje. Panel kontroli rozróżnia ich instalacje; raport portów huba opisuje konfigurację, a nie dowód, że port jest osiągalny z zewnątrz. Instalator jest pakietem zawierającym program instalacyjny oraz katalogi aplikacji i strony — przy przekazywaniu trzeba zachować cały zestaw.

W ostatniej serii przygotowano lokalnie pełny build 519, Demo huba 520, Demo klienta 521 oraz pakiet instalatora z obiema paczkami demo. Sumy SHA-256 potwierdziły zgodność odpowiednich plików EXE i archiwów w przygotowanych paczkach. Działający proces zablokował podmianę rozpakowanego EXE demo klienta; aktualny plik znajduje się w katalogu publikacji i aktualnym ZIP-ie.

Test huba przeszedł 617 asercji po poprawkach filtra Lua, danych testowych i mostka ADC; wcześniejszy test klienta po zmianach asynchronicznych przeszedł 382 asercje. Te wyniki nie oznaczają sprawdzenia każdej konfiguracji, uruchomienia instalatora ani wdrożenia nowych buildów na działającym hubie. Nadal potrzebne są próby z rzeczywistymi klientami, większym obciążeniem, zewnętrzną siecią i zaktualizowanym środowiskiem.

### Jak czytać historię zmian
Artykuł łączy opis funkcji z kolejnymi etapami pracy, dlatego wcześniejsze wpisy zawierają historyczne numery buildów, stare wyniki testów i informacje „wymaga kompilacji” aktualne w chwili ich zapisu. Nie należy ich interpretować jako aktualnego statusu całego projektu. Nowsze lokalne paczki wymagają osobnej instalacji; zmiana aplikacji i zmiana treści strony są niezależnymi operacjami.

## O jakim programie jest ten artykuł?

## Aktualizacja 1 grudnia 2026 — certyfikaty P2P i pluginy Lua klienta DC
Klient DC może teraz wygenerować lub wczytać certyfikat PFX z kluczem prywatnym. Certyfikat jest używany do przyjmowania szyfrowanych połączeń TLS transferu P2P, a hasło jest chronione przez DPAPI dla bieżącego konta Windows. Nie jest to certyfikat logowania do huba i nie włącza TLS w wychodzących pobraniach. Dla ulubionego huba można świadomie zapamiętać odcisk SHA-256 odebranego certyfikatu TLS; przypięcie dotyczy konkretnego endpointu.

Dodano również osobną kartę lokalnych pluginów Lua. Użytkownik ręcznie wczytuje i wyładowuje skrypty; pluginy otrzymują wybrane zdarzenia huba i mogą zapisywać komunikaty w dzienniku klienta. Działają w procesie aplikacji z uprawnieniami bieżącego użytkownika — nie są sandboxem, dlatego należy wczytywać wyłącznie zaufane skrypty. Testy rozszerzeń przeszły 9 asercji, a test protokołu klienta DC 307. Zbudowano pełną wersję 469 (`v2026.12.01.190716245`) i Demo 470 (`v2026.12.01.190735141`) oraz odświeżono paczki Windows i instalator.

## Aktualizacja 16 listopada 2026 — bot Bucard
Dodano do pełnego Panelu Direct Connect skrypt PtokaX Bucard — hubowego błazna publikującego autorskie, lekkie żarty na czacie. Panel pozwala zainstalować lub odświeżyć skrypt, włączyć albo wyłączyć go, ustawić interwał (1–1440 minut; domyślnie 20) oraz odświeżyć listę botów. Zmiany plików podczas pracy wbudowanego huba przeładowują skrypty; ustawienia Bucarda są przechowywane oddzielnie. Skrypt nie potrzebuje zewnętrznego API. Początkowa pula zawiera 105 żartów i unika bezpośredniego powtórzenia; nie jest to jeszcze baza 20 000. Pełny Panel skompilowano lokalnie jako build 433 (`v2026.11.16.102937510`). Test klienta DC przeszedł 243 asercje. Test integracyjny Bucarda wykonał się przed późniejszą, znaną awarią testu dynamicznego bota Aktualności w `test-hub-server.ps1`; dlatego cały zestaw huba nie jest zaliczony. Nie oznacza to instalacji na hubie użytkownika ani wdrożenia na hosting.

## Aktualizacja 15 listopada 2026 — dodatkowa sesja klienta DC i ikona HubINFO
Dodano wyłączoną domyślnie opcję w **Pinger → Tag pingera**: po niepełnym pomiarze NMDC/NMDCS może uruchomić oddzielną, krótką sesję zgodną z klientem DC. Nie używa ani nie przejmuje otwartego klienta. Próba nie wysyła dużej serii `$GetINFO`; odczytuje listę oraz informacje, które hub przekazuje zwykłej sesji. Zadziała tylko wtedy, gdy hub udostępni te dane.

Sprawdzono również ścieżkę ikony: wbudowany silnik HublistDcHub czyta adresy z `cfg\HublistDcHubHubInfo.txt` i wysyła `$SetIcon` / `$SetLogo` po `$BotINFO`; test integracyjny to potwierdza. API zapisuje ikonę huba tylko wtedy, gdy wpis nie ma już ikony ręcznej. Ustawienie z panelu aplikacji jest przeznaczone dla wbudowanego HublistDcHub, nie zmienia konfiguracji zewnętrznego PtokaX. Ten wymaga własnego adresu ikony w jego konfiguracji.

Build 421 skompilowano lokalnie. Test klienta DC przeszedł 240 asercji. Pełny test huba zatrzymał się później na znanym problemie dynamicznego bota Aktualności; test ikony przebiega wcześniej. Nie wykonano nowego pomiaru na żywym hubie ani wdrożenia.

## Aktualizacja 15 listopada 2026 — kolejność komend pingera i retry przy deadlocku
Porównanie z udanym testem na PtokaX wykazało, że aplikacja wysyłała `$GetNickList` przed własnym `$MyINFO`. Pinger wysyła teraz `$MyINFO`, następnie `$GetNickList`, a potem `$BotINFO`; test jednostkowy aktualizowano tak, by wymagał tej kolejności. W API przydzielającym huby dodano maksymalnie dwie ponowne próby po błędzie MySQL lock timeout/deadlock (1205/1213), bez maskowania innych błędów.

Lint PHP przechodzi. Test DC skompilował się, ale wykonanie zatrzymało się później na `NullReferenceException` w istniejącym teście `DcHubSession.Dispose()`; nie można więc uznać całego zestawu za zaliczony. Zmiany lokalne wymagają jeszcze nowego pomiaru na PtokaX i wdrożenia API, aby ocenić zapis statystyk na stronie.

## Aktualizacja 15 listopada 2026 — PtokaX nie otrzymywał ValidateNick po Lock
Pinger NMDC wysyłał `$ValidateNick` dopiero po odebraniu `$Supports` od serwera. Oryginalny PtokaX 0.5.3.0 może rozpocząć połączenie od `$Lock` bez wysyłania osobnego `$Supports`; pinger wysyłał wtedy własne `$Supports` i `$Key`, ale nie rozpoczynał logowania. Zmieniono klienta tak, aby wysyłał `$ValidateNick` bezpośrednio po odpowiedzi na `$Lock`, tylko raz. Po zalogowaniu może przejść do `$Version`, `$GetNickList` i `$BotINFO`, aby odebrać dostępne statystyki.

Poprawkę sprawdzono na testowym, oryginalnym PtokaX 0.5.3.0 pod `77.163.100.147:4112`. Tymczasowy nick otrzymał `$Hello`; pinger odebrał `$NickList`, `$MyINFO`, `$OpList` i `$HubINFO`. `test-dc-client.ps1` przeszedł 240 asercji. Pełny `test-hub-server.ps1` nadal zatrzymuje się na niezależnym problemie rejestracji dynamicznego bota Aktualności. Zbudowano pełną wersję 418 i Demo 419 z paczkami Windows/ZIP. Katalog pełnego instalatora 418 z aktualną stroną i aplikacją został przygotowany, ale ZIP instalatora nie powstał, ponieważ plik osadzonego runtime Python był zablokowany przez inny proces. Nie zainstalowano buildów na hubie ani nie wdrożono ich na hosting.

## Aktualizacja 15 listopada 2026 — aktualne skrypty Lua w instalacjach
Nowa konfiguracja PtokaX otrzymuje aktualny skrypt filtra treści oraz skrypt Trivia; opisy botów zarządzanych przez aplikację korzystają ze wspólnej wersji huba `600`, zgodnej z `+stats`. Opis Trivia skrócono, aby mieścił się w limicie PtokaX 64 bajtów, a instalacja Trivia z panelu podstawia tag wersji zamiast pozostawiać placeholder.

Wersja silnika, która zasila `+stats`, oraz tagi botów korzystają z tego samego numeru. Po zmianie numeru pełna aplikacja i Demo muszą zostać ponownie zbudowane; działający hub musi dostać nowy build i przeładować skrypty, aby zaktualizował również wcześniej zainstalowane tagi.

## Aktualizacja 15 listopada 2026 — rozpoznawalny tag botów HublistDcHub
Ujednolicono tożsamość silnika w botach: `HublistDcHub V:563,M:A,H:0/0/0,S:0`, a w ADC oddzielnie `APHublistDcHub VE563 SS0 SL0`. Wersja serwera jest również reklamowana jako `HublistDcHub v563`. Wbudowany bot huba zachowuje zero share i zero slotów; takie same identyfikatory dopisano do opisów botów skryptowych filtra treści, Aktualności, Trivia i Ollama. Pinger NMDC zapisuje ten tag jako klient `HublistDcHub`, wersja `563`.

Testy klienta DC przeszły 240 asercji. Test serwera potwierdza ramki i metadane bota NMDC/ADC, ale cały `test-hub-server.ps1` nadal kończy się wyjątkiem Lua `chunk:182: nil` w teście filtra. Dokumentacja PtokaX potwierdza, że opis `RegBot` trafia do MyINFO; widoczność tagów botów skryptowych wymaga jeszcze potwierdzenia na żywym hubie. Pełna wersja i demo zostały skompilowane jako buildy 390 i 391.

## Aktualizacja 15 listopada 2026 — diagnostyka pełnych statystyk NMDC
Na testowym hubie PtokaX #406 log potwierdził handshake i wysłanie `$GetNickList`, `$MyINFO` oraz `$BotINFO`, po czym serwer usuwał pingera. Test z deklarowanym share `$0$` nie zmienił zachowania, więc limity share’u i slotów nie były potwierdzoną przyczyną. W kliencie NMDC wykryto błąd: timeout pojedynczego odczytu traktowano jak koniec strumienia, zamiast dalej czekać na ramki w ramach limitu sesji. Poprawiono odczyt i przywrócono deklarowanie share’u z profilu, aby można było zebrać sumę udziałów użytkowników.

Testy protokołu DC przeszły (237 asercji). Pełną wersję aplikacji skompilowano jako build 386; pełne demo, zawierające wbudowany hub demo, skompilowano jako build 387 (`publish-demo\PanelDirectConnectDemo.exe`) i odświeżono jego EXE oraz ZIP. Żadna wersja nie została w tej pracy wdrożona na hosting ani uruchomiona do testu zewnętrznego. Poprawka wymaga jeszcze testu na żywym PtokaX: dopiero odebrana `$NickList` i `$MyINFO` potwierdzą pełny odczyt użytkowników i share’u.
Panel Direct Connect to zestaw współpracujących elementów, a nie tylko jedno okno Windows. Hublist.pl jest katalogiem hubów i usługą WWW; pełna aplikacja Windows udostępnia pinger, klienta DC, narzędzia administracyjne oraz wbudowany hub; osobna wersja Demo służy do ograniczonego testowania huba. Funkcje dostępne w Demo są celowo węższe niż w wersji pełnej.

## Aktualizacja 15 listopada 2026 — publiczne ogłoszenie wejścia pingera
Wcześniejszy filtr wysyłał informację o pingerze prywatnie do operatorów, dlatego nie było jej na głównym czacie. W buildzie 380 filtr publikuje pojedynczy komunikat dla pingerów NMDC i ADC/ADCS z adresem IP, nickiem, numerem builda i linkiem do katalogu. Żadne reguły moderacji ani jawne reguły klienta nie są wyłączane. Wbudowany bot huba podaje zero udziału w obu protokołach, a domyślny tag zawiera numer builda.

Pełna aplikacja została skompilowana jako build **380** (`v2026.11.15.112104473`) w `desktop-pinger/publish/PanelDirectConnect.exe`, zainstalowana w lokalnym katalogu aplikacji i uruchomiona ponownie. UI potwierdził aktywny hub i tag `HublistDcHub V:380`. Zestaw testowy potwierdza nowe asercje ogłoszeń, lecz zatrzymuje się później na istniejącym błędzie `_lastAddedRegistration`. Nie potwierdzono komunikatu na żywo, ponieważ zakładka Pinger nie udostępniła listy pomiarów po przełączeniu; kopie buildów 243, 265, 267 i 271 także zawierały prywatne, nie publiczne powiadomienia.

Filtr został następnie zawężony do wyjątków dla rozpoznanych pingerów: `BotINFO`, klienta/nicka z nazwą „pinger” lub metadanych `HUBLIST_VERSION`/`HUBLIST_STATS`. Własne implementacje są obsługiwane bez zależności od konkretnej marki klienta. Ich wykryta sesja omija reguły filtra; zwykli użytkownicy nadal im podlegają. Ogłoszenie może wyświetlić tylko informacje faktycznie przekazane przez pingera — wersję oraz link, jeśli ma je w metadanych. Testy tej zmiany kompilują się, ale przebieg nadal zatrzymuje się na znanym błędzie `_lastAddedRegistration`. Zmieniony skrypt nie został jeszcze zainstalowany w działającym hubie.

Metadane NMDC i ADC/ADCS naszego pingera zostały skrócone: zamiast wersji z datą i osobnego `HUBLIST_DISPLAY_VERSION` wysyłane jest `HUBLIST_VERSION=v<build>` (np. `v380`) oraz link `HUBLIST_STATS`. Filtr nadal rozumie starszy format innych pingerów. Build panelu dla tej zmiany nie został jeszcze utworzony ani zainstalowany.

## Aktualizacja 15 listopada 2026 — naprawa pytań bota Ollama
W logach działającego huba występował powtarzający się `UnicodeDecodeError`: pytania zapisywane przez Lua w kodowaniu Windows były odczytywane przez skrypt Python tak, jakby zawsze były UTF-8. Skrypt `HublistOllama.py` odczytuje teraz plik jako bajty i dekoduje UTF-8, a w razie potrzeby używa lokalnej strony kodowej Windows. Test dekodowania polskiego tekstu w UTF-8 i CP1250 przeszedł, a poprawiony skrypt został przeładowany w działającym hubie.

Pełna aplikacja została skompilowana jako build **378** (`v2026.11.15.105317659`). Lokalny test rozmowy z `qwen2.5-coder:latest` zwrócił odpowiedź „Test działa.”. Po zgodzie użytkownika zrestartowano usługę Ollama; API wróciło i zgłaszało 10 modeli. Test odbył się lokalnie — należy jeszcze potwierdzić odpowiedź bota w czacie huba po poprawce.

## Aktualizacja 14 listopada 2026 — link katalogu w powiadomieniu pingera ADC/ADCS
Pinger Windows wysyła podczas wejścia na hub jego nazwę klienta, wersję i numer builda oraz link do wpisu tego konkretnego huba w Hublist.pl (dla huba z listy lokalnej jest to `hub.php?id=...`, a dla huba globalnego — wyszukiwanie po hoście). Na NMDC dane są przekazywane w `$BotINFO`; na ADC/ADCS są dołączane do deklarowanej wersji klienta. Zaktualizowany skrypt PtokaX rozpoznaje metadane w obu ścieżkach i wysyła powiadomienie operatorom huba — nie na czat publiczny — aby mogli otworzyć link do katalogu.

Pełna aplikacja Windows została skompilowana jako build **375** (`v2026.11.14.170757598`), a instalator z tym buildem znajduje się w `desktop-pinger/installer-package/PanelDirectConnectSetup.exe`. Demo skompilowano jako build **376**, ale jego ZIP nie został odświeżony, ponieważ działający proces blokował plik EXE. Test zestawu huba zatrzymał się na wcześniejszej asercji `_lastAddedRegistration`, więc nie potwierdził nowego scenariusza ADC/ADCS. To lokalne buildy — nie oznaczają wdrożenia na hosting ani konfiguracji skryptu na każdym hubie.

## Pobieralnia: aktualne wydania i starszy katalog
Pobieralnia pokazuje teraz na górze oficjalne strony wydań wybranych projektów (AirDC++, DC++ i Verlihub). Wersje i pliki są utrzymywane po stronie autorów, więc linki prowadzą do ich bieżących stron wydań zamiast kopiować nieaktualne numery wersji. Dotychczasowy katalog pozostaje dostępny w rozwijanej sekcji „Starsze pliki i pełny katalog społeczności” razem z wyszukiwaniem, kategoriami i obsługą zgłoszeń.

## Aktualizacja strony głównej — skróty do detali hubów
W pierwszej kolumnie po lewej znajduje się rząd małych, kolorowych, pikselowych ikon SVG inspirowanych estetyką Windows 98/XP, prowadzących do pięciu widoków detali: Informacje, Pomiary pingera, Użytkownicy, Statystyki huba oraz Oceny i komentarze. Ikony są wyrównane w jednej linii z etykietą „Działa”/„Nie działa” w kolumnie Status, mają podpowiedzi i etykiety dostępności. Są to oryginalne grafiki, nie kopie ikon systemowych. Zmiana jest lokalna; wymaga wgrania `index.php` i pięciu plików SVG z katalogu `assets` na serwer.

## Aktualizacja 13 listopada 2026 — przejście z ekranu startowego
Watchdog uruchamiania nie czeka już biernie na okno główne: przywraca je z minimalizacji, pokazuje na pasku zadań i aktywuje. Ekran logo zamyka się po potwierdzeniu widoczności okna. Poprawka obejmuje pełną wersję i demo; wymaga sprawdzenia na komputerze użytkownika.

## Aktualizacja 13 listopada 2026 — spójne komunikaty ADC i NMDC
Mostek ADC/ADCS przekazuje teraz klientowi komunikaty silnika PtokaX, w tym komplet sekcji „Twoje informacje”, a przed wysłaniem zmienia nazwę wewnętrznego protokołu NMDC na ADC lub ADCS odpowiednio do endpointu. Dzięki temu klienci obu protokołów otrzymują te same szczegóły logowania, z poprawną nazwą aktywnego protokołu. `adc://host:1511` nadal oznacza ADC bez TLS; szyfrowane połączenie wymaga `adcs://` i portu ADCS.

Uzupełniono mostek o buforowanie komunikatów huba, które pojawiają się przed własnym wpisem klienta ADC na liście użytkowników. Po wysłaniu `BINF` mostek opróżnia kolejkę, dzięki czemu powitanie i dalsze informacje logowania nie giną z powodu różnicy kolejności ramek między NMDC a ADC. W komunikacie o połączeniu niezabezpieczonym używana jest nazwa rzeczywistego endpointu (ADC/ADCS), nie wewnętrznego połączenia mostka. Zmiana jest wspólna dla pełnej wersji i demo; wymaga kompilacji oraz testów przed wydaniem.

## Funkcje rozwijane w projekcie
- Katalog Hublist.pl przyjmuje zgłoszenia hubów, umożliwia ich moderację, publikuje listę XML i skompresowaną BZip2 oraz pokazuje wyniki pomiarów. Osobny HublistGlobal gromadzi dane z zewnętrznych feedów i nie zatwierdza ich automatycznie w katalogu głównym.
- Pinger WWW i sparowany pinger Windows komunikują się z API przez HTTPS. Obsługują NMDC, NMDCS, ADC i ADCS oraz harmonogram pomiarów. Kolejka zleceń pingów została usunięta: automatyczne pomiary odbywają się według interwału, a ręczny pomiar z aplikacji Windows uruchamia się bezpośrednio. Zakładka „Do sprawdzenia” pokazuje huby, których termin pomiaru już nadszedł; można usunąć pojedynczy hub albo wyczyścić całą bieżącą listę. Pominięte huby pozostają w katalogu, nie są automatycznie sprawdzane przez tę aplikację i można je przywrócić. Aplikacja Windows może równolegle mierzyć do czterech hubów. Pinger WWW można niezależnie włączyć lub wyłączyć w ustawieniach administratora. Wyniki zawierają dostępne informacje o stanie, użytkownikach, share i TLS. Szczegóły huba pokazują administratorowi i zalogowanemu właścicielowi 7-dniowy dziennik przydzielenia pomiaru, prób połączenia i handshake'u, ponowień, zmian protokołu, wyniku albo przerwania z powodem.
- Wbudowany hub jest częścią silnika DcHubList. Obsługuje NMDC/NMDCS, a most aplikacji udostępnia także ADC/ADCS. Rozwijane są ustawienia endpointów i certyfikatów, zarządzanie kontami i użytkownikami, skrypty Lua/Python, bot Trivia, logi oraz integracja z zaporą.
- Klient pingerDC ma wielohubowe sesje z osobnym czatem i listą użytkowników, wyszukiwanie, lokalny indeks udostępnionych plików, listy plików i kolejkę transferów. Dostępne są ścieżki NMDC oraz ADC, a pobieranie sprawdza TTH, jeśli hash jest dostępny.
- Instalator przygotowuje aplikację i może opcjonalnie skonfigurować XAMPP, witrynę lokalną, autostart wybranych modułów oraz reguły Zapory Windows.

## Usprawnienia z ostatnich prac
14 listopada 2026 r. zintegrowano rejestrację kont DC z Hublist.pl. Komendy `/register <e-mail> <hasło>` i `+regme <e-mail> <hasło>` wymagają TLS. Konto strony jest tworzone jako `approved`/`member`, a konto huba lokalnie otrzymuje profil `Reg`; konta administratorów strony nie są nadawane przez tę ścieżkę. Przełącznik SQLite/`RegisteredUsers.xml` pozostaje wyborem wyłącznie lokalnego magazynu PtokaX. Zbudowano lokalnie pełny build 370 i Demo 371. Nie wdrożono zmian API na hosting ani nie potwierdzono przepływu na żywym hubie; testy huba zatrzymały się na istniejącej asercji skryptu Lua, a lint PHP nie był dostępny.

14 listopada 2026 r. dodano w pełnej aplikacji Windows lokalnego bota AI `Ollama` w **DcHub → Boty**. Bot jest wewnętrznym botem PtokaX, ma nick `Ollama` i oznaczenie operatora (kluczyk); nie wymaga hasła konta DC. Osobna podzakładka **DcHub → Ollama** pobiera listę modeli z lokalnego API (`127.0.0.1:11434`) i pozwala wybrać model używany przez bota. Przy braku własnego wyboru nadal używany jest `qwen2.5-coder:latest`. Pytania odbiera callback Lua PtokaX i przekazuje je do procesu Python przez plik kolejki, bez zależności od kompresji NMDC. Generowanie działa w tle, więc odpowiedź może potrwać. Model nie ma przez tę integrację dostępu do Google ani bieżącego Internetu. Demo nie udostępnia tej funkcji. Wybór modelu skompilowano w buildzie 356, a poprawkę ścieżki odbioru pytań w pełnym buildzie 357. Po zgłoszeniu pozostawania kolejki w stanie zajętym dodano timeout Lua 240 sekund oraz reset blokady po odebraniu odpowiedzi; poprawkę skompilowano w buildzie 364. Demo przebudowano jako build 365; nie zawiera bota Ollama. Metadane wejścia pingera zawierają numer aktualnego builda oraz dokładny URL katalogu właściwy dla mierzonego huba; globalny URL zachowuje wyszukiwanie po hoście i parametr zakresu `polish=1`, jeśli to hub z polskiej listy.

Najnowsze paczki Windows skompilowano 13 listopada 2026 r.: pełny build **331** i demo **332**. Ekran startowy pokazuje etapy inicjalizacji wraz z czasem. Watchdog aktywnie przywraca, pokazuje i aktywuje okno główne, po czym zamyka ekran startowy; poprawka oczekuje na próbę startu u użytkownika. W demo pominięto odtwarzanie katalogów i wczytywanie indeksu share klienta DC, którego ta wersja nie udostępnia. Pliki są przygotowane lokalnie — nie oznacza to instalacji na komputerze użytkownika ani publikacji witryny.

Pełna wersja zyskała rozszerzoną kontrolę instalacji demo: przy każdym heartbeat demo raportuje przez HTTPS skonfigurowane porty TCP NMDC/NMDCS/ADC/ADCS, dodatkowy NMDC i REG oraz stan uruchomienia huba. Pełna wersja pokazuje te dane przy IP i stanie instalacji. To deklaracja konfiguracji, nie zdalny test osiągalności portu. W karcie KontrolaDemo wersji demo umieszczono informację o raportowanych danych.

Witryna szczegółów huba dzieli teraz treść na osobne widoki **Informacje**, **Pomiary pingera**, **Użytkownicy**, **Statystyki huba** i **Oceny i komentarze** pod parametrami `view=info`, `view=ping`, `view=users`, `view=stats` i `view=reviews`. Oceny są ostatnie. Lista użytkowników pokazuje nazwę i wersję klienta wyłącznie wtedy, gdy pinger otrzyma je od huba. API i zapis bieżącej listy obsługują te dane, zachowując zgodność ze starszymi zgłoszeniami. Zmiany witryny są lokalne i wymagają osobnego wdrożenia na hosting.

Komunikat powitalny huba rozróżnia rzeczywisty protokół NMDC, NMDCS, ADC lub ADCS. Mostek przekazuje też do ADC/ADCS komplet komunikatów informacyjnych PtokaX i poprawia w nich nazwę protokołu, zamiast ujawniać wewnętrzne połączenie mostka NMDC.

Witryna Hublist.pl korzysta ze strefy `Europe/Warsaw` do prezentacji dat i godzin oraz wyznaczania dnia dla licznika odwiedzin. Zmiana czasu CET/CEST jest automatyczna; dane czasowe w bazie pozostają w UTC.

Na prośbę użytkownika aplikacja pokazuje teraz ekran startowy z animowanym paskiem postępu podczas budowania głównego okna. Zmiana znajduje się w lokalnym buildzie 297 i demo 298.

Na podstawie zrzutu AirDC++ usunięto z wysyłanych ramek ADC/ADCS literał `MS`, który klient wyświetlał jako część wiadomości (np. `MS[WP]`). Poprawka obejmuje bezpośredni hub, mostek z silnikiem oraz klienta DC; test klienta przeszedł 237 asercji.

13 listopada 2026 r. poprawiono tabelę **DcHub → Użytkownicy**: zamiast dwuliterowego kodu kraju wyświetla ikonę flagi z osadzonego zestawu grafik. Kraj jest nadal rozpoznawany na podstawie adresu IP; przy braku poprawnego adresu lub danych GeoIP nie pokazuje się fałszywa flaga. Uzupełniono też przełącznik bota Aktualności: checkbox natychmiast zapisuje stan, a brak poprawnego ustawienia `enabled=true` wyłącza publikowanie. Bot nadal jest rejestrowany i widoczny na hubie, lecz przy wyłączeniu nie wysyła ogłoszeń ani wpisów; kolejka pozostaje zachowana.

Test selektywny ustawień i logiki Lua Aktualności przeszedł. Zmiany aplikacji zbudowano jako pełny build 301, demo 302 i instalator. Nie potwierdzono jeszcze działania po instalacji na hubie użytkownika; pakiety pozostają lokalne.

Po teście z AirDC++ doprecyzowano obsługę CID: odpowiedź `BINF` musi zwrócić dokładnie `ID` podane przez klienta. Analiza PtokaX ujawniła, że lista logowania jest wysyłana w kolejności `$NickList`, `$MyINFO`, `$OpList`; własne `BINF` musi więc nastąpić dopiero po obsłużeniu operatorów, nie tylko po `$NickList`. Mostek zachowuje CID i `OP1` klienta, a test wymaga obecności operatora przed własnym końcowym `BINF`. **Poprawka nie jest w buildzie 251; kompilacja, test integracyjny i ponowna próba AirDC++ pozostają do wykonania.**

12 listopada 2026 r. poprawiono obecność ADC/ADCS w bramce huba. Każda ramka `BINF`, także ramka własnego użytkownika po zalogowaniu, zawiera teraz CID (`ID`). Brak identyfikatora we własnej obecności pozostawiał AirDC++ w stanie `IDENTIFY` i uniemożliwiał wysyłanie na czat główny, mimo że lista użytkowników była już widoczna. Test integracyjny sprawdza CID własny i użytkowników współdzielonych. Zbudowano demo build 236 oraz pełny build 237; lokalna pełna aplikacja została zaktualizowana i uruchomiona ponownie. **Wdrożenie na zdalnym hostingu nie zostało wykonane.**

W pracach z 5–8 listopada 2026 r. rozwiązano kilka problemów, które wpływały na działanie modułów. Dla klienta NMDC poprawiono kodowanie bajtowego klucza handshake'u, ponieważ interpretowanie go jako UTF-8 przerywało część połączeń P2P. Uporządkowano kolejność poleceń handshake'u i dodano rozszerzenia HubINFO/HubTopic. Harmonogram pingera respektuje interwał z API; pomiary są przydzielane na bieżąco, bez kolejki FIFO, z blokadą przed równoległym pomiarem tego samego endpointu. Zakładka „Do sprawdzenia” pokazuje wpisy wymagalne, pozwala wykluczyć pojedynczy hub albo wyczyścić całą listę oraz przywracać pominięte pozycje; wykluczenia są per sparowana aplikacja Windows i nie usuwają huba z katalogu. Rozdzielono ustawienia i endpointy NMDC/NMDCS/ADC/ADCS, a reguły zapory powiązano z faktycznie włączonymi protokołami i skonfigurowanymi portami.

W karcie **Pinger → Tag pingera** można skonfigurować lokalne domyślne tagi NMDC/NMDCS i ADC/ADCS dla wszystkich pomiarów tej aplikacji. Tag NMDC edytuje się w pełnym formacie, a pola ADC obejmują nazwę aplikacji i wersję. Walidacja wymaga zachowania tożsamości HublistPinger i odrzuca nieprawidłowe znaki protokołu. Ustawienia są zapisywane lokalnie; puste pola pozostawiają bieżące wartości profilu serwera, a wypełnione zastępują także indywidualne tagi skonfigurowane dla huba. Zmiana weszła do lokalnie uruchomionego builda 226. Artykuł zaktualizowano lokalnie i wymaga osobnego wdrożenia na hosting.

## Widok klienta pingerDC
![Interfejs klienta DC w aplikacji Panel Direct Connect](content-pages/images/dchublist/client.png)

Dodano też dziennik diagnostyczny na szczegółach huba: administrator i zalogowany właściciel widzą przez 7 dni przydział, etapy połączenia i handshake'u, ponowienia, wynik i zgłoszony powód przerwania. Aplikacja buforuje etapy i wysyła je z wynikiem, aby nie spowalniać samego pomiaru. Nagłe zamknięcie aplikacji lub utrata sieci może pozostawić cykl bez końcowego komunikatu; w takim wypadku dokładnej przyczyny nie da się ustalić.

Domyślne porty TCP ujednolicono na NMDC 411, NMDCS 1411, ADC 1511 i ADCS 1512. To wartości początkowe aplikacji, nie obowiązkowe porty protokołów. Zmiana domyślnej wartości nie nadpisuje istniejącej konfiguracji. Reguła zapory Windows nie otwiera portu w routerze i nie gwarantuje dostępności z Internetu.

Interfejs klienta DC uporządkowano wokół paska narzędzi, kart poszczególnych hubów, statusu połączenia, listy użytkowników i stale widocznej kolejki transferów. Kolor karty rozróżnia połączenie, próbę połączenia i błąd. AirDC++ służył jako odniesienie dla układu i zachowania; kod ani grafiki tego projektu nie zostały skopiowane.

## Trudności techniczne, które udało się rozwiązać
- Rozdzielenie czterech protokołów i ich endpointów wymagało spójnych zmian w silniku DcHubList, pingerze, kliencie, API, konfiguracji i zaporze. ADC/ADCS są obsługiwane przez dodatkowy most aplikacji, zintegrowany ze wspólnym stanem huba.
- Komunikacja DC jest wrażliwa na kodowanie, kolejność handshake'u, identyfikatory sesji i kierunek połączenia. Testy symulowanych peerów pomogły wykryć m.in. niepoprawne kodowanie klucza NMDC i błędne użycie pola portu ADC.
- Łączenie z hubem nie wystarcza do działania P2P. Dla transferów znaczenie mają tryb aktywny/pasywny, połączenie zwrotne, lokalna zapora, publiczny adres i przekierowanie routera. Każdy z tych elementów wymaga oddzielnej diagnostyki.
- Ochrona certyfikatów nie opiera się na samym odcisku podanym przez zgłaszającego: certyfikat jest pobierany z endpointu podczas pomiaru, a administrator może zatwierdzić odcisk odebrany z tego połączenia.

## Szybki ping WWW i najnowsza kompilacja
Build 195 pełnej aplikacji Windows został skompilowany lokalnie 8 listopada 2026 r. Test silnika przeszedł, `test-hub-server.ps1` wykonał 581 asercji, a `test-dc-client.ps1` 228. Powstały paczki Windows i instalatora. Nie podmieniono jednak działającej aplikacji ani nie potwierdzono wdrożenia jej na komputerach użytkowników.

W listopadzie 2026 r. dodano w statystykach hubów wykresy czasu odpowiedzi pingera dla zakresów od 1 godziny do 5 lat. Każdy punkt odpowiada zapisanemu pomiarowi; czerwony punkt oznacza brak odpowiedzi. Retencję historii pingera zwiększono do 1826 dni. Dane usunięte wcześniej po 90 dniach nie są możliwe do odzyskania. Panel administratora pokazuje aktywne konta jako linki do profili, z oznaczeniem roli administratora. Użytkownik może sam wybrać, czy publiczny profil ujawnia opis, e-mail lub kontaktowy link HTTPS. W DCHub → Użytkownicy przy fladze pokazywana jest pełna nazwa kraju. Końcowe kompilacje to pełna wersja **339** i demo **340**; test klienta DC przeszedł 237 asercji, a test silnika PtokaX przeszedł. Test hub-server zatrzymał się na wcześniejszej asercji Lua. Instalator zbudowano, a ZIP utworzono przez `tar` z powodu blokady pliku `python314.zip` dla `Compress-Archive`. Nie wdrożono zmian na hosting ani na urządzenie użytkownika.

Dodano także oddzielne szybkie pingowanie z witryny: właściciel może zmierzyć przypisany mu hub, a administrator dowolny hub. Pomiar uruchamia się bezpośrednio przez PHP na stronie, bez kolejki, crona i udziału aplikacji Windows; obowiązuje limit jednego szybkiego pomiaru na hub co 5 minut. Administrator może też w Ustawienia → Pinger jednorazowo sprawdzić jeden adres publiczny wskazany razem z protokołem i portem. Test używa widocznego nicku pingera bez wysyłania zapisanego hasła. Gdy adres pasuje do huba lokalnego, aktualizuje jego status, pełne zagregowane statystyki i historię pomiarów. Lista użytkowników nie jest zachowywana. Wyniki szybkich pingów WWW i administratora są też w zakładce Oczekujące przez 24 godziny, gdzie można usunąć sam wpis pomiaru; zgłoszenie huba usuwa się osobno. Strona główna „Najnowsze zgłoszenia” pokazuje zgłoszenia REG przez 24 godziny od utworzenia oraz szybkie pingi WWW i administratora przez 3 minuty. Zwykłe pomiary aplikacji Windows nie tworzą tam wpisów. Zgłoszenie REG ze statusem oczekującym pozostaje do moderacji i nie jest zatwierdzane przez pomiar. Przy wpisie wyświetlane są źródło oraz dostępne statystyki ostatniego pomiaru: status działania, użytkownicy, udostępnione dane, operatorzy i czas odpowiedzi. Ten sam host i port pokazujemy raz, z najnowszym zdarzeniem; po wygaśnięciu wpis znika tylko z tej sekcji. Zmiany lokalne wymagają wdrożenia na hosting.

## Jak czytać historię wydań
Dziennik prac opisuje zmiany i wyniki testów dla konkretnych etapów, a nie pełny zapis rozmów ani gwarancję, że każda paczka jest zainstalowana u użytkowników. Testy builda i lokalny lint nie dowodzą wdrożenia na produkcji. Licznik w `desktop-pinger/build-count.txt` oznacza numer kompilacji, nie numer wdrożonej wersji. Przed aktualizacją strony lub programu trzeba sprawdzić, które pliki i paczki zostały faktycznie opublikowane.

## Historia projektu w skrócie
Projekt rozwijał się od katalogu Hublist.pl i pomiarów dostępności hubów w stronę zestawu współpracujących usług i narzędzi. Poniższe etapy są podsumowaniem dziennika prac oraz zapisanych testów, a nie listą każdego commita ani pełnym zapisem rozmów.

### Katalog, zgłoszenia i pomiary
Rozwijano zgłaszanie hubów, moderację, eksport listy XML/BZip2, statystyki, API dla sparowanej aplikacji i HublistGlobal. Pomiary rozszerzono o cztery protokoły NMDC, NMDCS, ADC i ADCS, dane o TLS oraz historię wyników. Dodano oddzielne pingi administratora i szybkie sprawdzanie WWW, informacje o źródle zgłoszenia/pomiaru, widok wyników w moderacji oraz 7-dniową diagnostykę etapów połączenia. Usunięto kolejkę ręcznych zleceń: automatyczne sprawdzanie odbywa się według interwału, a kliknięcie huba uruchamia pomiar bezpośrednio. Wykluczenie z automatycznych pomiarów aplikacji Windows nie usuwa wpisu z katalogu ani nie steruje niezależnym pingerem WWW.

### Aplikacja Windows, klient DC i instalator
Panel Direct Connect rozbudowano o pinger, klienta pingerDC, wbudowany hub DcHubList, serwer REG, narzędzia sieciowe oraz instalator lokalnej strony/XAMPP. Klient otrzymał wielohubowe karty, czaty i listy użytkowników, wyszukiwanie NMDC, indeks share, listy plików oraz wybrane operacje transferu z weryfikacją TTH. Instalator pozwala dobrać moduły i opcjonalnie przygotować XAMPP, autostart oraz reguły zapory. Demo jest osobnym, ograniczonym wariantem; jego licencja nie jest parowaniem pingera.

### DcHub, protokoły i administracja
Silnik DcHubList zintegrowano z aplikacją Windows. Dodano konta i profile, moderację, komendy i menu kontekstowe, MOTD, historię czatu, skrypty Lua/Python, kopie zapasowe, TLS oraz boty. ADC/ADCS rozwijano osobno i zintegrowano przez mostek z tym samym stanem huba; testy obejmują logowanie i współdzieloną obecność dla wybranych przepływów. Komenda `!hublist` służy do ręcznego jednorazowego zgłoszenia i nie powinna samoczynnie wysyłać powtórek. DcHubList, REG i Zapora Windows to oddzielne funkcje.

### Diagnostyka, bezpieczeństwo i jakość wydań
W trakcie prac poprawiano kolejność i kodowanie handshake'ów, parsing statystyk, zapisy wyników API, błędy synchronizacji i problemy procesu budowania. Do diagnozy dodano logi, bezpieczniejsze obsługiwanie brakujących metryk, weryfikację TTH i jawne informacje o ograniczeniach testów. Szczegóły błędów są podzielone na [pinger](/article.php?slug=panel-bledy-pinger), [klienta DC](/article.php?slug=panel-bledy-klient-dc), [DcHub](/article.php?slug=panel-bledy-dchub) i [zaporę](/article.php?slug=panel-bledy-zapora), z indeksem w [głównym rejestrze](/article.php?slug=panel-program-bledy).

### Najnowszy etap: bot Aktualności i kanały RSS
Operator `Aktualnosci` pobiera RSS w tle, poza wątkiem huba. Limit konfiguracji zwiększono do 100 kanałów, a trwałą kolejkę rozszerzono do 5 050 pozycji. Każdy kanał jest pobierany sekwencyjnie z limitem czasu 5 sekund i rozmiaru odpowiedzi 512 KB; odczytywanych jest do 50 wpisów na kanał. Pierwszy odczyt zapamiętuje bieżącą zawartość bez publikowania starego backlogu, a kolejne wysyłają nowe pozycje. Co domyślne 90 minut bot wybiera do 50 najnowszych wpisów łącznie ze wszystkich źródeł. Publikuje nazwę źródła, nagłówek i link na czacie albo w PM do użytkowników online, maksymalnie 5 nagłówków na minutę.

### Transfery DC nie wymagają TLS huba
Filtr treści nie blokuje już `ConnectToMe`, `MultiConnectToMe` ani `RevConnectToMe` z powodu statusu konta lub TLS. TLS pozostaje wymogiem logowania i rejestracji; listy plików i dane transferu są wymieniane bezpośrednio przez klientów P2P, a filtr huba nie skanuje zawartości listy. Połączenie obejmujące Roota/Mastera/operatora nie zwiększa licznika automatycznych blokad rozłączeń tej pary przez 3 minuty. Test Lua przeszedł, lecz transfer rzeczywistych plików z dwóch klientów pozostaje do weryfikacji.

W buildzie 225 domyślne źródła obejmują Onet, WP, TVN24, WP SportoweFakty, Przegląd Sportowy, film.org.pl i PISF. W aktywnej konfiguracji zachowano ponadto Interię, RMF24, Rzeczpospolitą, Niezależną i Wieści24 — łącznie 12 sprawdzonych kanałów. TVP Sport usunięto po odtworzeniu błędu: serwer zwracał HTTP 200, ale XML zawierał niepoprawny HTML (`<br>` przed `</p>`), który przerywał parsowanie; sprawdzone alternatywne adresy zwracały 404. Polsat Sport nie dodano, ponieważ sprawdzony URL zwracał stronę HTML, a nie RSS.

Po buildzie 225 dodano osiem sprawdzonych kanałów do aktywnej konfiguracji: Hugging Face i MIT Technology Review AI (sztuczna inteligencja), Cloudflare, Docker, The Register i Ubuntu (Internet oraz serwery), GitHub Changelog (wydania oprogramowania) i AntyWeb (polskie wiadomości technologiczne). Każdy z nich odpowiada poprawnym XML-em z wpisami HTTPS i mieści się w limicie 512 KB. OpenAI News sprawdzono, ale nie dodano, bo jego kanał przekracza limit rozmiaru. Te same osiem źródeł wpisano do domyślnych ustawień aplikacji, aby znalazły się w następnej kompilacji. Zmiany aktywnej konfiguracji stosują się bez restartu; nowej kompilacji nie wykonywano.

W buildzie 227 dodano przycisk **Aktualizuj tag** w zakładce **Pinger → Tag pingera**. Edycja pól jest robocza do zatwierdzenia; przycisk waliduje i zapisuje lokalne ustawienia dla kolejnych pomiarów. Pełny tag NMDC/NMDCS jest odrębny od nazwy i wersji ADC/ADCS. Test klienta: 237 asercji.

W buildzie 228 naprawiono zgłaszany błąd pobierania The Register: dotychczasowy URL zwracał HTTP 302, którego klient RSS nie obsługiwał. Domyślna konfiguracja wskazuje teraz bezpośrednio końcowy endpoint API, a pobieranie bezpiecznie obsługuje maksymalnie pięć przekierowań do HTTPS na porcie 443. Aktywna lokalna konfiguracja RSS została również zmieniona bez restartu. Testy: 598 asercji huba/RSS, 237 asercji klienta; końcowy kanał odpowiedział HTTP 200, zawierał 50 wpisów i miał 299 270 bajtów.

### Build 228 — 10 listopada 2026
Standardowy build `v2026.11.10.135824822`, SHA-256 EXE `3CAB08548BA0DE50D9B3D9867B017C6FEDDE65F91800C84375530C062384B597`, został skompilowany i zweryfikowany. Pakiet znajduje się w katalogu staging `%TEMP%\PanelDirectConnect-Standard-Build`; **nie został jeszcze zainstalowany ani uruchomiony zamiast poprzedniej wersji**. Zmiany artykułów są lokalne i wymagają osobnego wgrania na hosting.

Po zgłoszeniu, że przycisk **Aktualizuj tag** jest niewidoczny, ustalono, że panel ustawień mógł ucinać dolny wiersz. Poprawiono automatyczne dopasowanie wysokości i przewijanie zakładki. Zmiana jest w buildzie 229; test huba przeszedł z 598 asercjami. Build 229 jest skompilowany, ale nie został jeszcze zainstalowany ani uruchomiony.

Skrócono też osobny komunikat HublistDcHub wysyłany przy dołączeniu użytkownika: zamiast etykiety „Wersja”, pełnego opisu systemu Windows i szczegółów share/liczby użytkowników pokazuje teraz wersję, krótki identyfikator systemu (np. `Win10` lub `Win11`), niezmieniony czas pracy oraz `HublistDCHUB mod` z datą. Nie jest to MOTD: szczegółowe statystyki pozostają w MOTD i w komendzie `!staty`. Zmiana wymaga następnej kompilacji i nie została jeszcze wdrożona do działającej aplikacji.

### Build 225 — 10 listopada 2026
`test-hub-server.ps1` przeszedł z 593 asercjami. Pełną aplikację Windows zbudowano jako build 225 (`v2026.11.10.123311223`), SHA-256 EXE: `E3F8CF9855BF2A74A2DAC73D7891353107DED076BDBF7144FAB7899B3FA1CD97`; zgodność pliku w paczce Windows ZIP zweryfikowano. Po kontrolowanym restarcie build 225 działa lokalnie, a hub ponownie nasłuchuje. Nie oznacza to wdrożenia na innych komputerach ani aktualizacji treści Hublist.pl. Zmiany artykułów są zapisane lokalnie w plikach `content-pages/program/` i wymagają osobnego wgrania na hosting.

### Rozbudowa bazy Trivia — 10 listopada 2026
Baza Trivia została rozbudowana do 15 000 pytań w 56 kategoriach. Obejmuje m.in. powiaty, polskich medalistów olimpijskich, filmy, kulturę i literaturę, królowe, monarchów oraz ważne postacie. Zachowano 5 219 pytań o miejscowości. W trybie mieszanym kategorie mają równą szansę, pytania losowane są z ich własnych pul, a kategoria nie powtarza się bezpośrednio w kolejnej rundzie. `+trivia ile` i `+trivia kategorie` dzielą listę na krótsze wiadomości; `+trivia start <kategoria>` nadal pozwala wybrać temat. Dane pochodzą m.in. z GeoNames PL (CC BY 4.0) oraz Wikidata (CC0); część automatycznie zestawionych pytań wymaga dalszej redakcji. `test-hub-server.ps1` przeszedł z 591 asercjami. Zbudowano lokalnie pełną aplikację Windows build 223 (`v2026.11.10.020707951`), paczkę Windows i pakiet instalatora; sumy SHA-256 aplikacji w paczkach są zgodne. Nie oznacza to wdrożenia aplikacji na hubie użytkownika ani aktualizacji treści CMS na hostingu. Zobacz [status i dalsze testy](/article.php?slug=panel-program-status).

## Stan odnotowany 10 listopada 2026
`test-hub-server.ps1` przeszedł z 591 asercjami; pełną aplikację Windows zbudowano jako build 223 (`v2026.11.10.020707951`). Utworzono paczki ZIP wersji Windows i instalatora, a zgodność plików EXE w paczkach zweryfikowano sumą SHA-256. Kompilator zgłosił dwa ostrzeżenia CS0649 w istniejących polach. Nie podmieniono działającej aplikacji ani nie potwierdzono wdrożenia na produkcyjnym hubie. Aktualizacja lokalnych treści strony wymaga osobnego wdrożenia plików WWW. Zobacz [status i dalsze testy](/article.php?slug=panel-program-status).
