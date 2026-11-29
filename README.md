# Divi 5 MCP

Een WordPress-plugin waarmee Claude Code (en Codex) een Divi 5-site kan bouwen, vormgeven en op SEO afstemmen via het Model Context Protocol.

- **Plugin:** `divi5-mcp/`; de installeerbare zip staat bij elke [release](https://github.com/oussamaelhajoui/divi5-mcp/releases/latest) als `divi5-mcp.zip`
- **Skill voor de AI:** `skills/divi5-page-design/`
- **Vereisten op de site:** WordPress 6.5+, PHP 7.4+, Divi 5.1+, HTTPS

## 1. Installeren op een site (nieuw of bestaand)

Doe dit per website één keer.

1. **Plugin uploaden.** Download `divi5-mcp.zip` van de [laatste release](https://github.com/oussamaelhajoui/divi5-mcp/releases/latest). wp-admin → Plugins → Nieuwe plugin → Plugin uploaden → de zip kiezen → activeren. Nieuwe versies komen daarna vanzelf binnen als update (zie "Updates" hieronder).
2. **Applicatiewachtwoord maken.** wp-admin → Gebruikers → Profiel → Applicatiewachtwoorden → naam bijvoorbeeld `Claude Code` → toevoegen. Het wachtwoord wordt één keer getoond. Gebruik een beheerdersaccount en deel het wachtwoord met niemand; plak het ook niet in een chat.
3. **Controleren dat revisies aanstaan.** De plugin weigert te schrijven als de site minder dan twee versies per pagina bewaart (`WP_POST_REVISIONS` in `wp-config.php`).
4. **Minstens één Divi 5-pagina** op de site helpt: de plugin leert van bestaande pagina's hoe jouw site modules en opmaak gebruikt.

**Updates.** De plugin kijkt bij elke updatecontrole van WordPress of er een nieuwe release is, en in wp-admin hooguit een uur later. Die verschijnt dan onder wp-admin → Plugins als "Update beschikbaar", net als bij elke andere plugin, en is met één klik te installeren. Wil je dat het vanzelf gaat, klik dan bij Divi 5 MCP op "Automatische updates inschakelen". Elke download wordt vergeleken met de controlesom van de release; klopt die niet, dan wordt er niets geïnstalleerd. Direct controleren kan met de knop "Check for updates now" op wp-admin → Instellingen → Divi 5 MCP. Uitzetten of een eigen locatie gebruiken: `define('DIVI5_MCP_UPDATE_URL', '');` (of een eigen https-adres) in `wp-config.php`.

**Na elke update van de plugin:** Claude Code haalt de lijst met tools één keer op bij het verbinden. Verbind daarom opnieuw (`/mcp` → de server kiezen → opnieuw verbinden) of sluit Claude Code af en start het opnieuw; hervatten van een eerder gesprek mag, zolang het programma opnieuw is gestart. Vraag daarna `site_info` en controleer het versienummer.

De plugin slaat per site zelf op: het siteprofiel (merk, zoekwoord, werkgebied) en het ontwerpsysteem (kleuren, lettertypes, afstanden). Die gaan niet verloren bij een update.

## 2. Koppelen aan Claude Code

Geef elke site een **eigen naam**. Die naam komt terug in elke toolnaam, zodat altijd zichtbaar is op welke site een actie plaatsvindt.

In PowerShell (vervang de waarden; de naam mag letters, cijfers en streepjes bevatten):

```powershell
$url  = "https://JOUW-SITE.nl/wp-json/divi5-mcp/v1/mcp"
$auth = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("INLOGNAAM:APPLICATIEWACHTWOORD"))
claude mcp add --transport http divi5-JOUWSITE $url --header "Authorization: Basic $auth"
```

- `INLOGNAAM` is de WordPress-inlognaam (of het e-mailadres), niet de weergavenaam.
- Spaties in het applicatiewachtwoord mogen blijven staan.
- Gebruik **geen** `--scope project`: dan komt het wachtwoord in een bestand in de projectmap.

Controleren:

```powershell
claude mcp list
```

Start daarna een nieuwe Claude Code-sessie en vraag: `geef me de site_info`. In het antwoord staat de site-URL en of de paginatools beschikbaar zijn.

Krijg je een 401, dan haalt de host de aanmeldheader weg. Zet dan in `.htaccess`, boven de WordPress-regels:

```
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
```

### Koppelen zonder applicatiewachtwoord (vanaf 0.14)

Op een site met https kan een AI-app ook koppelen met alleen het adres `https://JOUW-SITE.nl/wp-json/divi5-mcp/v1/mcp`. De browser opent wp-admin, je logt in als beheerder en klikt op **Toestaan**. Er wordt geen wachtwoord gedeeld.

```powershell
claude mcp add --transport http divi5-JOUWSITE https://JOUW-SITE.nl/wp-json/divi5-mcp/v1/mcp
```

Kies daarna in Claude Code `/mcp`, de server, en **Authenticate**. Voor Claude op het web en de desktop-app, ChatGPT, Codex en Cursor staan de stappen op **Instellingen → Divi 5 MCP → Connect an app**.

- **Connected apps** toont elke gekoppelde app met een knop om de toegang in te trekken.
- **MCP access** zet alle toegang in één keer uit, ook die met een applicatiewachtwoord.
- Een app krijgt de rechten van de beheerder die op Toestaan klikte, binnen de toolgroepen die op de site aanstaan.
- Dit werkt niet op een site zonder https of met "gewone" permalinks; gebruik dan een applicatiewachtwoord.

## 3. Meerdere websites tegelijk

Er zijn twee manieren. De eerste is de veiligste.

### A. Eén map per website (aanbevolen)

`claude mcp add` zonder `--scope` koppelt de server aan **de map waarin je het commando uitvoert**. Maak daarom per website een eigen werkmap en voeg daar alleen die ene site toe:

```
C:\Sites\tegelbedrijf\      → divi5-tegelbedrijf
C:\Sites\bakkerij\      → divi5-bakkerij
```

Open Claude Code in de map van de site waaraan je wilt werken. Die sessie ziet dan alleen die ene site en kan zich niet vergissen. Twee sites tegelijk betekent twee sessies in twee mappen.

### B. Meerdere sites in één sessie

Voeg ze toe met verschillende namen (eventueel met `--scope user` om ze overal beschikbaar te maken). Claude ziet dan per site een eigen set tools, bijvoorbeeld `divi5-tegelbedrijf` en `divi5-bakkerij`. Regels voor deze werkwijze:

- Noem in je opdracht altijd de site: "maak op **tegelbedrijf** een pagina Diensten".
- Claude roept eerst `site_info` aan op de gekozen server en noemt de site-URL voordat hij iets wijzigt. De skill schrijft dat voor.
- Twijfelt hij, dan vraagt hij het. Hij kiest niet zelf.

Een koppeling verwijderen:

```powershell
claude mcp remove divi5-JOUWSITE
```

## 4. De skill installeren

De skill legt de werkwijze vast: plannen, bouwen, het resultaat bekijken, verbeteren, SEO.

- **Voor één project:** kopieer `skills/divi5-page-design/` naar `.claude/skills/` in de werkmap van die site.
- **Voor al je projecten:** kopieer hem naar `C:\Users\<jij>\.claude\skills\`.

Een nieuwe sessie pakt de skill vanzelf op. Bij een nieuwe versie van de skill: de map opnieuw kopiëren.

## 5. Codex

Codex gebruikt dezelfde plugin en dezelfde URL. In `~/.codex/config.toml`:

```toml
[mcp_servers.divi5-JOUWSITE]
url = "https://JOUW-SITE.nl/wp-json/divi5-mcp/v1/mcp"
http_headers = { "Authorization" = "Basic <base64 van inlognaam:applicatiewachtwoord>" }
```

Verwijs in `AGENTS.md` naar `skills/divi5-page-design/SKILL.md`.

## 6. Eerste gebruik op een nieuwe site

1. `site_info` — kloppen de site en de versies, en zijn de paginatools beschikbaar?
2. Siteprofiel instellen: merk, belangrijkste zoekwoord, werkgebied.
3. Ontwerpsysteem vastleggen: Claude doet een voorstel op basis van bestaande pagina's; jij keurt het goed.
4. Een conceptpagina laten maken en de voorvertoning bekijken.

Nieuwe pagina's zijn altijd concepten. Wijzigingen aan een gepubliceerde pagina staan direct live. Elke wijziging is terug te draaien met `list_versions` en `restore_version`.

## 7. Wat de plugin kan (vanaf 0.10.0)

| Onderdeel | Wat de AI ermee kan |
|---|---|
| Pagina's | maken, bewerken, modules invoegen en verplaatsen, versies terugzetten, publiceren op verzoek |
| Ontwerp | ontwerpsysteem, Divi Design Variables en globale kleuren, presets, effecten, pagina-CSS, voorbeelden en startopzetten per module |
| Theme Builder | header, footer en sjablonen bekijken, maken en toewijzen; altijd eerst een proef (`dry_run`), daarna pas schrijven |
| Menu's en site | menu's, startpagina, sitetitel, logo en favicon |
| Media | uploaden via een eenmalige link, WebP, video naar WebM, SVG (met een SVG-plugin), alt-teksten, verwijderen |
| SEO | SEO per pagina met de SEO-plugin van de site (All in One SEO, Yoast SEO of Rank Math), controle per pagina, sitebrede instellingen, instellingen van Yoast en Rank Math, lokaal bedrijfsprofiel |
| Snelheid en cache | meten via Google PageSpeed, SiteGround-cache legen |
| Vertalingen | TranslatePress instellen (standaardtaal, extra taal, taalwisselaar als zwevende knop of in het menu), teksten opvragen, vertalen, terugzetten. Vanaf 0.11 komen de teksten van een pagina uit TranslatePress zelf: ook alinea's met vet of links (als vertaalblok), header en footer. Alt-teksten, metabeschrijving/Open Graph en paginatitel alleen als je dat aanzet (`translate_alt_and_meta`, standaard uit: het geldt voor elke pagina en met automatisch vertalen aan kost het quota) |
| SiteGround | Speed Optimizer en Security Optimizer bekijken en instellen, met de profielen "safe" en "balanced"; elke wijziging is terug te zetten |
| Plugins zoeken | zoeken op wordpress.org met beoordeling, installaties en waarschuwingen (groep plugins, standaard uit) |
| Sitebeheer | plugins, gebruikers en WordPress-instellingen; **staat standaard uit** |
| Hardening | beveiligingscontrole en instellingen toepassen of terugzetten |
| Zelf bijwerken | updates via WordPress zelf (één klik of automatisch, met controlesom); daarnaast kan de AI een zip installeren, met automatisch terugzetten |
| Header en footer | kant-en-klare opzetten voor de Theme Builder (lichte balk, transparant, gedeeld, footer) |
| Pagina kopiëren (0.11) | `duplicate_page`: een conceptkopie met opmaak, pagina-CSS, uitgelichte afbeelding, SEO-velden en gestructureerde data |
| Gestructureerde data (0.11) | FAQ (uit de accordeon van de pagina), dienst, stappenplan, artikel of eigen JSON-LD per pagina; `audit_seo` meldt wat ontbreekt |
| Thema bijwerken (0.11) | `list_themes` en `update_theme` (groep plugins): Divi bijwerken zoals wp-admin dat doet, met de licentie die in Divi is ingesteld |
| Code in head en footer | stukjes HTML (preload, meta, scripts, stijlen) in de head, na de body-opening of voor de body-sluiting, sitebreed of per pagina; een zoombare viewport in plaats van die van Divi; alleen aan de voorkant, terug te zetten (groep site_code) |
| Child theme | `functions.php` en `style.css` van het actieve child theme bewerken, met syntaxcontrole, gezondheidscheck en automatisch terugzetten; **staat standaard uit** (groep theme_files) |
| Tekstbestanden | `llms.txt`, `llms-full.txt`, `humans.txt`, `security.txt` en `ads.txt` via WordPress, zonder bestanden in de webroot; een echt bestand gaat altijd voor; controle van robots.txt en sitemap |
| Foutlog | de PHP-foutlog van de site (alleen binnen de WordPress-map, zonder paden, e-mailadressen en sleutels) en meldingen die tijdens een tool-aanroep ontstaan |
| Lighthouse | volledige PageSpeed-rapporten in delen (scores, kansen, console, netwerk, toegankelijkheid, SEO) met per fout de tool die het oplost; Divi-prestatie-instellingen en een diagnose van "eerst standaardstijlen, dan het ontwerp" |
| Koppelen zonder wachtwoord (0.14) | Claude, ChatGPT, Claude Code, Codex en Cursor koppelen met alleen het adres; een beheerder klikt in wp-admin op Toestaan. Verbonden apps zijn per stuk in te trekken en er is een hoofdschakelaar voor alle toegang |
| Canvas (0.14) | zijpanelen, pop-ups en mobiele menu's bekijken, maken, wijzigen, dupliceren en naar de prullenbak, met de interactie die ze opent |
| Opruimen (0.14) | ongebruikte presets, variabelen en kleuren vinden en na een proef verwijderen; terug te zetten |
| Iconen (0.14) | iconen zoeken op trefwoord, ook in eigen collecties van de Icon Manager |
| Vergrendelen en dupliceren (0.14) | een module vergrendelen, ontgrendelen of dupliceren; een vergrendelde module wordt niet gewijzigd zonder `force` |
| Components en Slots (0.14) | herbruikbare onderdelen van Divi 5.15+ bekijken en invoegen; de paginatools weigeren een wijziging die een onderdeel breekt |
| Eigen velden (0.14) | veldgroepen en veldwaarden van Advanced Custom Fields en Secure Custom Fields |
| Overzetten (0.14) | variabelen, presets, bibliotheek, Theme Builder, ontwerpsysteem en veldgroepen exporteren en op een andere site inlezen, eerst als proef; **staat standaard uit** (groep `transfer`) |
| Oplevercontrole (0.14) | `check_page_ready`: links naar "#", knoppen zonder doel, lege modules, voorbeeldtekst en tijdelijke afbeeldingen, voordat een pagina live gaat |
| Schermbreedtes (0.14) | alle zeven schermbreedtes van Divi 5; `site_info` toont welke op de site aanstaan |

### Ondersteunde plugins

Naast Divi 5 zelf werkt de plugin met de plugins hieronder. De versie is die waarmee de koppeling is getest. Staat een plugin niet aan, dan melden de tools dat gewoon. Dezelfde lijst staat in WordPress bij Plugins → Divi 5 MCP → "Details bekijken" en op Instellingen → Divi 5 MCP, daar met per plugin of hij op de site actief is.

| Plugin | Getest met | Wat de AI ermee kan |
|---|---|---|
| All in One SEO | 5.0.6.1 | SEO per pagina, SEO-controle, sitebrede basis (titel en beschrijving van de home, organisatie, sociale profielen) |
| Yoast SEO | 28.9 | SEO per pagina, SEO-controle, sitebrede basis en de instellingen van de gratis plugin, met terugzetten. Functies van Yoast SEO Premium zijn niet getest en worden niet gewijzigd |
| Rank Math | 1.0.283 | SEO per pagina, SEO-controle, sitebrede basis, instellingen van de gratis plugin (modules, titels, sitemap) en de redirects van Rank Math. Rank Math PRO is niet getest |
| TranslatePress | 3.4.1 | Talen en taalwisselaar instellen, teksten van een pagina vertalen en terugzetten |
| SiteGround Speed Optimizer | 7.8.6 | Cache-, front-end- en media-instellingen met profielen voor Divi 5, cache legen, terugzetten |
| SiteGround Security Optimizer | 1.7.1 | Beveiligingsinstellingen lezen, wijzigen en terugzetten; inlogbeveiliging blijft bij de eigenaar |
| Wordfence Security | 9.1.1 | Status van firewall en scans, scanproblemen, scan starten, scan- en meldingsinstellingen, bescherming strenger maken na bevestiging. Losser maken, blokkades en tweestapsverificatie blijven bij de eigenaar |
| WP Mail SMTP | 4.10.5 | E-mailinstellingen met problemen en oplossingen, afzender en niet-geheime SMTP-velden wijzigen, testmail naar de beheerder. Wachtwoorden en sleutels worden nooit gelezen of geschreven |
| WP Activity Log | 5.7.0 | Logboek lezen (gebruikers als nummer en rol, nooit IP- of e-mailadressen), instellingen wijzigen, controle van de logging. Legen of uitzetten kan niet |
| Site Kit by Google | 1.192.0 | Gekoppelde Google-onderdelen en hun ID's, dubbele of ontbrekende tags op de voorpagina, plaatsing van snippets, toestemmingsmodus, rapporten uit Search Console en Analytics. Accounts en koppelingen blijven bij de eigenaar |
| GTM4WP (Google Tag Manager for WordPress) | 2.1.1 | Alle instellingen van de plugin (containers, plaatsing, data layer, events, toestemmingsmodus), met terugzetten |
| Gravity Forms | 3.2.3.1 | Formulieren bekijken, maken en wijzigen, meldingen en bevestigingen, tellingen van inzendingen; inzendingen zelf alleen in een groep die standaard uitstaat, en dan gemaskeerd. **Gebouwd op de documentatie en nog niet tegen de echte plugin gedraaid** |
| Gravity Forms Google Analytics Add-On | 2.4.1 | Koppelingsstatus en feeds per formulier bekijken en wijzigen. **Nog niet tegen de echte add-on gedraaid** |
| 301 Redirects | 2.85 | Redirects bekijken met problemen (lussen, ketens, dode doelen), toevoegen, wijzigen, verwijderen, importeren, 404-lijst, en testen of een redirect echt afgaat |
| SVG Support | 2.6.4 | SVG-uploads via de mediatool, instellingen wijzigen met bevestiging voor alles wat de veiligheid verlaagt, controle van SVG-bestanden op scripts |
| Advanced Custom Fields | 6.8.12 | Veldgroepen bekijken, maken, wijzigen, verwijderen en terugzetten; veldwaarden van een pagina lezen en zetten (groep `acf_values`, standaard uit); de koppeling van een veld aan dynamische inhoud in Divi |
| Secure Custom Fields | 6.9.10 | Hetzelfde als bij Advanced Custom Fields |

De handleiding die de AI leest (`get_authoring_guide`) bestaat uit een kern en losse onderwerpen. De AI haalt een onderwerp op wanneer hij het nodig heeft.

## 8. Veiligheid

- De AI handelt als de WordPress-gebruiker van het applicatiewachtwoord, met diens rechten. Gebruik bij voorkeur een apart account voor de AI.
- Trek het applicatiewachtwoord in (Gebruikers → Profiel) als je de koppeling niet meer gebruikt.
- Een voorbeeldlink (`get_preview_link`) toont één concept, alleen-lezen, 30 minuten lang.
- Elke schrijfactie komt in een logboek: wp-admin → Instellingen → Divi 5 MCP.

### Sitebeheer aanzetten

De groepen **plugins**, **gebruikers** en **instellingen** staan uit. Alleen jij kunt ze aanzetten, in wp-admin → Instellingen → Divi 5 MCP; de AI kan dat niet.

- Elke zware actie verloopt in twee stappen: de AI toont eerst wat er gaat gebeuren en voert het uit na jouw akkoord in de chat. Dat is een rem tegen vergissingen, geen menselijke goedkeuring: een misleide AI-sessie kan zijn eigen actie bevestigen.
- Er geldt een limiet van twintig zware acties per uur, en alles staat in het logboek.
- Wie de groep plugins aanzet, laat de AI in feite elke code draaien die een plugin kan draaien. Alleen plugins van wordpress.org; een zip van een betaalde plugin installeer je zelf.

### Gebruikers en beschermde accounts

- Beschermd zijn: het account waarmee de AI verbonden is, het account met het beheerders-e-mailadres van de site (Instellingen → Algemeen), en de accounts die je aanvinkt onder "Protected accounts" op het instellingenscherm. De AI kan die niet verwijderen, degraderen, bewerken of van een nieuw wachtwoord voorzien, en kan de lijst niet wijzigen.
- Alle andere gebruikers, ook beheerders, kan de AI aanmaken, promoveren, degraderen en verwijderen.
- Wachtwoorden: standaard krijgt een nieuwe gebruiker de e-mail van WordPress. Op uitdrukkelijk verzoek stelt de AI een opgegeven of gegenereerd wachtwoord in (`set_user_password`); een gegenereerd wachtwoord wordt één keer getoond en gaat dus door de chat. Laat de gebruiker het bij de eerste keer inloggen wijzigen.
- Bij een wachtwoordwijziging, een nieuwe beheerder, een promotie of degradatie van een beheerder en een verwijderde gebruiker gaat er een e-mail naar het beheerdersadres van de site.

### Hardening

`audit_hardening` geeft een lijst van wat goed staat en wat niet. `apply_hardening` past de punten toe die jij kiest (eerst als proef), `restore_hardening` zet ze terug. De AI kan onder meer: reacties sluiten of helemaal uitzetten, pingbacks uit, registratie uit, XML-RPC uit (breekt de WordPress-app en Jetpack), de gebruikerslijst afschermen voor bezoekers, het versienummer verbergen en de bestandseditor uitzetten. Voor wat alleen in `wp-config.php` of bij de host kan, geeft de controle een instructie.

### De plugin bijwerken via de AI

Zeg tegen de AI: "werk de Divi 5 MCP bij met deze zip" en geef het pad naar `divi5-mcp.zip`.

1. De AI vraagt een uploadlink aan (`get_upload_link` met `purpose: plugin_update`) en uploadt de zip.
2. `update_self` toont de huidige en de nieuwe versie en wat er in de zip zit; na jouw akkoord wordt de plugin vervangen.
3. De nieuwe versie moet bewijzen dat de site antwoordt en dat alle tools laden; anders komt de oude versie vanzelf terug. `rollback_self` gaat één versie terug.
4. Verbind daarna opnieuw (`/mcp`), want de lijst met tools is veranderd.

De zip mag alleen de map `divi5-mcp/` bevatten en is hooguit 20 MB. De groep `self_update` staat aan en is uit te zetten op het instellingenscherm. Let op: hiermee kan wie het applicatiewachtwoord van de AI heeft, de code van deze plugin vervangen. Behandel dat wachtwoord als een beheerderswachtwoord en bewaar altijd de vorige zip.

### Child theme bewerken (groep theme_files)

Staat standaard uit; aanzetten in wp-admin → Instellingen → Divi 5 MCP met "I understand the risk". De AI kan dan `functions.php` en `style.css` van het actieve child theme wijzigen, nooit het parent theme. Elke wijziging toont eerst een diff en vraagt jouw akkoord. Na het schrijven van `functions.php` laadt de plugin de voorpagina, `wp-login.php` en de eigen gezondheidsroute; geeft dat een fout, dan komt het vorige bestand automatisch terug. Vorige versies staan buiten de themamap (`wp-content/divi5-mcp-rollback/theme-files`, als `.php`-bestanden die direct stoppen, dus ook onder nginx niet leesbaar) en worden bij het verwijderen van de plugin opgeruimd. Een vorige versie terugzetten (`restore_child_theme_file`) toont ook eerst de diff en vraagt jouw akkoord. Met `DISALLOW_FILE_EDIT` of `DISALLOW_FILE_MODS` in `wp-config.php`, of met de hardening-instelling "file editor uit", weigeren de tools.

### PageSpeed-sleutel

Een Google API-sleutel voor PageSpeed Insights vul je in op wp-admin → Instellingen → Divi 5 MCP. De sleutel wordt nooit getoond, niet aan de AI en niet op dat scherm.

### Snelheid instellen met SiteGround Speed Optimizer

Vraag de AI in deze volgorde: eerst meten (`measure_performance`), dan het profiel "safe" als proef en toepassen, dan de site uitgelogd bekijken op desktop en telefoon (menu, sliders, accordeons, formulieren), opnieuw meten, en daarna de instellingen van "balanced" één voor één. Zet "Combine CSS" en "Combine JavaScript" niet aan op een Divi-site. Terugzetten: `restore_speed_settings`. Let op: als GZIP of browsercaching wordt aangezet, verwijdert de SiteGround-plugin andere blokken van dezelfde soort uit `.htaccess`; terugzetten brengt die niet terug.

Inlogbeveiliging van SiteGround Security (tweestapsverificatie, eigen inlogadres, toegang per IP, iedereen uitloggen) stelt de AI niet in; dat doe je zelf in wp-admin.

## 9. Wijzigingen per versie

Wat er in elke versie is veranderd, vanaf 0.1.0, staat in [CHANGELOG.md](CHANGELOG.md). Dezelfde tekst zit in de plugin zelf als `divi5-mcp/readme.md`; de notitie van de nieuwste versie zie je in WordPress bij de update. Een test bewaakt dat beide gelijk blijven.

## 10. Voor ontwikkelaars

Alles draait in Docker; PHP of Composer op je eigen machine is niet nodig.

```powershell
.\scripts\lint.ps1           # alle PHP-bestanden tegen PHP 7.4
.\scripts\test.ps1           # unit-tests
.\tests\integration\run.ps1  # WordPress met nagebootste Divi en de echte All in One SEO, TranslatePress en SiteGround-plugins (ongeveer 5 minuten)
.\scripts\build.ps1          # lint en unit-tests, daarna build/divi5-mcp.zip en build/divi5-mcp.json
.\scripts\update-test.ps1    # WordPress installeert de zip en werkt bij vanaf een lokale updateserver
```

De integratietest kent `-Filter tekst` (alleen scenario's met die tekst in de naam), `-Keep` (de stack blijft staan op http://localhost:8089) en `-WithoutAioseo` / `-WithoutTranslatePress`. Een scenario met `known_failure` telt niet als fout. Onder Git Bash, Linux en macOS: `./tests/integration/run.sh`.

### Een nieuwe versie uitbrengen

1. Verhoog het versienummer in `divi5-mcp/divi5-mcp.php` (de kop en `DIVI5_MCP_VERSION`) en in `divi5-mcp/readme.md` (`Stable tag` en een nieuw blok `### x.y.z` onder Changelog; die tekst zien gebruikers bij de update). Zet dezelfde tekst bovenaan in `CHANGELOG.md` als `## x.y.z - JJJJ-MM-DD`; een test faalt als de twee verschillen.
2. Commit je werk.
3. `.\scripts\release.ps1` bouwt, pusht, zet een tag en maakt een GitHub-release met `divi5-mcp.zip` en `divi5-mcp.json`. Sites lezen `releases/latest/download/divi5-mcp.json` en bieden de update dan aan.
