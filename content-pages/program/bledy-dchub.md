## Zakres
Historia problemów wbudowanego DcHubList: silnika huba w aplikacji, protokołów, kont, komend, skryptów, REG i certyfikatów. Silnik rozwijany jako DcHubList bazuje na kodzie upstream PtokaX; nazwa upstream pozostaje w opisach kompatybilności i licencji. Opisujemy zachowanie potwierdzone w testach; nie zakładamy, że lokalny build jest już uruchomiony na cudzym komputerze.

### Rejestracja huba wymaga e-maila i integruje konto Hublist.pl
Aktualny kod zmienia składnię na `/register <e-mail> <hasło>` lub `+regme <e-mail> <hasło>`. Połączenie musi być TLS. Najpierw wysyłana jest rejestracja HTTPS; dopiero odpowiedź sukcesu pozwala utworzyć konto PtokaX o profilu `Reg`. Konto witryny ma status `approved` i zwykłą rolę `member`, nie rolę administratora. Błąd API blokuje utworzenie lokalnego konta, a konflikt nicku/e-maila jest zgłaszany użytkownikowi. Integracja nie synchronizuje kont już istniejących ani nie zapewnia SSO. Przełącznik SQLite w panelu zmienia wyłącznie lokalny magazyn kont PtokaX, nie wyłącza API. Silnik i Windows-EXE zbudowano lokalnie: pełny build 370, Demo 371. Wymaga wdrożenia `hub_account_api.php` wraz z `common.php` oraz testu na koncie testowym; lokalne zmiany nie oznaczają wdrożenia na hosting. Walidacja PHP nie została wykonana, ponieważ PHP CLI nie jest dostępne.

## Silnik i protokoły

### Bucard nie pojawia się albo nie wysyła żartów
Bucard jest zarządzanym skryptem Lua PtokaX. W panelu **DcHub → Boty** użyj „Zainstaluj / odśwież Bucarda”, ustaw interwał (1–1440 minut, domyślnie 20) i zapisz; przyciskiem „Włącz/Wyłącz Bucarda” zmienisz stan. Zmiany zapisane podczas działania lokalnego huba przeładowują skrypty. „Odśwież listę” pokazuje stan pliku, nie potwierdza jeszcze, że bot skutecznie zarejestrował się w PtokaX. Sprawdź log huba pod kątem błędu rejestracji lub nieprawidłowego pliku ustawień `scripts/HublistBucardSettings.txt`. Jeśli nick jest zajęty, zmień nick kolidującego użytkownika/skryptu. Początkowa pula ma 105 autorskich żartów i nie powtarza bezpośrednio ostatniego. Żart pojawia się dopiero po upływie ustawionego interwału. Pełny Panel skompilowano lokalnie jako build 433; test klienta DC przeszedł 243 asercje. Test integracyjny huba zatrzymał się na znanym późniejszym błędzie dynamicznej rejestracji bota Aktualności, więc nie oznaczamy całego zestawu jako zaliczonego. Build nie został wdrożony na hosting ani zainstalowany na działającym hubie.

### Tag wersji huba i botów
Wersja aktualnego huba to `HublistDcHub v600`; boty powinny nadawać tag `HublistDcHub V:600,M:A,H:0/0/0,S:0`, a w ADC być widoczne jako `APHublistDcHub VE600 SS0 SL0`. Numer wersji statystyk, taga silnika i skryptów Lua pochodzi z jednego źródła (`HubSoftwareVersionNumber`), więc nie ustawia się go oddzielnie dla poszczególnych botów. Po zmianie wersji w źródle wszystkie nowe lub aktualizowane skrypty otrzymają zgodny tag. Wymaga potwierdzenia obecności botów i nowych tagów w rzeczywistych ramkach PtokaX.

### Trivia działała, ale jej nick nie pojawiał się na liście
Opis przekazywany przez `Core.RegBot` przekraczał limit PtokaX wynoszący 64 bajty, a panelowa instalacja skryptu nie podstawiała placeholdera aktualnej wersji. Skrócono opis do „Quiz Polski”, zachowując tag z aktualną wersją huba. Świeża konfiguracja i instalacja z panelu podstawiają wersję ze wspólnego źródła. Test integracyjny sprawdza taga względem wersji silnika. Pełne buildy i Demo muszą być przebudowane po zmianie wersji, a działający hub wymaga przeładowania skryptów.

### Alert pingerów nadal pojawiał się na czacie publicznym
Aktualny źródłowy filtr wysyła alerty pingerów prywatnie do profili operatorów; sam alert `*** Pinger z IP...` nie jest wysyłany przez jego ścieżkę publicznego czatu. Przy publicznym komunikacie należy sprawdzić, czy aktywny PtokaX załadował aktualny `HublistDcHubContentFilter.lua`, czy jego start nie kończy się błędem oraz czy nie działa druga/niestandardowa kopia filtra. Przy nowej konfiguracji aktualny filtr jest instalowany jako zarządzany skrypt. Nie potwierdzono jeszcze źródła komunikatu na działającym hubie użytkownika, więc nie należy traktować samego builda jako dowodu naprawy środowiska już uruchomionego.

### Operatorzy potrzebują prywatnego audytu ruchu huba
Wiadomości czatu publicznego i PM, użycie komend przechwytywanych przez skrypt, wejścia/wyjścia, kontrole, blokady pingera i filtra oraz wyniki samodzielnej rejestracji są raportowane prywatnie przez PM do każdego profilu z uprawnieniem `IsOperator`, w tym Master/Admin/Op. Użycie wyłącznie `Core.SendPmToOps` mogło nie objąć Mastera, dlatego skrypt enumeruje profile i wysyła PM profile-po-profilu. Natywne raporty pingerów PtokaX są wyłączane (`ReportPingers`), aby nie dublowały prywatnego alertu na czacie publicznym. Hasło i e-mail podawane w `/register` lub `+regme` są redagowane przed wysłaniem kopii operatorom. Dostarczenie PM wymaga, aby operator był online. Skrypt nie może rejestrować poleceń, których PtokaX nie przekazuje jego callbackom.

### Gość nie mógł pobierać plików od użytkownika zarejestrowanego
Filtr odrzucał żądania P2P gość→konto zarejestrowane, mimo że TLS huba dotyczy logowania/rejestracji, a nie osobnego połączenia między klientami. Reguła została usunięta dla `ConnectToMe`, `MultiConnectToMe` i `RevConnectToMe`: filtr nie blokuje już na tym etapie połączenia klient-klient ze względu na konto lub TLS. Sama lista plików i dane transferu są wymieniane bezpośrednio przez klientów; filtr huba nie skanuje zawartości listy. Gdy żądanie obejmuje Roota/Mastera/operatora, filtr pomija dla tej pary automatyczną blokadę za serię rozłączeń przez 3 minuty, aby błędy lub zamknięcia transferu nie karały pobierającego. Limit 15 rozłączeń w 10 minut nadal działa poza takim transferem. Test Lua obejmuje dopuszczenie żądań P2P i brak tymczasowej blokady w tym przypadku; **rzeczywisty transfer między dwoma klientami nadal wymaga testu na żywo**.

### Bot Ollama nie odpowiada na hubie
Bot w pełnej aplikacji odpowiada na wiadomości rozpoczynające się od `Ollama, `; pytanie odbiera callback Lua PtokaX i przekazuje je do procesu Python przez plik kolejki, więc odbiór nie zależy od kompresji NMDC. Wymaga działającej lokalnej usługi Ollama pod `127.0.0.1:11434` oraz modelu pobranego na komputerze z hubem. W **DcHub → Ollama** użyj „Odśwież modele”, wybierz dostępny model i zapisz wybór. Skrypt co 30 sekund sprawdza API i wybrany model; w **DcHub → Logi** powinien pojawić się status Ollamy. Po przyjęciu pytania bot potwierdza na czacie, że je przetwarza, a log pokazuje początek i koniec generowania lub błąd. Sprawdź, czy Ollama działa na tym samym komputerze co hub; listę modeli można też sprawdzić poleceniem `ollama list`. Odpowiedź jest generowana asynchronicznie. Jeśli bot stale odpowiada „Mam teraz za dużo pytań”, w pełnej aplikacji z poprawką Lua po 240 sekundach bez odpowiedzi powinien zgłosić przekroczenie czasu i zwolnić kolejkę; potem sprawdź log Pythona oraz, czy istnieje `scripts/HublistOllamaRequest.txt`. Nie usuwaj pliku w trakcie działania huba bez jego zatrzymania. Bot nie wyszukuje w Google ani w Internecie. Upewnij się, że bot jest włączony w **DcHub → Boty**. Integrację zawiera tylko pełna aplikacja, Demo jej nie udostępnia. Zmiana timeoutu wymaga nowego builda pełnej aplikacji i ponownego załadowania skryptów huba; działanie na żywo należy potwierdzić pytaniem testowym.

### Ekran startowy pozostawał widoczny po zakończeniu ładowania
Przy długiej inicjalizacji pasek mógł dojść do 95%, a ekran pozostawać widoczny mimo gotowości aplikacji. Zamknięcie przeniesiono na moment po zdarzeniu `Shown` głównego okna: ekran pokazuje 100% i znika krótko po pokazaniu aplikacji. Poprawkę skompilowano w pełnym buildzie 309 i demo 310, a następnie odświeżono paczki jako buildy 313/314. Kompilacja przeszła; długie uruchomienie trzeba jeszcze sprawdzić na komputerze użytkownika.

### Komunikat powitalny nazywał połączenie ADC protokołem NMDC
Komunikat runtime w silniku wybierał nazwę połączenia wyłącznie na podstawie stanu TLS. W efekcie nieszyfrowane ADC było błędnie nazywane NMDC; tabela użytkowników korzystała z osobnego, dokładniejszego identyfikatora protokołu i pokazywała ADC. Komunikat poprawiono, aby rozróżniał NMDC, NMDCS, ADC i ADCS. Log klienta `adc://host:1511` potwierdza zwykłe ADC bez TLS; adres szyfrowany powinien używać schematu `adcs://` i portu ADCS skonfigurowanego w hubie (domyślnie 1512). Silnik został przebudowany, a test startu/stopu przeszedł; połączenie ADC z nową wersją wymaga jeszcze próby na żywo. Lokalnie przygotowano buildy 307/308 i instalator.

### ADC/ADCS nie współdzieliło użytkowników z hubem DcHubList
Pierwszy listener ADC/ADCS działał osobno od huba NMDC/NMDCS, dlatego lista użytkowników i czat były rozdzielone. Niekompletną obsługę tymczasowo wyłączono, a później zbudowano most do sesji silnika DcHubList, obsługę HPAS, ID sesji i zarządzanie hasłami wymagane przez ADC. **Testy integracyjne potwierdziły wspólną obecność i logowanie wybranych kont; nie oznacza to pełnej zgodności wszystkich funkcji ADC ani każdego klienta.**

### AirDC++ widział listę użytkowników, ale nie mógł wysyłać na czat główny
Analiza kodu PtokaX wykazała, że odpowiedź `$GetNickList` emituje `$NickList`, wpisy `$MyINFO` i dopiero potem `$OpList`. Samo wysłanie własnego `BINF` po `$NickList` nie gwarantuje więc, że będzie ono ostatnią obecnością. Mostek wysyła własne `BINF` po przetworzeniu `$OpList`, zachowując CID klienta i flagę operatora. Test sprawdza kolejność operatora i własnego wpisu. **Build 251 nie zawiera tej poprawki; zmiana nie została jeszcze skompilowana ani pomyślnie zweryfikowana testem integracyjnym.**

### Uwierzytelnianie i kolejność wiadomości nie zgadzały się z protokołem
Przedwczesne powitanie, MyINFO lub lista nicków mogły zostać wysłane przed poprawnym uwierzytelnieniem. Dostosowano kolejność do przepływu ADC, a uwierzytelnianie kont TLS i HPAS testowano w silniku DcHubList. **Lokalna integracja przeszła testy; wymaga dalszych prób z różnymi hubsoftami i klientami.**

### Nowy skrypt Lua był wykryty, ale nieaktywny
Menedżer skryptów DcHubList może wykryć nowy skrypt jako wyłączony. Dlatego bot Aktualności nie pojawiał się na liście użytkowników, mimo że plik był zainstalowany. Dodano jawne włączanie skryptu przy starcie i przeładowaniu, a test integracyjny potwierdził nick bota w listach użytkowników i operatorów. Używany nick `Aktualnosci` jest ASCII ze względu na ograniczenia kompatybilności nicków; nazwa widoczna w panelu zachowuje polski zapis.

### Wiadomości Aktualności były widoczne, ale bot nie pojawiał się na liście
`Core.RegBot` ogranicza opis bota do 64 bajtów, natomiast poprzedni opis Aktualności z polskim znakiem przekraczał ten limit w UTF-8. Skrypt nie sprawdzał wyniku rejestracji i mógł nadal wysyłać wiadomości, co wyglądało jak działający bot, mimo braku jego obecności na liście. Skrócono opis, zachowując tag `HublistDcHub`, i dodano jawny błąd przy nieudanej rejestracji. Test jednostkowy sprawdza limit oraz obsługę odrzucenia; pełna integracja i test na żywym hubie pozostają do potwierdzenia.

### Tag silnika nie był widoczny w szczegółach OpChat
PtokaX udostępnia `GetOpChat` i `SetOpChat` przez `SetMan`. Dodatkowo setter w rzeczywistym kodzie PtokaX nie zwraca wartości, a `GetOpChat` zwraca `nil` dla wyłączonej flagi. Poprzedni kod błędnie wymagał wyniku `true` i boolowskiej wartości `bEnabled`, przez co `OnStartup` filtra kończył się wyjątkiem, zanim filtr zaczął logować. Teraz ustawienie jest potwierdzane przez ponowny odczyt, a stan wyłączony jest zachowywany. Wprowadzono też analogiczne ustawienie taga na natywnym bocie PtokaX (`SetMan.GetHubBot`/`SetMan.SetHubBot`), nie tylko na bocie protokołu silnika. Testy obejmują API bez wartości zwrotnej. Alert BotINFO jest wysyłany do operatorów przez `Core.SendPmToOps`, a skrypt filtra nie wywołuje rozgłoszenia publicznego. Weryfikacja nowego builda na hubie pozostaje konieczna.

### Nazwa `Aktualności` nie była akceptowana jako nick huba
Znaki spoza obsługiwanego zestawu nicków uniemożliwiały rejestrację bota. Nick sieciowy zmieniono na `Aktualnosci`, zachowując etykietę „Aktualności” w interfejsie. **Test rzeczywistego silnika potwierdził operatora; nie wykonano wdrożenia na hub produkcyjny.**

### Powtórki RSS mogły nie odzwierciedlać wspólnej listy kanałów
Wcześniejszy cykl powtórzeń nie opisywał jasno zachowania oczekiwanego przy dołączaniu nowych osób. Zaktualizowano wybór listy: co domyślne 90 minut bot zbiera wpisy z aktualnych kanałów (maks. 50 z każdego), wybiera do 50 najnowszych łącznie według dat publikacji i kolejkuje je. Wpisy bez daty trafiają za datowanymi; wysyłka pozostaje ograniczona do jednego nagłówka co około 12 sekund. Nowy użytkownik zobaczy powtórkę przy najbliższym cyklu, jeśli wybrano czat główny i jest wtedy online, albo otrzyma PM, jeśli tryb prywatny jest włączony. **Testy potwierdziły limit, kolejność i daty; nie jest to natychmiastowa historia czatu ani pełne archiwum RSS.**

### Przełącznik Aktualności nie zatrzymywał publikowania kolejki
Wyłączenie pobierania RSS w aplikacji nie wyłączało skryptu Lua, który nadal odczytywał wcześniej zakolejkowane wpisy i mógł ogłaszać aktywność bota. Skrypt Lua sprawdza teraz `enabled` w pliku ustawień przed ogłoszeniem, pobraniem kolejki i publikacją; brak pliku lub prawidłowej flagi `enabled=true` oznacza stan wyłączony. Checkbox zapisuje stan natychmiast, a bot pozostaje zarejestrowany i widoczny na hubie bez wysyłania wiadomości. Kolejka jest zachowana. Selektywny test ustawień i skryptu Lua przeszedł; zbudowano lokalne buildy 301/302 i instalator. Nie potwierdzono jeszcze działania na żywym hubie ani po wdrożeniu.

### Kody krajów w tabeli użytkowników nie były flagami
Kolumna kraju pokazywała emoji flagi wraz z kodem ISO, np. `PL`; w systemach bez obsługi emoji kod był bardziej widoczny niż sama flaga. Zmieniono ją na obraz z osadzonego zestawu flag, a kraj nadal jest ustalany z IP. Brak lokalizacji nie jest zastępowany domyślną flagą. Spakowano pełny build 293, demo 294 i instalator; kompilacja przeszła, wdrożenie i test UI na komputerze użytkownika wymagają potwierdzenia.

### AirDC++ wyświetlało `MS` przed wiadomościami ADC/ADCS
Zrzut klienta pokazał np. `MS[WP]` jako tekst czatu. Literał `MS` był dopisywany do tekstu BMSG/DMSG w wyjściowych ramkach huba i mostka. Usunięto go z wysyłanych wiadomości huba, mostka PtokaX i klienta DC; parser nadal akceptuje poprzedni format wejściowy dla zgodności. Test klienta przeszedł 237 asercji; pełny build 299, demo 300, ZIP-y i instalator zostały przygotowane. Sprawdzenie na rzeczywistym kliencie AirDC++ pozostaje do potwierdzenia po instalacji.

## REG i zgłoszenia

### Kanał The Register zwracał HTTP 302 i nie był pobierany
Adres `https://www.theregister.com/headlines.atom` przekierowywał do API The Register, a klient RSS odrzucał odpowiedź 302. Zmieniono domyślny i aktywny adres na końcowy endpoint `https://api.theregister.com/...`; klient obsługuje teraz ograniczoną liczbę przekierowań, tylko do HTTPS na porcie 443. Testowany kanał zwraca HTTP 200, poprawny XML i 50 wpisów. **Poprawione lokalnie i skompilowane w buildzie 228; wdrożenia builda na komputerze/hubie użytkownika nie potwierdzono.**

### `!hublist` wysyłało port wewnętrzny lub zgłoszenie powtarzało się samo
Mostek DcHubList używa wewnętrznego portu loopback, który nie jest publicznym adresem huba. Zgłoszenie poprawiono tak, by przekazywało skonfigurowany host i publiczny port. Aplikacja wymusza `AutoRegister=0` przed startem silnika PtokaX, zapobiegając cyklicznym zgłoszeniom; nowe zgłoszenie nastąpi dopiero po ręcznym wpisaniu `!hublist`. **Test integracyjny sprawdza endpoint, wyłączenie automatycznej rejestracji przed startem i ręczne wywołanie.**

### Klucz rejestracyjny DcHubList był odrzucany
Wyzwanie `$Key` zgodne z upstream PtokaX zależy od locka i portu źródłowego, więc ogólny wariant NMDC nie wystarczał. Dostosowano walidację i dodano test klucza poprawnego oraz błędnego portu. Sukces wysłania nie oznacza jednak, że zewnętrzny REG jest osiągalny lub że moderator zaakceptował zgłoszenie.

### Sukces lokalny mylono z działającym serwerem REG
Lista skonfigurowanych adresów nie dowodzi, że pod adresem działa listener. Połączenie wymaga procesu REG, DNS, lokalnej zapory i ewentualnego przekierowania routera. **Dostępność publicznego serwera REG jest odrębnym warunkiem infrastrukturalnym; nie należy zgadywać jej na podstawie potwierdzenia z Lua.**

## TLS, ustawienia i bezpieczeństwo
- Dodano obsługę certyfikatów PFX i testowy certyfikat samopodpisany. Samopodpisanie szyfruje połączenie, ale nie tworzy publicznego zaufania.
- DNS-01 Let’s Encrypt wymaga aktualnego rekordu TXT; błędna nazwa lub ponowienie starego tokenu mogą prowadzić do limitu walidacji. Nie uznajemy certyfikatu za wystawiony, dopóki publiczna walidacja się nie powiedzie.
- Komendy/menu dobierają się do profilu, ale menu nie nadaje uprawnień. DcHubList sprawdza je ponownie przy wykonaniu.
- Skrypty Lua/Python mają uprawnienia procesu huba; instaluj tylko zaufane skrypty i wykonuj kopię danych przed modyfikacją.

## Zakres dalszej walidacji
Przed publicznym uruchomieniem sprawdzić każdy endpoint, TLS, logowanie konta, firewalla i router z niezależnego łącza. Testy lokalne silnika potwierdzają wyłącznie opisane scenariusze. Zobacz także [błędy klienta DC](/article.php?slug=panel-bledy-klient-dc) i [główny rejestr błędów](/article.php?slug=panel-program-bledy).
