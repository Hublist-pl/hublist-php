<?php
declare(strict_types=1);

function panel_guides(): array
{
    $guides = [
        'panel-instalacja' => [
            'group' => 'Pierwsze kroki',
            'title' => 'Panel Direct Connect: instalacja i pierwsze uruchomienie',
            'summary' => 'Instalacja programu Windows, połączenie z Hublist.pl i przygotowanie usług.',
            'body' => <<<'GUIDE'
## Co przygotować
Panel Direct Connect działa na Windows z .NET Framework 4.6.1 lub nowszym. Pobierz odpowiednią paczkę Windows z Pobieralni Hublist.pl: wersję pełną dla administratora lub aktualną paczkę Demo. Rozpakuj całą paczkę do osobnego folderu; nie przenoś samego pliku EXE bez dołączonych bibliotek i plików licencyjnych. Uruchom PanelDirectConnect.exe albo PanelDirectConnectDemo.exe. Nie musisz osobno instalować silnika DcHubList ani Pythona: wymagane składniki są w paczce. Do podglądu PhpMyAdmin może być potrzebny Microsoft Edge WebView2 Runtime.

## Instalator Windows
Jeżeli korzystasz z Instalatora Panel Direct Connect, wybierz folder aplikacji i moduły, a następnie naciśnij Zainstaluj. Bez zaznaczenia modułów instalowana jest tylko aplikacja. Opcja XAMPP instaluje Apache, MySQL/MariaDB, PHP i phpMyAdmin oraz przygotowuje lokalną stronę Hublist.pl; podaj folder XAMPP, login administratora strony i hasło długości co najmniej 14 znaków wraz z potwierdzeniem. Dodatkowo można zaznaczyć składnik FileZilla FTP Server podczas nowej instalacji XAMPP; nie jest uruchamiany automatycznie i nie otwiera portu FTP w zaporze. FTP bez TLS nie szyfruje loginu ani transferu — nie udostępniaj go publicznie bez dodatkowego zabezpieczenia. Instalator może pobrać XAMPP, więc ten etap wymaga internetu. Opcje Pinger, DcHub i Klient DC ustawiają automatyczny start/połączenie odpowiednich funkcji po uruchomieniu programu (klient potrzebuje skonfigurowanego adresu huba). Opcja Zapora tworzy lokalne reguły dla wybranych funkcji, ale nie ustawia routera. Sprawdzaj postęp i ewentualne błędy w dzienniku instalatora. Hasło administratora strony przechowuj prywatnie; nie jest to hasło konta Master huba ani klucz zarządzania demo.

## Pierwsze uruchomienie
- Wersja Demo automatycznie otrzymuje 24 godziny dostępu po pierwszym uruchomieniu z internetem. Przy braku połączenia użyj przycisku Połącz demo po przywróceniu sieci. Kod parowania pingera ze stroną to osobne uprawnienie.
- W wersji pełnej nie trzeba aktywować demo. Karta KontrolaDemo służy administratorowi do wydawania kodów i obsługi instalacji demo.
- Na karcie Pinger wpisz adres swojej witryny HTTPS. Po udanym połączeniu aplikacja pobiera kanoniczny adres ustawiony w panelu administratora i zapamiętuje go. Przy zmianie domeny stara domena musi przez pewien czas nadal obsługiwać tę samą witrynę i API (alias DNS/hosta, nie samo przekierowanie HTTP). W panelu administratora witryny wygeneruj kod parowania, wpisz go w polu Kod z panelu i wybierz Połącz aplikację.
- Po udanym parowaniu naciśnij Uruchom pinger. W Ostatnich pomiarach i Statystykach sprawdzisz postęp. Bez sparowania pinger nie odbierze zadań ze strony.

## Gdzie są dane i jak wyłączyć program
Ustawienia pełnej wersji są w %APPDATA%\PanelDirectConnect, demo huba w %APPDATA%\PanelDirectConnectDemo, a demo klienta DC w %APPDATA%\PanelDirectConnectClientDemo. Dane silnika DcHubList są w podkatalogu PtokaX (nazwa zachowana dla zgodności) w odpowiednim folderze. Zamknięcie okna przenosi aplikację do zasobnika; pozycja Zakończ i zatrzymaj usługi kończy pracę. Przed aktualizacją zrób kopię katalogu ustawień i danych huba. Nie usuwaj go przy wymianie paczki na nową.

## Dostęp z Internetu
Jeżeli uruchamiasz REG lub DcHub dla innych osób, skonfiguruj port w aplikacji, regułę na karcie Zapora i osobno przekierowanie portu TCP na routerze. Sprawdź dostępność z zewnątrz; sam start usługi ani otwarcie lokalnej zapory jej nie gwarantuje. Pierwsze testy wykonaj na małej grupie użytkowników.
GUIDE,
        ],
        'panel-pinger' => [
            'group' => 'Pierwsze kroki',
            'title' => 'Pinger, katalog hubów i serwer REG',
            'summary' => 'Parowanie, pomiary, zgłaszanie hubów, synchronizacja globalna i ochrona REG.',
            'body' => <<<'GUIDE'
## Parowanie i pomiary
![Widok karty Pinger aplikacji Panel Direct Connect](content-pages/images/dchublist/pinger-overview.png)

Na karcie Pinger wpisz adres witryny, nazwę komputera i jednorazowy kod parowania z panelu administratora strony. Po wybraniu Połącz aplikację uruchom pinger. Pinger odbiera z API ustawienia i listę hubów do automatycznego sprawdzania, a następnie wysyła wyniki: dostępność, ping, liczbę użytkowników, udostępnione dane i dostępne informacje huba. Automatyczne pomiary odbywają się według skonfigurowanego interwału; aplikacja może mierzyć do czterech różnych hubów równolegle. Ręczne kliknięcie huba uruchamia pomiar bezpośrednio, bez oczekiwania na zadanie automatyczne. Przycisk Zatrzymaj pinger zatrzymuje automatyczne sprawdzanie. Aplikacja Windows co minutę wysyła heartbeat do API; panel administratora pokazuje jej ostatnią aktywność i status „Pinger działa”. Brak świeżego heartbeat oznacza, że serwer nie otrzymał ostatniego potwierdzenia — sprawdź, czy aplikacja jest uruchomiona, połączona i czy komputer ma dostęp do API. Pinger WWW (PHP) i aplikacja Windows to niezależne mechanizmy. Cron cPanel uruchamia tylko Pinger WWW, zwykle raz na godzinę; wyłączony cron WWW nie oznacza, że Pinger Windows nie działa. W **Ustawienia → Pinger** można włączać te mechanizmy niezależnie. Blokada/lease chroni przed równoległym pomiarem tego samego huba; nie jest kolejką zleceń.

## Karty wewnątrz Pingera
- Huby w katalogu: zobacz zatwierdzone huby i własne oczekujące zgłoszenia. Dodaj hub wysyła nowe zgłoszenie do moderacji. Edytuj mój hub i Usuń mój hub działają wyłącznie dla własnych zgłoszeń tej sparowanej instalacji. Odśwież listę pobiera aktualne dane. Kliknięcie wiersza rozpoczyna pomiar bezpośrednio i uruchamia pinger, gdy jest zatrzymany.
- Do sprawdzenia: podgląd hubów, których termin pomiaru już nadszedł według interwału strony. Możesz usunąć pojedynczy wpis z automatycznych pomiarów albo wyczyścić całą bieżącą listę. Usunięcie nie kasuje huba z katalogu i nie wyłącza pomiarów WWW; pominięte pozycje są widoczne na karcie Pominięte i można je przywrócić. Pomiar już przydzielony workerowi może się jeszcze zakończyć.
- Ostatnie pomiary: historia wyników bieżącej sesji, wraz ze statusem i odpowiedzią huba. Po zamknięciu programu nie traktuj tej tabeli jako trwałego archiwum.
- HublistGlobal: pobiera źródła skonfigurowane na stronie, importuje ich feedy i pozwala zmierzyć wybrany hub globalny. Nie dodaje tych hubów automatycznie do głównego katalogu.
- REG / ochrona: lista podejrzanych adresów, ręczna blokada IP na 24 godziny i odblokowanie. Po 10 nieudanych zgłoszeniach z IP w 10 minut aplikacja zakłada blokadę automatyczną.
- Statystyki (osobna główna karta): liczba prób i błędów, transfer ramek, obciążenie komputera oraz liczniki REG. To pomiary lokalnego komputera, nie hostingu strony.

## Serwer REG
Po sparowaniu możesz wybrać port TCP (domyślnie 2501) i nacisnąć Uruchom REG. Listener obsługuje echo locka VerliHub oraz `$Key` zgodny z upstream PtokaX. W DcHubList komenda `!hublist` wysyła zgłoszenie do `RegisterServers`; automatyczne, cykliczne zgłaszanie jest wyłączone. REG zapisuje host/IP i port przekazane w danych rejestracyjnych, tworząc wpis oczekujący na potwierdzenie. Nie dodaje go do ręcznej kolejki pingowania. Pinger automatycznie wybiera nowy wpis oczekujący do pierwszego pomiaru, a kolejne pomiary wykonuje według ustawionego interwału dla oczekujących hubów. Wynik pomiaru nie zatwierdza huba — publikacja nadal wymaga moderacji. Sukces pokazany przez silnik oznacza wysłanie danych, a nie zatwierdzenie ani zapis w katalogu. Zgłoszenie pojawi się w karcie **Oczekujące** tylko wtedy, gdy skonfigurowany adres REG prowadzi do działającego, sparowanego serwera REG Pingera. W aplikacji Windows lista huba oczekującego odświeża się po wejściu do tej karty lub naciśnięciu „Odśwież listę”; wymaga aktywnego połączenia aplikacji z Hublist.pl. Usunięcie oczekującego wpisu ze strony usuwa hub ze wspólnego katalogu; po odświeżeniu nie powinien być już widoczny w aplikacji ani w „Najnowszych zgłoszeniach”. Otwórz lokalną zaporę i przekieruj port na routerze, jeśli zgłoszenia mają przychodzić z Internetu. REG nie uwierzytelnia nadawców: ogranicza próby z jednego IP, a każde przyjęte zgłoszenie wymaga moderacji na stronie. Uruchamiaj go tylko na komputerze dostępnym przez wymagany czas.

## Logowanie do hubów
Profil pingera może pochodzić ze strony; dla wybranego huba można podać indywidualny nick, tag, opis, e-mail lub wymagane hasło. Aplikacja Windows nie udostępnia fikcyjnych plików ani nie obchodzi reguł huba. Gdy hub zgłosi odrzucenie, sprawdź komunikat w Ostatnich pomiarach i dostosuj ustawienia tego huba. Szybki ping WWW działa odrębnym mechanizmem pomiarowym: w handshake'u może przekazać losową wartość share 100 GB–10 TiB, ale nie udostępnia plików ani transferu.

## Diagnostyka pomiaru na stronie
Szczegóły huba zawierają 7-dniowy dziennik dla administratora i zalogowanego, zatwierdzonego właściciela. Zobaczysz przydzielenie pomiaru, próby TCP/TLS, handshake, ponowienia, zmianę protokołu, wynik albo powód przerwania przekazany przez aplikację. Zdarzenia są buforowane do końca pomiaru, aby raportowanie nie opóźniało handshake'u. Jeśli aplikacja lub sieć zniknie bez raportu końcowego, strona pokaże brak zakończenia, ale nie może odtworzyć dokładnej przyczyny. Funkcja wymaga aktualnego API strony i nowej wersji aplikacji Windows.

## Szybki ping i źródło zgłoszenia
Przycisk szybkiego pingowania jest niezależny od karty Pinger aplikacji Windows i nie używa jej harmonogramu ani crona. Właściciel może uruchomić pomiar własnego huba, a administrator — dowolnego. Ponowny szybki ping tego samego huba jest ograniczony do jednego na 5 minut. W panelu administratora w sekcji Ustawienia → Pinger dostępny jest też jednorazowy pomiar pojedynczego publicznego adresu w określonym protokole; używa widocznego nicku pingera bez wysyłania zapisanego hasła. Jeśli adres należy do lokalnego huba, pomiar aktualizuje jego status i statystyki oraz historię. Wynik szybkiego pomiaru strony lub administratora jest widoczny w „Najnowszych zgłoszeniach” przez 3 minuty; nie dodaje huba do katalogu. Lista użytkowników nie jest zachowywana.

Sekcja „Najnowsze zgłoszenia” pokazuje zgłoszenia oznaczone jako pochodzące z serwera REG przez 24 godziny od ich utworzenia oraz osobne zdarzenia szybkich pingów WWW i administratora przez 3 minuty. Zwykłe pomiary aplikacji Pinger Windows nie tworzą wpisu. Zgłoszenie REG oczekujące na moderację pozostaje oczekujące i nie jest zatwierdzane przez sam ping. Przy wpisie wyświetlane są źródło i dostępne statystyki ostatniego pomiaru: status, użytkownicy, udostępnione dane, operatorzy i czas odpowiedzi. Ten sam host i port występuje najwyżej raz; wybierane jest najnowsze zdarzenie. Po upływie czasu wpis znika tylko z sekcji; hub pozostaje w katalogu albo kolejce moderacji. Pomiar nie zatwierdza zgłoszenia — decyzję podejmuje moderator.

W kolejce moderacji brak odpowiedzi lub niepełne statystyki z pojedynczego pomiaru oznaczają „do dalszego sprawdzenia”, a nie że hub jest zły. Administrator może ponowić pomiar i zobaczyć liczbę użytkowników oraz udostępnione dane. Ping sam nie odrzuca zgłoszenia; decyzję podejmuje moderator na podstawie dostępnych dowodów.

W zakładce Oczekujące widoczne są również wyniki szybkich pingów WWW i pingów wykonanych przez administratora; pozostają tam przez 24 godziny. Przycisk „Usuń wpis” usuwa wyłącznie tymczasowy wynik z kolejki, bez zmieniania huba w katalogu. Zgłoszenie huba usuwa się osobnym przyciskiem „Usuń hub”.
GUIDE,
        ],
        'panel-demo' => [
            'group' => 'Demo i licencje',
            'title' => 'Wersja demo: instalacja, aktywacja i codzienna praca',
            'summary' => 'Jak dodać nową instalację demo, aktywować ją i korzystać z usług.',
            'body' => <<<'GUIDE'
## Jak dodać aplikację demo
Administrator może udostępnić dwie osobne paczki: PanelDirectConnect-Demo-Windows.zip dla wbudowanego huba albo PanelDirectConnect-Client-Demo-Windows.zip dla samego klienta DC. Nie dołączaj do paczki klucza zarządzania ani danych logowania administratora. Użytkownik rozpakowuje całą paczkę i uruchamia odpowiednio PanelDirectConnectDemo.exe lub PanelDirectConnectClientDemo.exe z dostępem do internetu. Serwer automatycznie nadaje osobną licencję na 24 godziny, klucz identyfikujący instalację oraz tajny token przechowywany lokalnie. Użytkownik może skopiować klucz instalacji z KontrolaDemo i podać go administratorowi; tajnego tokenu nie należy przekazywać. W panelu WWW i pełnej wersji aplikacji instalacje są rozdzielone na Demo huba i Demo klienta DC; administrator może zmienić termin licencji, cofnąć dostęp lub go przywrócić. Wpis pokazuje adres IP widziany przez serwer. Demo klienta DC raportuje, czy klient ma połączenie z hubem i nie wysyła portów. Klucz instalacji i nazwa komputera nie potwierdzają tożsamości osoby; ponowna instalacja na nowym profilu może utworzyć kolejny okres próbny.

## Aktywacja a parowanie
Do aktywacji nowego demo nie potrzeba kodu. Po automatycznym nadaniu licencji można osobno sparować Pinger z witryną kodem parowania z panelu strony. Bez kontaktu z serwerem licencji usługi demo nie uruchomią się; aktywacja nie paruje pingera.

## Codzienna praca i ograniczenia
Demo sprawdza uprawnienie przy starcie i co minutę. Status oraz termin licencji w czasie lokalnym widać w KontrolaDemo. Podczas kontroli demo wysyła przez HTTPS skonfigurowane porty TCP usług NMDC/NMDCS/ADC/ADCS, dodatkowego NMDC i REG oraz informację, czy hub jest uruchomiony; pełna wersja pokazuje je przy instalacji wraz z IP widzianym przez serwer. Są to ustawienia aplikacji, nie niezależny test dostępności portów z Internetu. Informacja ta jest widoczna użytkownikowi demo w karcie KontrolaDemo. Gdy licencja wygaśnie lub zostanie cofnięta, aplikacja zatrzymuje lokalne usługi po kolejnej udanej kontroli. Przy niedostępnym serwerze licencji można pracować najwyżej 15 minut od ostatniego potwierdzenia, ale nie dłużej niż do zapamiętanego końca licencji. Po przywróceniu dostępu uruchom aplikację i pozwól jej ponownie skontaktować się z serwerem. Cofnięcie dostępu nie odłącza systemów zewnętrznych poza programem.

## Dane lokalne
Demo huba przechowuje ustawienia w %APPDATA%\PanelDirectConnectDemo, a Demo klienta DC w %APPDATA%\PanelDirectConnectClientDemo; oba katalogi są odrębne od pełnej wersji i od siebie nawzajem. Przed aktualizacją wykonaj kopię odpowiedniego folderu. Nie udostępniaj tokenu ani hasła do huba innym osobom.
GUIDE,
        ],
        'panel-kontrola-demo' => [
            'group' => 'Demo i licencje',
            'title' => 'KontrolaDemo: wydawanie licencji i zarządzanie instalacjami',
            'summary' => 'Dokładna obsługa klucza zarządzania, kodów, terminów, cofania i przywracania dostępu.',
            'body' => <<<'GUIDE'
## Pełna wersja: podłącz zarządzanie
W panelu administratora Hublist.pl przejdź do Ustawienia → Licencje demo Windows i wygeneruj klucz zarządzania. W pełnej wersji aplikacji otwórz KontrolaDemo, wpisz klucz w maskowanym polu i wybierz Odśwież listę. Klucz należy wyłącznie do administratora: nie umieszczaj go w instalatorze demo, artykułach ani zrzutach ekranu. Wygenerowanie nowego klucza na stronie unieważni stary klucz zarządzania, ale nie odbierze istniejącym instalacjom aktywowanych licencji.

## Wydawanie kodu
Zaznacz Licencja ważna do (UTC) i wybierz datę, jeśli licencja ma wygasnąć; odznaczone pole oznacza brak daty końcowej. Kliknij Wydaj kod demo. Skopiuj wygenerowany kod z pola obok przycisku i przekaż użytkownikowi bezpiecznie wraz z paczką demo. Kod można aktywować przez 7 dni; ten limit nie jest datą końca licencji. Karta Wydane kody pokazuje status (czeka, wykorzystany lub wygasły), czas wydania, termin wykorzystania i ewentualny koniec licencji. Kodów historycznych zapisanych jedynie jako skrót nie da się odzyskać w postaci jawnej.

## Instalacje demo
W **Instalacjach demo** listy są rozdzielone na Demo huba i Demo klienta DC. Każda pokazuje klucz instalacji, nazwę komputera, datę aktywacji, ostatni kontakt, IP widziane przez serwer, koniec licencji i status. Lista demo huba dodatkowo pokazuje stan huba oraz skonfigurowane porty; ich obecność nie dowodzi osiągalności z Internetu. Demo klienta DC pokazuje, czy klient ma połączenie z hubem, i nie raportuje portów. Klucz instalacji identyfikuje wiersz, nie służy do logowania. Licznik Aktywne teraz oznacza kontakt w ostatnich 5 minutach, a nie stałe połączenie. Wybierz wiersz przed każdą zmianą. Zaznacz datę i kliknij Zapisz datę licencji, aby ją zmienić; odznacz datę i zapisz, aby usunąć ograniczenie czasowe. Cofnij dostęp wymaga potwierdzenia i blokuje wybraną instalację. Przywróć dostęp usuwa cofnięcie, lecz nie przedłuża wygasłej daty: zmień ją osobno.

## Karta w wersji demo
Wersja demo nie pokazuje wydanych kodów ani instalacji innych użytkowników. Jej karta KontrolaDemo pokazuje własny status i pozwala ponowić połączenie. Program weryfikuje licencję po uruchomieniu i cyklicznie podczas działania; komunikat o braku serwera licencji wskazuje pozostały czas pracy offline.
GUIDE,
        ],
        'panel-klient-dc' => [
            'group' => 'Moduły programu',
            'title' => 'Klient DC: połączenia, rozmowy i ograniczenia',
            'summary' => 'Połączenia NMDC/ADC, wyszukiwanie, indeks share, listy plików i ograniczenia transferów.',
            'body' => <<<'GUIDE'
## Połączenie
Otwórz główną kartę Klient DC, wpisz adres huba i połącz się. Klient obsługuje wstępne połączenia NMDC/NMDCS i ADC/ADCS. Jeśli hub wymaga konta lub hasła, podaj poprawne dane. Po połączeniu możesz przeglądać listę użytkowników, pisać na czacie publicznym i wysyłać prywatne wiadomości (PM). Pole Tag klienta pozwala zmienić identyfikator wysyłany do huba; ustawienie jest zapisywane lokalnie. Domyślna nazwa to DCHublist 1.0.

## Menu komend po zalogowaniu
W połączeniu NMDC/NMDCS klient odbiera menu UserCommand wysłane przez hub. Liczba otrzymanych komend pojawia się w statusie; kliknij prawym przyciskiem obszar czatu, aby otworzyć komendy ogólne, albo nick na liście użytkowników, aby zobaczyć komendy przypisane do wskazanej osoby. Polecenia wymagające parametrów pytają o nie przed wysłaniem. Menu odzwierciedla to, co przesłał serwer, a ostateczne uprawnienia sprawdza sam hub. Dla ADC/ADCS to menu NMDC nie jest dostępne. Hasła podawane w formularzach komend nie są wyświetlane w dzienniku czatu klienta; unikaj ręcznego wpisywania haseł w zwykłym polu rozmowy.

## Wyszukiwanie i transfery
Wyszukiwanie i lista plików są dostępne z paska narzędzi. Klient obsługuje wyszukiwanie NMDC i ADC oraz pobieranie list plików i plików z wyników. Kolejka transferów pokazuje postęp; można anulować zadanie, a pobieranie może korzystać ze wznowienia i weryfikacji TTH, jeśli hash jest dostępny. Połączenia przychodzące peer-to-peer zależą od trybu aktywnego/pasywnego i dostępności portu P2P. Tryb aktywny wymaga poprawnego publicznego IPv4 i przekierowania portu TCP na routerze; zapora Windows musi zezwalać na ruch. W trybie pasywnym transfer jest możliwy tylko wtedy, gdy peer może nawiązać wymagane połączenie zwrotne. Samo połączenie z hubem nie gwarantuje, że transfer P2P zadziała.

## Pinger a klient pingerDC
Automatyczny Pinger i karta **Klient pingerDC** to różne funkcje. Podczas krótkiego pomiaru pinger może użyć łącznego rozmiaru zaindeksowanych folderów jako wartości share deklarowanej przy logowaniu, ale samo to nie uruchamia transferów i nie przesyła plików do Hublist.pl. Rzeczywiste udostępnianie, wyszukiwanie i transfery wykonuje klient pingerDC podczas aktywnej sesji P2P. Foldery nie są wysyłane do serwisu WWW.

## Ograniczenia i diagnostyka
Klient jest rozwijany i nie zastępuje dojrzałego klienta DC. Funkcje transferu zależą od protokołu, trybu aktywny/pasywny, dostępności peera, slotów, zapory, NAT i routera. Połączenie z hubem nie potwierdza, że połączenia P2P będą możliwe. Automatyczne testy i loopback nie zastępują próby z drugim klientem w niezależnej sieci. Błędy handshake'u, list plików i transferu opisuje [rejestr błędów klienta DC](/article.php?slug=panel-bledy-klient-dc).
GUIDE,
        ],
        'panel-dchub' => [
            'group' => 'Moduły programu',
            'title' => 'DcHubList (DcHub): uruchamianie, konta, moderacja i skrypty',
            'summary' => 'Prowadzenie silnika DcHubList, certyfikat, ustawienia, użytkownicy, komendy i kopie.',
            'body' => <<<'GUIDE'
## Uruchomienie huba
![Zarządzanie botami w module DcHubList](content-pages/images/dchublist/dchub-bots.png)

Otwórz DcHub. Przy pierwszym uruchomieniu nowej bazy utwórz konto Master z nickiem i hasłem; silnik DcHubList zapisze konto w swojej bazie. Publiczne logowanie na hasło wymaga certyfikatu PFX oraz NMDCS/TLS. Ustaw port nasłuchu, publiczną nazwę DNS i dane huba; otwórz lokalną zaporę i przekieruj port TCP na routerze. Port wewnętrzny silnika jest lokalny. Jeżeli wystawiasz usługę w Internecie, przed startem sprawdź nazwę certyfikatu, port i dostęp z zewnątrz. Stary serwer C# i jego konta nie są automatycznie przenoszone.

## TLS, certyfikat i zapora
W sekcji TLS i certyfikat możesz użyć istniejącego PFX lub wystąpić o Let's Encrypt. W drugim przypadku podaj publiczny DNS, e-mail i hasło PFX (co najmniej 12 znaków) oraz zapewnij osiągalność TCP 80 dla walidacji HTTP-01. Klient NMDCS powinien łączyć się nazwą DNS pasującą do certyfikatu. Wyboru dozwolonych wersji TLS dokonasz w tej samej sekcji; dostępność TLS 1.3 zależy również od systemu Windows i .NET. Usuń certyfikat wymaga zatrzymanego huba i potwierdzenia.

## Prowadzenie i moderacja
Użytkownicy pokazują listę online i konsolę NMDC: czat, log poleceń, filtry Chat/CMDs i wysyłanie wiadomości. W Kontach i rolach można dodawać konta, usuwać je i przypisywać profile Reg, VIP, Operator, Admin lub Master. Na liście użytkowników wykonasz m.in. kick, ban, ban 24 h, gag/ungag i odbanowanie; uprawnienia kont operatorów wynikają z ich profili. Silnik DcHubList zapisuje hashe haseł. Najpierw przetestuj nowe profile i reguły na niepublicznym hubie.

## Sekcje DcHub
- MOTD: edytuj wiadomość dnia, wyłącz ją albo ustaw wysyłkę prywatną. Podgląd dostępnych zmiennych pomaga wstawić np. nick, IP, liczbę użytkowników i czas pracy.
- Komendy tekstowe: edytuj +faq, +rules, +help i własne pliki texts/*.txt. Zapis podczas pracy huba przeładowuje odpowiedzi. Karta Komendy wbudowane huba wyjaśnia polecenia silnika i uprawnienia wymagane przez profile.
- Ustawienia DcHub: filtruj ustawienia Ogólne, Zaawansowane, Zasady i Floodowanie; zapisywane wartości są stosowane przez silnik. Pola zarządzane osobno przez panel nie są dostępne w tym edytorze.
- TLS i certyfikat: ustaw publiczny nasłuch, sprawdź ważność PFX i wybierz dozwolone wersje TLS.
- Użytkownicy i Konta i role: zarządzaj sesjami, kontami, profilami oraz moderacją.
- Skrypty Lua i Skrypty Python: przeglądaj pliki i przeładowuj skrypty; Lua silnika DcHubList używa wersji 5.4, a Python działa w osobnym procesie. Starsze skrypty Lua 5.2 są oddzielnym mechanizmem.
- Logi i Log filtra: sprawdzaj zdarzenia serwera oraz decyzje filtra; log filtra może zawierać metadane logowania i zapytania wyszukiwania.
- Reguły klientów: dodawaj, zmieniaj i usuwaj jawne reguły zezwolenia lub czasowego bana dla deklarowanej nazwy i wersji klienta. Brak dopasowania oznacza wpuszczenie; tag klienta można podszyć.

## Treść i skrypty
W MOTD edytujesz powitanie i jego zmienne, a w Komendach tekstowych pliki texts/*.txt, np. +faq i własne +welcome. Skrypt historii czatu obsługuje +historia. Po zalogowaniu klient NMDC obsługujący UserCommand otrzymuje menu komend Lua dobrane do aktualnych uprawnień profilu, zarówno dla gościa, jak i konta zarejestrowanego. Menu huba zawiera polecenia ogólne, a menu kontekstowe nicka pokazuje dostępne akcje moderacji. Admin dostaje tylko komendy przyznane jego profilowi; Master otrzymuje wszystkie komendy, do których ma uprawnienia. Samo menu nie nadaje uprawnień: DcHubList rozstrzyga je przy wykonaniu polecenia. Klient bez obsługi UserCommand może wpisać !help na czacie (albo odpowiedni skonfigurowany prefiks), by zobaczyć listę dozwolonych poleceń. +historia zawsze używa znaku +.

Ustawienia DcHub pozwalają wyszukiwać i zmieniać ustawienia silnika; nie obejmują wszystkich funkcji oryginalnego interfejsu upstream. Skrypty Lua DcHubList 5.4 i osobne skrypty Python działają z uprawnieniami komputera; instaluj tylko zaufane. Przeładuj hub z menu zasobnika wczytuje skrypty, MOTD i komendy tekstowe; zmiany bazowych plików ustawień mogą wymagać restartu.

## Boty Aktualności i Trivia
W sekcji Boty można zainstalować, włączyć i wyłączyć wbudowane boty. Aktualności rejestruje się jako operator `Aktualnosci`; silnik wymaga ASCII w nicku, a panel pokazuje nazwę „Aktualności”. Domyślne kanały to Onet i WP; można skonfigurować do 100 kanałów HTTPS. Aplikacja pobiera RSS w tle, kolejno, z limitem 5 sekund i 512 KB na kanał; duża liczba wolnych kanałów może wydłużyć pełne sprawdzenie. Częstotliwość sprawdzania wynosi domyślnie minutę (ustawienie 1–1440 minut); z każdego kanału odczytywanych jest do 50 wpisów. Pierwszy odczyt kanału tylko zapamiętuje aktualny stan, bez wysyłania starych wpisów; później bot publikuje wykryte nowości. Co domyślne 90 minut (niezależnie od częstotliwości sprawdzania) ponawia maksymalnie 50 najnowszych pozycji łącznie z dostępnych kanałów, sortując je według daty RSS; brak daty umieszcza pozycję za datowanymi. Limit 50 dotyczy pozycji dostępnych w bieżącym RSS (do 50 na kanał), nie całej historii serwisu. Bot publikuje pojedynczy nagłówek co około 12 sekund, maksymalnie 5 na minutę, więc powtórzenie całej listy może zająć około 10 minut. Nowe pozycje wykryte w tym samym odczycie trafiają do kolejki przed powtórką. Można wysyłać na czat główny albo w PM do aktualnie połączonych użytkowników. Bot nie pobiera ani nie kopiuje treści artykułów — wysyła źródło, nagłówek i link. Test rejestracji operatora w silniku nie oznacza wdrożenia na hub produkcyjny.

W DcHubList cykliczne zgłoszenia REG są wyłączone. Komenda `!hublist` uruchamia pojedyncze zgłoszenie dopiero na ręczne żądanie operatora. Potwierdzenie wysłania nie oznacza, że zewnętrzny serwer REG jest osiągalny ani że wpis został zatwierdzony.

Bot Trivia zawiera 15 000 pytań w 56 kategoriach o Polsce, m.in. o powiatach, medalistach olimpijskich, filmach, kulturze i literaturze, królowych, monarchach i ważnych postaciach. Zestaw obejmuje 5 219 pytań o miejscowości oraz dane filmowe i literackie. Źródła to GeoNames PL (CC BY 4.0) i Wikidata (CC0); część pytań generowanych z otwartych danych wymaga dalszej redakcji. Komendy `+trivia ile` i `+trivia kategorie` pokazują liczbę pytań i pule kategorii, dzieląc listę na krótkie komunikaty. W trybie mieszanym `+trivia` losuje kategorię równomiernie spośród kategorii z pytaniami, a następnie pytanie z wybranej puli; dlatego duża pula miejscowości nie zagłusza pozostałych tematów. Kategoria nie powtarza się bezpośrednio w kolejnej rundzie. `+trivia start <kategoria>` uruchamia quiz ograniczony do wskazanego tematu.

## Filtr i kopia zapasowa
Reguły klientów i Log filtra pomagają diagnozować blokady po nazwie klienta, słowach i widocznych metadanych. Hub nie odczytuje dysków ani zawartości transferów P2P użytkowników. Przed aktualizacją wykonaj kopię %APPDATA%\PanelDirectConnect\PtokaX; analogicznie dla wersji Demo. Zamknięcie okna nie zatrzymuje huba: użyj menu zasobnika Zakończ i zatrzymaj usługi. Zatrzymanie lub restart huba uprzedza użytkowników i następuje po 10 sekundach.
GUIDE,
        ],
    'panel-dchub-ustawienia' => [
        'group' => 'Moduły programu',
        'title' => 'DcHubList: przewodnik po kartach i ustawienia silnika',
        'summary' => 'Każda sekcja DcHubList, grupy ustawień silnika, TLS, konta, skrypty i diagnostyka.',
        'body' => <<<'GUIDE'
## Przegląd i Ustawienia
Przegląd pokazuje bieżący stan huba oraz informacje potrzebne do startu. W Ustawieniach wpisujesz nazwę i opis huba, nick i dane bota oraz port nasłuchu; przed zmianą portu sprawdź regułę zapory i przekierowanie na routerze. Wybierz uruchomienie lokalne do testów albo publiczne po skonfigurowaniu kont administratorów i certyfikatu. Uruchom i Zatrzymaj sterują serwerem, nie całą aplikacją. Zamknięcie okna pozostawia program w zasobniku; użyj Zakończ i zatrzymaj usługi, jeśli chcesz go całkowicie wyłączyć.

## MOTD i Komendy tekstowe
MOTD to wiadomość dnia wysyłana przy wejściu. Możesz edytować treść, wyłączyć ją lub wysyłać jako wiadomość prywatną. Podgląd zmiennych ułatwia wstawienie nazwy huba, nicka, IP, kraju, udziału, liczby użytkowników i czasu działania. Komendy tekstowe odczytują pliki texts/*.txt: +faq, +rules, +help i własne +nazwa. Edycja pliku zmienia odpowiedź tekstową, a nie uprawnienia silnika do komend moderacji. Odpowiedzi można wysyłać prywatnie ustawieniem SendTextFilesAsPm. Wyłączenie EnableTextFiles blokuje odpowiedzi z plików. Menu komend Lua to osobny skrypt, nie jest edytowane w Komendach tekstowych.

## Ustawienia DcHub: jak korzystać
Wyszukaj nazwę lub polski opis ustawienia, wybierz wartość i zapisz. Opcje dostępne w edytorze są stosowane przez silnik i zapisywane, ale pola kontrolowane osobno przez panel (port, certyfikat, MOTD) zmieniaj w ich własnych sekcjach. Zmiany polityki logowania, udziału i floodowania sprawdzaj na niepublicznym hubie: zbyt mały limit może odciąć użytkowników. Lista obejmuje ustawienia silnika wyeksponowane przez aplikację, a nie wszystkie funkcje oryginalnego interfejsu upstream.

## Ogólne: dostęp, boty i ograniczenia
RegOnly dopuszcza wyłącznie zarejestrowanych; RegOnlyRedir i adres przekierowania obsługują pozostałych. AutoRegister rejestruje hub w skonfigurowanym źródle; RedirectAll i RedirectWhenHubFull przenoszą użytkowników. MaxUsers ogranicza liczbę osób; MinShareLimit/MaxShareLimit określają rozmiar udziału, MinSlotsLimit/MaxSlotsLimit liczbę slotów, HubSlotRatio i MaxHubsLimit relację slotów do otwartych hubów. NickLimitRedir dotyczy niepoprawnej długości nicka. RegBot, RegOpChat i UseBotNickAsHubSec sterują widocznością botów. Ustawienia banów kontrolują komunikat dla użytkownika, domyślny czas blokady, przekierowanie po banie i ochronę przed zgadywaniem haseł. HashPasswords dotyczy sposobu przechowywania haseł; nie zmieniaj go bez kopii bazy kont.

## Zaawansowane: dane klienta i skrypty
NoTagOption i ReportSuspiciousTag pomagają reagować na deklarowany tag klienta, ale tag można sfałszować. Pola MyINFO i Strip* określają, które informacje o kliencie i jego opisie są przekazywane. EnableScripting, StopScriptOnError i LogScriptErrors dotyczą skryptów silnika; nie instaluj kodu z nieznanego źródła. AutoStart, EnableTrayIcon i StartMinimized wpływają na uruchamianie; ustawienia bazy danych silnika nie są ustawieniami MySQL strony Hublist.pl.

## Zasady i Floodowanie
W Zasadach sprawdź ograniczenia liczby użytkowników, nicka, udziału, slotów, tagów i czasu ponownego połączenia. Floodowanie obejmuje osobne progi dla czatu głównego, PM, wyszukiwania, MyINFO i poleceń połączenia. MaxConnSameIP ogranicza połączenia z jednego IP, MinReConnTime odstęp pomiędzy ponownymi połączeniami, AntiMoGlo chroni przed nadużyciami listy hubów. Podniesienie progów może ułatwić spam, a zbyt niskie wartości uderzą w użytkowników za wspólnym NAT. Blokada w lokalnej Zaporze Windows to osobny mechanizm.

## TLS i certyfikat
Dla publicznego logowania hasłem użyj NMDCS i poprawnego PFX. Możesz wczytać istniejący certyfikat albo wystąpić o Let's Encrypt po ustawieniu publicznego DNS, adresu e-mail, hasła PFX i dostępnego portu TCP 80 do HTTP-01. Certyfikat musi pasować do nazwy użytej przez klienta. Sekcja pokazuje okres ważności i dostępne wersje TLS; wsparcie TLS 1.3 zależy od środowiska Windows. Usunięcie certyfikatu wymaga zatrzymania huba. Wersja NMDC bez TLS nie jest bezpiecznym kanałem do logowania konta hasłem.

## Użytkownicy oraz Konta i role
Lista Użytkownicy pokazuje osoby online, ich status i dostępne działania. Konsola rozdziela rozmowy Chat i CMDs; możesz wysłać wiadomość, użyć akcji moderacji i obejrzeć wynik w logu. W Kontach i rolach dodajesz, zatwierdzasz i usuwasz konta oraz przypisujesz profile Reg, VIP, Operator, Admin i Master. Profile mają własne flagi uprawnień; samo słowo Admin nie oznacza automatycznie wszystkich uprawnień Master. Zmiana profilu wpływa na polecenia dostępne przy kolejnym logowaniu i nie zastępuje wymuszenia rozłączenia aktywnej sesji.

## Skrypty, logi i reguły klientów
Skrypty Lua działają wewnątrz silnika DcHubList (Lua 5.4), a skrypty Python 3 w osobnym procesie. Sprawdzaj źródło przed instalacją; skrypty mają dostęp do danych huba i zasobów komputera. Logi pokazują bieżące zdarzenia serwera, a Log filtra decyzje kontroli; serwer widzi MyINFO, czat i metadane połączenia, lecz nie zawartość plików przesyłanych P2P. W Regułach klientów możesz dodać jawne zezwolenie lub czasowy ban dla deklarowanej nazwy i wersji klienta. Brak reguły oznacza wpuszczenie; nie traktuj tagu jako dowodu tożsamości programu. Przed aktualizacją skopiuj katalog danych silnika znajdujący się w %APPDATA% odpowiedniej wersji aplikacji.
GUIDE,
    ],
    'panel-komendy-huba' => [
        'group' => 'Moduły programu',
        'title' => 'DcHubList: komendy huba i menu według uprawnień',
        'summary' => 'Polecenia zwykłych użytkowników, operatorów i Mastera oraz ich wymagane uprawnienia.',
        'body' => <<<'GUIDE'
## Gdzie znaleźć własne komendy
Po połączeniu z hubem klient NMDC obsługujący UserCommand dostaje od skryptu Lua menu HublistDcHub. Polecenia ogólne i zarządzanie hubem pojawiają się w menu huba; moderacja konkretnej osoby pojawia się w menu kontekstowym jej nicka. Gość otrzymuje tylko komendy ogólne, konto zarejestrowane także zmianę własnego hasła. Operator, Admin i Master widzą wyłącznie te polecenia, na które pozwalają flagi ich profilu w DcHubList, nie cały sztywny zestaw wynikający z samej nazwy roli. Po zmianie profilu połącz się ponownie, by odebrać nowe menu. Gdy klient nie obsługuje UserCommand, wpisz !help (lub właściwy prefiks z ChatCommandsPrefixes); pomoc silnika filtruje listę po aktualnych uprawnieniach. Menu nie zmienia kontroli dostępu po stronie huba.

## Komendy dla wszystkich
- !help wyświetla pomoc i listę uprawnionych poleceń; !myip pokazuje własny adres IP widziany przez hub.
- !stat, !staty, !stats i !statistic pokazują statystyki huba; !me <tekst> wysyła wypowiedź w trzeciej osobie.
- +historia ponownie wyświetla do 20 ostatnich wiadomości czatu publicznego od uruchomienia huba. Ta komenda zawsze zaczyna się od +, niezależnie od prefiksu poleceń silnika.
- +faq i +rules pobierają odpowiedzi z plików tekstowych, jeśli administrator nie wyłączył EnableTextFiles. Własne pliki texts/nazwa.txt tworzą +nazwa; ich zawartość i widoczność zależą od konfiguracji huba.
- !passwd <nowe hasło> jest tylko dla zarejestrowanego konta; nie wpisuj hasła do zwykłej rozmowy i sprawdź, czy klient nie zapisuje lokalnie wysyłanych poleceń.

## Moderacja użytkowników
- DROP: !drop <nick> <powód> rozłącza użytkownika. GAG: !gag <nick> blokuje mu czat, !ungag <nick> przywraca możliwość pisania.
- GETINFO: !getinfo <nick> i !getipinfo <ip> pokazują dane znane serwerowi. TEMPOP: !op <nick> nadaje tymczasowe uprawnienia operatora.

## Blokady stałe i czasowe
- BAN: !ban <nick> <powód>, !banip <ip> <powód>, !nickban <nick> <powód>, !fullban <nick> <powód> i !fullbanip <ip> <powód> blokują wskazany nick, adres lub oba identyfikatory według wariantu polecenia.
- TEMP_BAN: !tempban, !tempbanip, !nicktempban, !fulltempban i !fulltempbanip działają podobnie, ale wymagają czasu przed powodem. Jednostki czasu: m (minuty), h (godziny), d (dni), w (tygodnie), M (miesiące), Y (lata). Sprawdź nick lub IP i czas przed zatwierdzeniem blokady.
- UNBAN lub TEMP_UNBAN: !unban <nick/ip> zdejmuje dostępną dla profilu blokadę. UNBAN: !permunban <nick/ip> usuwa blokadę stałą; TEMP_UNBAN: !tempunban <nick/ip> usuwa czasową.
- GETBANLIST: !getbans, !getpermbans, !gettempbans wyświetlają listy, a !checknickban <nick> i !checkipban <ip> sprawdzają konkretny wpis. CLRPERMBAN i CLRTEMPBAN pozwalają wyczyścić odpowiednio wszystkie stałe lub czasowe blokady komendami !clrpermbans i !clrtempbans; używaj ich świadomie.

## Zakresy IP
- RANGE_BAN: !rangeban i !fullrangeban <ip_od> <ip_do> <powód> tworzą stałą blokadę zakresu. RANGE_TBAN: !rangetempban i !fullrangetempban <ip_od> <ip_do> <czas> <powód> tworzą blokadę czasową.
- RANGE_UNBAN lub RANGE_TUNBAN: !rangeunban <ip_od> <ip_do> zdejmuje dozwolony typ blokady. !rangepermunban wymaga RANGE_UNBAN, a !rangetempunban RANGE_TUNBAN.
- GET_RANGE_BANS: !getrangebans, !getrangepermbans, !getrangetempbans i !checkrangeban <ip_od> <ip_do> pozwalają przeglądać wpisy.
- CLR_RANGE_BANS: !clrrangepermbans usuwa wszystkie stałe blokady zakresów; CLR_RANGE_TBANS: !clrrangetempbans usuwa czasowe. Zmiana całego zakresu może objąć wiele osób za wspólną siecią.

## Konta i zarządzanie hubem
- ADDREGUSER: !reguser <nick> <profil> rozpoczyna rejestrację, a !addreguser <nick> <hasło> <profil> dodaje konto z hasłem. DELREGUSER: !delreguser <nick> usuwa konto. Przyznawaj wyższy profil wyłącznie zaufanej osobie.
- TOPIC: !topic <tekst> zmienia temat, !topic off wyłącza temat. MASSMSG: !massmsg <tekst> pisze do wszystkich, !opmassmsg <tekst> do operatorów.
- REFRESHTXT: !reloadtxt przeładowuje komendy i odpowiedzi tekstowe. RSTHUB: !restart restartuje hub; wcześniej poinformuj użytkowników.
- RSTSCRIPTS: !getscripts pokazuje skrypty; !startscript <plik>, !stopscript <plik>, !restartscript <plik> i !restartscripts sterują skryptami. Zatrzymanie skryptu ochronnego lub restart skryptów może zmienić działanie huba.

## Prefiks i granice menu
Domyślny prefiks komend wbudowanych to !, ale administrator może go zmienić w Ustawieniach DcHub przez ChatCommandsPrefixes. Menu Lua wybiera jego pierwszy znak przy logowaniu. Polecenia tekstowe i skrypty mogą mieć własną składnię; +historia pozostaje stałe. Po wyłączeniu skryptów Lua menu nie zostanie wysłane. Skrypt menu wymaga obsługi rozszerzenia NMDC UserCommand przez klienta; wbudowany Klient DC pokazuje je po zalogowaniu w menu kontekstowym czatu i listy użytkowników. W razie wątpliwości użyj polecenia !help po połączeniu, bo silnik jest ostatecznym źródłem dostępnych uprawnień.
GUIDE,
    ],
        'panel-zapora' => [
            'group' => 'Moduły programu',
            'title' => 'Zapora: porty Windows i ochrona przed floodem',
            'summary' => 'Reguły dla DcHub i REG, automatyczna blokada IP oraz granice ochrony.',
            'body' => <<<'GUIDE'
## Uprawnienia i reguły portów
Na karcie Zapora sprawdź status uprawnień. Zarządzanie regułami Windows może wymagać wybrania Uruchom ponownie jako administrator i potwierdzenia systemowego monitu. Reguły dotyczą skonfigurowanych listenerów i portów; sprawdź bieżącą konfigurację przed zmianą. Reguła lokalna nie uruchamia usługi, nie otwiera portu w routerze i nie omija NAT/CGNAT. Dostęp z Internetu sprawdź z innego łącza. Osobny przewodnik o diagnozowaniu tych warstw znajduje się w [rejestrze błędów zapory](/article.php?slug=panel-bledy-zapora).

## Automatyczna blokada adresów
Opcja Włącz automatyczną blokadę adresów IP przy zbyt wielu połączeniach uruchamia lokalną ochronę przed zalewem połączeń. Ustaw Maks. połączeń, okno czasowe w sekundach i długość blokady w minutach. Domyślne wartości pól to 20 połączeń, 10 sekund i 30 minut; dostosuj je ostrożnie, aby nie odcinać wielu użytkowników za wspólnym NAT. Lista zablokowanych IP pokazuje czas końca blokady. Odśwież ponownie wczytuje listę, a Odblokuj zaznaczony adres usuwa wybraną blokadę.

## Zabezpieczenia huba i ograniczenia
Dodatkowe limity silnika DcHubList ustawisz w DcHub → Ustawienia DcHub, np. MaxConnSameIP, MinReConnTime i AntiMoGlo. REG / ochrona na karcie Pinger ma oddzielną listę błędnych zgłoszeń i 24-godzinnych blokad; nie myl jej z blokadami anty-floodowymi. Lokalna zapora może pomóc przy ataku z pojedynczego IP, ale nie zatrzyma rozproszonego DDoS ani zalania łącza. Do publicznego huba rozważ hosting z ochroną sieciową.
GUIDE,
        ],
        'panel-phpmyadmin' => [
            'group' => 'Moduły programu',
            'title' => 'PhpMyAdmin: lokalny podgląd bazy w panelu',
            'summary' => 'Osadzony WebView2, dozwolone adresy lokalne i bezpieczna obsługa bazy.',
            'body' => <<<'GUIDE'
## Czym jest ta karta
PhpMyAdmin w aplikacji to osadzony widok strony lokalnego serwera przez Microsoft Edge WebView2. Program nie instaluje automatycznie publicznej instancji PhpMyAdmin i nie daje dostępu do zdalnego panelu strony Hublist.pl. Uruchom własny lokalny serwer WWW i bazę MySQL/MariaDB z PhpMyAdmin, np. w XAMPP, a potem otwórz główną kartę PhpMyAdmin.

## Otwieranie adresu
W polu Lokalny adres URL wpisz adres lokalnego PhpMyAdmin i wybierz Przejdź. Dopuszczone są tylko HTTP/HTTPS na localhost, 127.0.0.1 lub ::1; publiczne domeny i inne adresy nie przejdą kontroli. Jeżeli strona jest niedostępna, sprawdź, czy serwer WWW działa i czy port/adres są poprawne. Do osadzenia widoku potrzebny jest działający WebView2 Runtime.

## Logowanie i bezpieczeństwo
Login root i hasło podawaj wyłącznie na stronie PhpMyAdmin wewnątrz widoku. Panel Direct Connect nie pobiera ich z formularza i nie przechowuje. Wykonaj kopię bazy przed zmianą tabel lub danych; usunięcie bądź modyfikacja danych może zepsuć aplikacje korzystające z tej bazy. Nie wystawiaj lokalnego PhpMyAdmin bezpośrednio do Internetu. Hasło do PhpMyAdmin nie jest ani kluczem zarządzania demo, ani kodem parowania pingera.
GUIDE,
        ],
    ];

    $programArticles = [
        'panel-program-historia' => [
            'file' => 'historia-i-funkcje.md',
            'title' => 'Panel Direct Connect: historia prac i gotowe funkcje',
            'summary' => 'Przegląd rozwoju Hublist.pl i aplikacji Windows, ważnych usprawnień oraz problemów rozwiązanych podczas prac.',
        ],
        'panel-program-technologie' => [
            'file' => 'architektura-i-technologie.md',
            'title' => 'Panel Direct Connect: architektura i wykorzystane technologie',
            'summary' => 'Jak współpracują serwis PHP, baza danych, API, pinger, klient DC i osadzony hub oraz z jakich technologii korzystają.',
        ],
        'panel-program-status' => [
            'file' => 'status-i-dalsze-prace.md',
            'title' => 'Panel Direct Connect: status, testy i dalsze prace',
            'summary' => 'Co potwierdzają testy, jakie scenariusze wymagają sprawdzenia na żywo i co warto zrobić przed kolejnym wydaniem.',
        ],
        'panel-program-bledy' => [
            'file' => 'bledy-i-rozwiazania.md',
            'title' => 'Panel Direct Connect: błędy, przyczyny i rozwiązania',
            'summary' => 'Przegląd udokumentowanych problemów projektu, ich powiązań, wdrożonych poprawek i spraw nadal wymagających potwierdzenia.',
        ],
        'panel-bledy-pinger' => [
            'file' => 'bledy-pinger.md',
            'title' => 'Błędy pingera: pomiary, harmonogram i katalog',
            'summary' => 'Problemy pomiarów, API, statystyk, synchronizacji katalogu oraz różnice między zmianą lokalną a wdrożeniem.',
        ],
        'panel-bledy-klient-dc' => [
            'file' => 'bledy-klient-dc.md',
            'title' => 'Błędy klienta DC: połączenia i transfery',
            'summary' => 'Udokumentowane problemy handshake NMDC/ADC, logowania, list plików i transferów P2P oraz ich status testów.',
        ],
        'panel-bledy-dchub' => [
            'file' => 'bledy-dchub.md',
            'title' => 'Błędy DcHubList: REG, TLS i boty',
            'summary' => 'Problemy silnika DcHubList, protokołów, rejestracji, certyfikatów i aktywowania skryptów.',
        ],
        'panel-bledy-zapora' => [
            'file' => 'bledy-zapora.md',
            'title' => 'Błędy zapory: porty Windows, router i dostęp',
            'summary' => 'Jak odróżnić lokalną zaporę od NAT, routera, TLS i ograniczeń ochrony przed floodem.',
        ],
    ];
    foreach ($programArticles as $slug => $article) {
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'content-pages' . DIRECTORY_SEPARATOR
            . 'program' . DIRECTORY_SEPARATOR . $article['file'];
        $body = file_get_contents($path);
        if ($body === false) {
            throw new RuntimeException('Nie można odczytać źródłowego artykułu programu: ' . $article['file']);
        }
        $guides[$slug] = [
            'group' => ($slug === 'panel-program-bledy'
                || strpos($slug, 'panel-bledy-') === 0) ? 'Błędy' : 'Moduły programu',
            'title' => $article['title'],
            'summary' => $article['summary'],
            'body' => trim($body),
        ];
    }

    return $guides;
}