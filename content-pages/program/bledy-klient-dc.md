## Zakres i status
Opis dotyczy klienta Direct Connect w Panel Direct Connect: połączeń z hubem, listy użytkowników, wyszukiwania i transferów P2P. Test symulowanego huba lub peera potwierdza wybraną ścieżkę kodu, nie pełną zgodność ze wszystkimi programami DC.

## Błędy połączenia i handshake'u

### AirDC++ widział użytkowników, ale czat główny nadal nie działał
Komunikat `invalid hub state (current state 2)` oznaczał, że klient pozostał w stanie `IDENTIFY`. Oprócz wymagania, by własne pole CID (`ID`) zgadzało się z CID klienta, ADC wymaga wysłania obecności pozostałych użytkowników przed własnym `BINF`. Analiza PtokaX wykazała, że lista zawiera `$NickList`, wpisy `$MyINFO`, a następnie `$OpList`; zatem `$NickList` sam nie oznacza końca listy. Mostek wysyła własne `BINF` dopiero po przetworzeniu `$OpList`, a test sprawdza obecność operatora przed własnym wpisem. **Build 251 nie zawiera tej poprawki. Nowa zmiana nie została jeszcze skompilowana ani pomyślnie zweryfikowana testem integracyjnym; działanie czatu w AirDC++ pozostaje niepotwierdzone.**

### Bajtowy klucz NMDC był kodowany jak tekst UTF-8
Klucz challenge-response NMDC zawiera bajty, które nie są zwykłym tekstem UTF-8. Błędne kodowanie powodowało odrzucenie połączenia P2P, mimo że hub był osiągalny. Poprawiono obsługę klucza jako danych bajtowych oraz kolejność ramek handshake'u. **Regresja z bajtami spoza ASCII i symulowany peer przeszły; rzeczywisty peer z Internetu pozostaje osobnym testem.**

### Klient reklamował rozszerzenia, których nie obsługiwał
Nieprawidłowa deklaracja `$Supports` mogła powodować, że hub klasyfikował klienta jako uszkodzonego pingera. Ograniczono deklaracje do faktycznie obsługiwanych funkcji. **Testy lokalne przeszły; zachowanie hubów innych producentów może się różnić.**

### ADC używało niewłaściwego SID lub pomijało odpowiedzi IINF
Część hubów wysyła `IINF` z SID albo bez niego. Użycie identyfikatora klienta zamiast SID nadanego w `ISID` albo zbyt restrykcyjne parsowanie powodowało przedwczesne rozłączenie i brak statystyk. Parsery obsłużono dla obu wariantów i zachowują dane otrzymane przed późniejszym timeoutem. **Testy parsera i integracja ADCS potwierdziły wybrane ścieżki; nie zastępuje to macierzy rzeczywistych hubsoftów.**

### Logowanie ADC/ADCS nie działało przez niezależny serwer
Wcześniejszy listener ADC/ADCS miał osobny stan użytkowników, nie współdzielony z silnikiem DcHubList. Zintegrowano mostek z tym samym silnikiem huba, poprawiono kolejność logowania i obsługę HPAS oraz magazyn haseł DPAPI. **Test integracyjny potwierdził testowane logowanie i współdzieloną obecność; pełna zgodność klientów, komend i transferów nadal wymaga testów zewnętrznych.**

## Share i transfery

### Hub widział share równe zero albo transfer nie znajdował pliku
Deklaracja samego rozmiaru nie wystarcza do udostępniania. Dodano indeks folderów, listy plików, wyszukiwanie i ścieżki transferu, a pobrane dane sprawdzają TTH, jeśli hash jest dostępny. Dostępne są też anulowanie i wznowienie wybranych transferów. **Symulacje potwierdzają tylko testowane ścieżki. Udane pobranie rzeczywistego pliku przez dwóch niezależnych klientów nie jest uznane za potwierdzone.**

### Połączenie z hubem mylono z działającym P2P
Handshake potwierdza sesję z hubem, nie połączenie zwrotne z peerem. Tryb aktywny/pasywny, NAT, zapora, publiczny adres, porty, sloty i dostępność drugiego klienta wpływają na transfer niezależnie. Diagnozuj te warstwy osobno.

## Co sprawdzić przed zgłoszeniem błędu
- Zanotować protokół NMDC/NMDCS/ADC/ADCS, adres i port, tryb aktywny/pasywny oraz dokładny komunikat.
- Oddzielić błąd logowania do huba od wyszukiwania, listy plików i transferu P2P.
- Przy transferze sprawdzić, czy plik jest w zaindeksowanym share, czy peer jest dostępny i czy TTH zgadza się po pobraniu.
- Powtórzyć test z niezależnym klientem lub drugim łączem. Loopback nie weryfikuje routera, NAT ani Internetu.

Szczegóły pozostałych obszarów zawiera [główny rejestr błędów](/article.php?slug=panel-program-bledy).
