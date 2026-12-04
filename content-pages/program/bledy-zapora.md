## Zapora Windows nie jest zaporą routera
Reguła programu Windows Firewall pozwala lub blokuje ruch na danym komputerze. Nie uruchamia usługi, nie tworzy przekierowania NAT i nie otwiera portu w routerze ani u dostawcy hostingu. Dostępność z Internetu trzeba sprawdzić z innego łącza.

## Objawy i typowe przyczyny

### Usługa działa lokalnie, ale inni nie mogą się połączyć
Możliwa jest brakująca reguła Windows Firewall, niewłaściwy port nasłuchu, filtr routera, brak przekierowania TCP, CGNAT albo błędny publiczny DNS. Sprawdź każdy element oddzielnie i potwierdź port z zewnętrznej sieci. Test z `localhost` nie potwierdza dostępności publicznej.

### Otwarty port DC nie naprawia transferów P2P
Połączenie z hubem i połączenie peer-to-peer używają odrębnych ścieżek. Klient aktywny może wymagać osiągalnego portu przychodzącego i przekierowania routera; klient pasywny ma inne ograniczenia. Zweryfikuj porty wyszukiwania/transferu w samym kliencie DC, nie tylko port huba.

### NMDCS/ADCS nie działa po otwarciu portu
Oprócz reguły TCP potrzebny jest uruchomiony endpoint TLS i prawidłowy certyfikat. Certyfikat może być samopodpisany, wygasły albo niezgodny z nazwą DNS. Otwarcie portu nie wystawia certyfikatu i nie ustanawia zaufania klienta.

### Instalator lub aplikacja nie mogły zmienić reguł
Zmiana lokalnych reguł może wymagać uprawnień administratora systemu i potwierdzenia UAC. Sprawdź status i dziennik aplikacji; nie uznawaj braku uprawnień za błąd sieci huba. Po zmianie portu zweryfikuj regułę dla właściwego listenera.

## Ochrona przed floodem a dostępność sieci
Limity silnika DcHubList, ograniczenia REG i lokalne reguły Windows Firewall dotyczą różnych warstw. Przykładowo REG może czasowo blokować IP po serii nieudanych zgłoszeń, ale nie jest ochroną przed rozproszonym atakiem ani przeciążeniem łącza. Lokalna zapora również nie zatrzyma ruchu, który wyczerpuje przepustowość przed dotarciem do komputera. Dla publicznej usługi potrzebna może być ochrona po stronie dostawcy hostingu.

## Lista kontrolna diagnostyki
1. Upewnij się, że właściwa usługa nasłuchuje na oczekiwanym interfejsie i porcie.
2. Sprawdź, czy reguła Windows dotyczy tego protokołu, portu i programu.
3. Zweryfikuj przekierowanie TCP na routerze i publiczny adres; uwzględnij CGNAT.
4. Sprawdź DNS, certyfikat i wymagane wersje TLS.
5. Powtórz próbę z urządzenia w innej sieci i zapisz dokładny błąd oraz czas.

Domyślne porty aplikacji są tylko wartościami początkowymi i można je zmienić. Zmiana portów nie aktualizuje automatycznie konfiguracji routera. Szczegóły znajdziesz też w artykule [Zapora: porty Windows i ochrona przed floodem](/article.php?slug=panel-zapora).
