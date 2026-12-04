## Serwis Hublist.pl
Witryna jest napisana w PHP 8.1 lub nowszym i korzysta z MySQL 5.7+ albo MariaDB 10.3+ przez PDO MySQL. Zależnie od używanych funkcji wymagane są rozszerzenia cURL, DOM, JSON, OpenSSL, BZip2, Fileinfo oraz Hash z algorytmem Tiger wymaganym przez ADC. Apache z obsługą `.htaccess` jest zalecany. Cron uruchamia okresowy pinger i synchronizację feedów; połączenia wychodzące HTTPS i TCP są potrzebne do pomiarów oraz pobierania źródeł. Composer nie jest wymagany.

Panel WWW zawiera publiczny katalog, zgłoszenia i moderację, artykuły, ustawienia, API dla sparowanych aplikacji oraz tabele wyników i zadań. Publiczne źródła HublistGlobal są pobierane jako feedy, a import i pomiar globalny nie zastępują ręcznej moderacji katalogu lokalnego.

## Aplikacja Windows
Panel Direct Connect jest aplikacją C# WinForms dla Windows i wymaga .NET Framework 4.6.1 lub nowszego. Pełny wariant i Demo korzystają z odrębnych zakresów funkcji. Wbudowany hub i jego aplikacyjna integracja są rozwijane pod nazwą silnik DcHubList; bazują na kodzie upstream PtokaX 0.5.3.0, budowanym w C++ i używającym Lua 5.4. Aplikacja dołącza runtime CPython dla skryptów Python, a integracja z lokalnym PhpMyAdmin używa Microsoft Edge WebView2.

Pozostałe biblioteki i składniki używane w rozwiązaniu obejmują BouncyCastle do wybranych operacji kryptograficznych, NLua/KeraLua do integracji Lua, SQLite do lokalnych danych historii logowania oraz zlib i biblioteki protokołów/transferu. Wymagania i skład zależności mogą się różnić między komponentami i paczkami; przed dystrybucją trzeba zachować licencje oraz informacje o autorach komponentów osób trzecich. Bazowy kod upstream PtokaX jest objęty GPLv3; pakiet danych GeoNames używany przez Trivia — CC BY 4.0.

## Jak łączą się komponenty
- Witryna przechowuje konfigurację katalogu, konta aplikacji, zadania pingera i wyniki; klient Windows uwierzytelnia się przez sparowany token i przesyła pomiary do API HTTPS.
- DcHubList jest silnikiem huba uruchamianym lokalnie przez aplikację. Obsługuje NMDC/NMDCS, a most aplikacji dodaje ADC/ADCS do wspólnego stanu huba. Bazowy kod upstream PtokaX jest zachowany z wymaganymi informacjami o autorstwie i licencji.
- Klient DC łączy się z hubami jako klient Direct Connect, a transfery plików realizuje bezpośrednio między peerami. Hub nie jest pośrednikiem przesyłającym pliki.
- Zapora Windows jest konfigurowana przez aplikację, lecz router, NAT, publiczny adres i reguły hostingu pozostają osobnymi elementami infrastruktury.
- Klucze i tokeny aplikacji nie powinny być kopiowane do artykułów, logów publicznych ani repozytorium. Konfiguracja wdrożenia i sekrety pozostają poza publikowanym kodem.

## Granice tego opisu
Lista technologii pochodzi z dokumentacji projektu i nie zastępuje wykazu licencji generowanego dla konkretnego wydania. Nie oznacza też, że wszystkie dodatki są włączone w każdej paczce. Przed opublikowaniem nowej wersji sprawdź jej rzeczywistą zawartość, licencje, wersje zależności i instrukcje aktualizacji.
