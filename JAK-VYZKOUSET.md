# SE AI Chatbot Local 3.9.2.5 — inovace

První pracovní verze obsahuje funkce původního plánu Pro. Jejich dostupnost řídí instalace Joomla. Aktivační a aktualizační služby SE24MEDIA jsou odpojené. Původní oznámení o autorství a licence GPL zůstávají součástí balíčku.

## Instalace na testovací Joomla

1. V **System → Install → Extensions** nahraj instalační ZIP sestavený skriptem [Sestav-balicek.ps1](Sestav-balicek.ps1).
2. Otevři **Components → SE AI Chatbot → Settings**. V **AI Provider** vyber **OpenAI (GPT)** a model dostupný pro svůj OpenAI projekt. V nabídce jsou také GPT‑6 Luna, GPT‑6.1 Terra, GPT‑6.2 Sol a GPT‑6.2 Astra. Volitelné pole **OpenAI model ID** má přednost před nabídkou. Po vymazání pole se opět použije model z nabídky. Pro vlastní službu vyber **OpenAI-compatible**, vyplň úplnou HTTPS adresu končící `/chat/completions` a identifikátor modelu.
3. Použij **Save All Settings**. V poli API Key vlož klíč vydaný zvolenou službou, použij **Test** a potom **Save Key**. Vlastní endpoint má samostatný klíč a po změně jeho adresy se klíč znovu uloží pro novou adresu.
4. Zapni chat a pro plovoucí widget vyber stránky, kde se má zobrazit. Otevři vybranou stránku a polož zkušební dotaz. Ve znalostní bázi můžeš vytvořit více zdrojů a v nastavení upravit systémový prompt.

Balíček má stejná identifikační jména rozšíření jako původní verze. Aktualizaci nainstaluj přes existující komponentu na kopii stávajícího webu a porovnej individuální konfiguraci s výchozím stavem. Při přechodu z originálu se odpojí dříve uložený aktualizační zdroj SE24MEDIA.

## Zkouška reindexace 3.9.2.5

Na testovací kopii vyber už zaindexovaný zdroj **Joomla Articles**, **VirtueMart** nebo **Website URL**. Spusť reindexaci a během zpracování zkontroluj, že chat stále nachází dříve uložený obsah. Po úspěchu ověř, že se zobrazí nový obsah a aktuální počty stran a úryvků. U URL zdroje při dočasné chybě načítání ověř zachování dříve úspěšně zaindexovaného obsahu a času poslední úspěšné indexace.

## Změny ve verzi 3.9.2.4

- Balíček při aktualizaci nepřepisuje uložené modely ani typy zdrojů EDocman. Při odebrání staré lokální aktivace ponechává uložené parametry komponenty.
- Instalátor už hromadně nemaže položky administrátorského menu. Standardní položky spravuje Joomla a případné doplnění podnabídky se týká jejího systémového menu.
- Z verze 3.10.1 jsou převzaté jazykové klíče pro editor akčních tlačítek a vybrané formuláře a filtry. Tyto nové klíče mají český překlad.

## Změny ve verzi 3.9.2.3

- Widget ověřuje protokol odkazů a kóduje texty v atributech HTML. Po aktualizaci načítá nový soubor JavaScriptu.
- Přihlášení si ponechají své konverzace. Rozhovor hosta se nově váže na jeho relaci Joomla. Starší rozehrané rozhovory hostů se ve widgetu z bezpečnostních důvodů neobnoví. Záznamy zůstávají v administraci.
- Je-li zapnuté potvrzení zpracování údajů, server zkontroluje potvrzení před voláním AI. Nová výchozí informace popisuje ukládání zpráv a jejich předávání poskytovateli. Vlastní text oznámení zkontroluj podle nastavení a pravidel cílového webu.
- Indexace URL povoluje veřejný HTTP a HTTPS na standardních portech. Ověřuje adresu i po přesměrování a používá ověřený výsledek DNS. Když se nepodaří otevřít žádná vhodná stránka, předchozí index zůstane dostupný.
- Český frontend má v balíčku překlad systémových chyb, limitů konverzace a historie. Nastavené vlastní texty widgetu mají přednost.

## Testy předchozích verzí

- Na místní Joomla 6.2.2 prošla aktualizace a porovnání uložených nastavení. Přihlášený uživatel obnovil vlastní historii z předchozí verze. Jiný účet ani host ji nedostali a pokus o reset z druhého účtu ji nezměnil.
- Lokální HTTPS simulátor potvrdil odmítnutí dotazu bez souhlasu, běžnou odpověď po jeho potvrzení, zachování vlastního rozhovoru po obnově stránky, oddělení hostů a české hlášení limitu. Prohlížeč prošel od zobrazení oznámení přes odeslání dotazu až po obnovu historie.
- Ověřeno kódování HTML atributů a běžné odkazy, odmítnutí interních adres a načtení veřejné stránky IANA přímo i po přesměrování.
- Ve verzi 3.9.2.2 prošel výběr všech čtyř modelů, použití vlastního ID, návrat k výběru z nabídky a přímé volání Chat Completions přes místní HTTPS simulátor.
- U verze 3.9.2.1 na čisté Joomla 5.4.12 a 6.2.2 prošla instalace, otevření administrace, uložení nastavení a API klíče, test připojení a odpověď návštěvnického chatu přes místní HTTPS simulátor AI.
- Na obou verzích šlo přes administraci uložit dva znalostní zdroje a dvě tlačítka. Konzolová reindexace zpracovala oba zdroje.
- Při přechodu z originálu 3.9.2 na Joomla 5.4.12 se zachoval systémový prompt, znalostní zdroj, chatová relace a vypnutý systémový plugin. Původní aktualizační zdroj byl zakázán, jeho klíč vymazán a aktivační soubor odstraněn.
- Spojení se skutečným API klíčem, zdroje v cílovém webu a integrace dalších Joomla rozšíření čekají na zkoušku na jeho testovací kopii.

## Zdrojový kód

Pracovní kód je ve složce `zdroj`. Skript [Sestav-balicek.ps1](Sestav-balicek.ps1) z něj vytvoří instalační ZIP. Další vydání výrobce patří nejprve do porovnání zdrojového kódu a následně do nového sestavení vlastní verze.
