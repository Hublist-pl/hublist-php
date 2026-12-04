## Zakres artykułu
Ten rejestr obejmuje problemy pomiarów, harmonogramu, zapisu wyników i katalogu. Zapisuje objawy oraz wnioski z testów, ale odróżnia poprawkę w kodzie lokalnym od wdrożenia na stronie.

## Statusy
- **Naprawione i przetestowane lokalnie** — scenariusz ma test lub został odtworzony w środowisku testowym.
- **Zmiana lokalna; wdrożenie do potwierdzenia** — kod lub artykuł nie został potwierdzony na hostingu.
- **Otwarte** — potrzebny jest test z rzeczywistym hubem, inną siecią albo środowiskiem produkcyjnym.

## Pomiar i API

### Bot HublistDcHub nie miał rozpoznanego taga klienta
Pinger może zapisać tylko tożsamość klienta, którą rzeczywiście dostanie w NMDC `$MyINFO` lub ADC `BINF`. Ujednolicono tag silnika do `HublistDcHub V:563,M:A,H:0/0/0,S:0`; share i sloty bota pozostają równe zero. Parser NMDC zapisuje nazwę `HublistDcHub` i wersję `563`; ADC przekazuje je w polach `AP`/`VE`. Tag dopisano również do opisów botów skryptowych; dokumentacja PtokaX potwierdza, że opis `RegBot` jest wysyłany w MyINFO. `test-dc-client.ps1` przeszedł 240 asercji. Nadal trzeba potwierdzić na żywym hubie, że wyniki z tagiem pojawiają się w tabeli użytkowników po nowym pomiarze.

### Aktualizacja 15 listopada 2026 — PtokaX usuwał pingera przed odczytem statystyk
Log testowego huba #406 potwierdził handshake NMDC oraz wysłanie `$GetNickList`, `$MyINFO` i `$BotINFO`, po czym pojawiało się `User removed`. Próba z `$0$` w deklarowanym udziale nie rozwiązała problemu, więc nie ma podstaw wskazywać limitów share’u/slotów huba jako przyczyny. W kliencie poprawiono obsługę timeoutu pojedynczej ramki: odczyt trwa dalej do deadline'u sesji zamiast traktować chwilowy timeout jako koniec strumienia. Share pingera ponownie pochodzi z profilu.

Testy lokalne protokołu DC przeszły (237 asercji); wersja 386 została skompilowana. Na żywym PtokaX trzeba potwierdzić `$NickList`, żądania `$GetINFO`, odebrane `$MyINFO` użytkowników i sumę share’u. Sam `User removed` nie mówi, która strona zamknęła połączenie, więc przy powtórce należy zachować diagnostykę klienta i log serwera.

### Handshake huba testowego działa, ale odczyt statystyk kończy się resetem połączenia
Strona huba #406 (`77.163.100.147:4112`) pokazywała status „Działa”, czas zestawienia ok. 2 ms oraz błąd „Nawiązane połączenie zostało przerwane przez oprogramowanie zainstalowane w komputerze-hoście” po ok. 11 s; użytkownicy i share nie zostały zapisane. Oznacza to, że handshake NMDC przeszedł, lecz z samego wyniku nie wiadomo, czy zerwanie następuje przy `$NickList`, `$GetINFO`/`MyINFO`, czy innym etapie. Build 384 dodaje te zdarzenia do diagnostyki i kolumny logu w „Ostatnich pomiarach”, w tym odczytane nicki i share, gdy są dostępne. Zbudowano lokalnie i przeszło 237 testów protokołu DC; nie powtórzono jeszcze pomiaru testowego huba ani nie zainstalowano builda w aktywnym panelu.

### Pinger Windows nie pojawiał się na głównym czacie huba
Skrypt PtokaX rozpoznawał `$BotINFO` dla NMDC i metadane wejścia ADC/ADCS, ale oba powiadomienia wysyłał `SendPmToOps`, czyli tylko prywatnie operatorom. Obecnie filtr wysyła jeden publiczny komunikat z IP, nickiem, buildem i linkiem katalogowym. Nie wyłącza to żadnych kontroli treści ani jawnych reguł klienta. Bot huba już przedstawia share 0 przez `SS0`/`$0$`; domyślny tag jest teraz `HublistDcHub V:<build>`. Pełna aplikacja build 380 została zbudowana, zainstalowana lokalnie i uruchomiona; interfejs potwierdził tag `HublistDcHub V:380`. Nowe testy powiadomień przechodzą, ale cały `test-hub-server.ps1` nadal zatrzymuje się na istniejącej asercji `_lastAddedRegistration`. Backupy buildów 243, 265, 267 i 271 również miały powiadomienia prywatne. Nie potwierdzono jeszcze publicznego pinga — zakładka Pinger nie wyświetliła listy pomiarów po przełączeniu.

### Bot Ollama zgłaszał `UnicodeDecodeError` i nie odbierał pytań
Log huba pokazywał ten sam wyjątek wielokrotnie. Lua zapisywał pytanie w lokalnym kodowaniu Windows, natomiast Python otwierał plik wymuszając UTF-8. `HublistOllama.py` odczytuje teraz bajty, dekoduje UTF-8, a przy błędzie używa strony kodowej Windows. Testy polskich znaków UTF-8/CP1250 przeszły; poprawiony skrypt został przeładowany w działającym hubie. Osobny test lokalnego API czatu modelu `qwen2.5-coder:latest` zwrócił odpowiedź. Ollama została zrestartowana za zgodą użytkownika, a `/api/tags` po restarcie zwróciło 10 modeli. Pełna aplikacja skompilowana jako build 378; końcowe potwierdzenie odpowiedzi bota na czacie huba pozostaje do wykonania.

### Brak linku katalogu w powiadomieniu operatora huba (ADC/ADCS)
NMDC przekazuje metadane wejścia pingera przez `$BotINFO`, ale wcześniej ADC/ADCS nie przekazywał wersji kompilacji ani adresu wpisu katalogowego. Pinger Windows dołącza teraz `HUBLIST_VERSION`, `HUBLIST_DISPLAY_VERSION` i `HUBLIST_STATS` do deklarowanej wersji ADC, a skrypt PtokaX może z nich złożyć prywatne powiadomienie operatorom z adresem IP, nickiem, buildem i linkiem do konkretnego huba. Wersja full skompilowana jako build 375; zmiana skryptu Lua wymaga zainstalowania go na hubie. Test regresyjny jest dodany, ale pełny test zatrzymuje się wcześniej na błędzie `_lastAddedRegistration`, więc scenariusz wymaga jeszcze potwierdzenia po naprawie fixture lub na środowisku testowym.

### Brak aktualnej wersji kompilacji lub adresu hublisty w opisie wejścia pingera
Pinger przekazuje metadane w `$BotINFO`: `HUBLIST_VERSION` zawiera identyfikator czasu kompilacji i numer builda, `HUBLIST_DISPLAY_VERSION` — numer builda oraz lokalny czas, a `HUBLIST_STATS` dokładny adres katalogu. Dla globalnego huba link ma postać `https://hublist.pl/global_hublist.php?q=<host>&polish=1` (parametr zakresu jest dopisywany dla polskiej listy); dla zatwierdzonego huba lokalnego `https://hublist.pl/hub.php?id=<id>`. Jeśli opis nie pokazuje aktualnego builda, sprawdź, czy uruchomiono aktualny EXE i czy log wejścia wysyła `$BotINFO`; sama kompilacja nie podmienia działającego programu.

### Udany handshake, ale zapis pomiaru zwracał HTTP 500
Opcjonalny reklamowany port mógł mieć wartość `null`, a funkcja API zakładała, że zawsze otrzyma adres. Poprawiono obsługę braku tego pola i dodano regresję. To błąd zapisu wyniku, nie dowód, że hub nie odpowiadał. **Test lokalny przeszedł; wdrożenie i zapis na produkcyjnej bazie wymagają potwierdzenia.**

### Nieudany ping zastępował znane statystyki zerami
Brak odczytu użytkowników lub share był zapisywany jako prawidłowe zero. Rozdzielono brak wartości (`NULL`) od rzeczywistego zera, aby błąd połączenia nie kasował ostatnich znanych statystyk. **Poprawka ma testy lokalne; nieudany pomiar na produkcji należy nadal diagnozować, a nie interpretować jako zero użytkowników.**

### Brak metadanych błędnie oznaczał hub jako offline
Pusty NMDC `NickList`, brak `IINF`/HubINFO, późniejszy timeout lub nieudane logowanie nie powinny unieważniać poprawnego głównego handshake'u. Poprawiono rozdzielenie stanu endpointu od metryk uzupełniających oraz obsługę odpowiedzi ADC z SID i bez niego. Pinger nie powinien też zmieniać głównego portu na dodatkowy port reklamowany przez hub. **Wybrane ścieżki są pokryte testami; kompatybilność różnych hubsoftów wymaga testów zewnętrznych.**

### Ręczne pingi czekały na kolejkę i blokowały inne endpointy
Wcześniejszy model kolejki powodował opóźnienia, a współdzielona blokada sieciowa i duplikaty hosta/portu mogły zajmować workerów. Kolejkę zleceń usunięto: harmonogram wybiera huby według interwału, kliknięcie uruchamia pomiar bezpośrednio, a lease służy wyłącznie do ochrony przed równoległym pomiarem tego samego huba/endpointu. Aplikacja Windows ogranicza współbieżność do czterech workerów. Zakładka „Do sprawdzenia” jest podglądem wymagalnych pomiarów, nie kolejką FIFO; wykluczenia dotyczą sparowanej aplikacji i można je przywrócić. **Logikę pokrywają testy; działanie na hostingu wymaga aktualnego API.**

## Katalog i pingi tymczasowe

### Usunięty hub nadal pojawiał się w „Najnowszych zgłoszeniach”
Tymczasowe migawki szybkich pingów mogły pozostać po usunięciu huba, a aplikacja Windows nie zawsze odświeżała wspólny katalog. Dodano czyszczenie powiązanych migawek przy usuwaniu i odświeżanie list po wejściu w karty katalogu, własnych hubów i oczekujących. **Zmiana strony wymaga wdrożenia PHP; test lokalny nie dowodzi aktualizacji hostingu.**

### Nie było jasne, kto i kiedy wykonał pomiar
Dodano pochodzenie zgłoszenia i ostatniego pomiaru oraz 7-dniowy dziennik etapów pracy pingera: przydział, TCP/TLS, handshake, ponowienia i wynik. Jeżeli aplikacja lub sieć zniknie przed wysłaniem zdarzenia końcowego, przyczyny nie da się wiarygodnie odtworzyć.

Szybkie sprawdzenie WWW i ręczny ping administratora są osobnymi pomiarami, a nie zgłoszeniem do moderacji. Tymczasowe wyniki mogą być widoczne w „Oczekujących”; usunięcie pomiaru nie usuwa huba, a usunięcie huba czyści też jego powiązane migawki. Pomiar nie zatwierdza wpisu. **Zmiany kodu strony trzeba wdrożyć i sprawdzić.**

### Testy nie potwierdzały całej ścieżki lub pakietu
Zdarzały się niezależne awarie testu rozpoznawania oprogramowania, testów protokołów, kopiowania zablokowanego pliku i pakowania ZIP. Dlatego w dzienniku oddzielamy testy celowane, pełny zestaw, kompilację i faktyczne wdrożenie. Jedno nie zastępuje drugiego.

## Otwarte sprawy
- Sprawdzić zmienione PHP i migracje na kopii bazy oraz po wgraniu na hosting.
- Potwierdzić zachowanie API, crona i pingerów Windows na rzeczywistych hubach.
- Wyniki symulacji i lokalne testy nie potwierdzają dostępności publicznego DNS, routera ani każdego hubsoftu.
- Nie raportować pełnego PASS, jeśli zestaw zatrzymał się na wcześniejszej, niezwiązanej asercji.

Powiązany [główny rejestr błędów projektu](/article.php?slug=panel-program-bledy) oraz [status, testy i dalsze prace](/article.php?slug=panel-program-status).
