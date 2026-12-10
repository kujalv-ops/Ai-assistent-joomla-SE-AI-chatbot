# Ai-assistent-joomla-SE-AI-chatbot

SE AI Chatbot Local je komunitní úprava rozšíření SE AI Chatbot pro Joomla 5 a 6. Přidává chat na web, umožňuje odpovídat ze znalostní báze a podporuje OpenAI i poskytovatele s rozhraním kompatibilním s OpenAI.

Pracovní verze **3.9.2.5** na větvi `inovace` vychází ze **SE AI Chatbot 3.9.2** od SE Extensions (SE24MEDIA). Přidává odolnější přepnutí indexu u Joomla článků, VirtueMartu a zdrojů typu Website URL. Projekt je vyvíjený nezávisle na původním výrobci.

## Sestavení a instalace

V PowerShellu 7 spusťte z kořene repozitáře:

```powershell
./Sestav-balicek.ps1
```

Skript sestaví instalační ZIP ze složky [zdroj](zdroj). Balíček nahrajte v administraci Joomla přes **System → Install → Extensions**. Aktualizaci nejprve ověřte na kopii webu. Postup konfigurace a aktualizace je v [návodu k vyzkoušení](JAK-VYZKOUSET.md).

Zdrojové soubory zahrnují komponentu **com_seaichat**, modul **mod_seaichat** a konzolový plugin pro reindexaci znalostní báze. Chyby a náměty na další vývoj lze přidávat do GitHub Issues.

## Licence

Původní kód © 2026 SE Extensions. Kód je dostupný pod [GNU GPL verze 2 nebo novější](LICENSE). Přehled úprav obsahuje [ZMENY.txt](zdroj/ZMENY.txt).
