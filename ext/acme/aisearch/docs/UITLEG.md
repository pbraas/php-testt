# Hoe werkt de ai-search extensie?

Deze uitleg gaat over de phpBB-extensie `acme/aisearch` en de bijbehorende Java-zoekservice.
Alle paden zijn relatief aan `dev-environment/php-testt/ext/acme/aisearch/`. Een verwijzing als `controller/main_controller.php:38` betekent: bestand, regel 38.

---

## 1. In het kort

De extensie voegt een zoekpagina (`/ai-search`) toe aan het forum. Het zoeken zelf gebeurt **niet in phpBB**, maar in een aparte **Java-service** (map `ai-search/`). De extensie doet drie dingen:

1. **Posts doorgeven**: bij elke nieuwe, bewerkte of verwijderde post wordt een regel in een wachtrij gezet.
2. **De wachtrij leegmaken**: een cron-taak stuurt die posts naar de Java-service, die ze in een index bewaart.
3. **Zoeken**: de zoekpagina stuurt de zoekterm (plus de forums die de gebruiker mag lezen) naar de Java-service en toont de resultaten.

```
                    SCHRIJFPAD (indexeren)
┌───────────┐  event   ┌──────────────────┐  cron   ┌──────────────┐  HTTPS+HMAC  ┌────────────────┐
│ phpBB:    │ ───────► │ tabel            │ ──────► │ queue_worker │ ───────────► │  Java-service  │
│ post      │          │ aisearch_queue   │         │ + index_     │ /v1/index/*  │  (in-memory    │
│ plaatsen  │          │ (status NEW)     │         │   client     │              │   index)       │
└───────────┘          └──────────────────┘         └──────────────┘              │                │
                                                                                  │                │
                    LEESPAD (zoeken)                                              │                │
┌───────────┐  ?q=...  ┌──────────────────┐         ┌──────────────┐  HTTPS+HMAC  │                │
│ gebruiker │ ───────► │ main_controller  │ ──────► │ search_client│ ───────────► │ /v1/search     │
│           │ ◄─────── │ + template       │ ◄────── │              │ ◄─────────── │                │
└───────────┘ resultaat└──────────────────┘         └──────────────┘   resultaten └────────────────┘
```

Waarom een wachtrij? Het plaatsen van een post blijft hierdoor snel en werkt ook als de Java-service even niet bereikbaar is: mislukte items worden later opnieuw geprobeerd.

---

## 2. Bestandsoverzicht

| Pad | Rol |
|---|---|
| `ext.php` | Lege extensie-klasse (`\phpbb\extension\base`), nodig voor phpBB. |
| `composer.json` | Metadata van de extensie (naam, phpBB ≥ 3.3.11). |
| `config/services.yml` | Registreert alle klassen in de phpBB-service-container (dependency injection). |
| `config/routing.yml` | Route `/ai-search` → `main_controller::handle`. |
| `migrations/v_0_1_0.php` … `v_0_3_0.php` | Maken de wachtrij-tabel, de instellingen en de ACP-module aan. |
| `event/main_listener.php` | Luistert naar phpBB-events (post geplaatst/verwijderd, menulink). |
| `cron/task/queue_worker.php` | Cron-taak die de wachtrij verwerkt. |
| `service/index_client.php` | Stuurt documenten naar de Java-service (indexeren). |
| `service/search_client.php` | Stuurt zoekvragen naar de Java-service + health check. |
| `controller/main_controller.php` | De zoekpagina voor gebruikers. |
| `controller/acp_controller.php` | Het beheerscherm (ACP). |
| `acp/main_info.php`, `acp/main_module.php` | Haakt het beheerscherm in het ACP-menu. |
| `styles/all/template/aisearch_results.html` | Template van de zoekpagina. |
| `styles/all/template/event/overall_header_navigation_prepend.html` | Menulink "AI Search" in de header. |
| `adm/style/acp_aisearch_body.html` | Template van het beheerscherm. |
| `language/en/*.php` | Teksten. |
| `ai-search/` | De Java-service (Maven-project, JAX-RS). Zie hoofdstuk 7. |

---

## 3. Installatie en instellingen (migraties)

Bij het inschakelen van de extensie voert phpBB de migraties uit, in volgorde:

- **`migrations/v_0_1_0.php`**
  - maakt de tabel `<prefix>aisearch_queue` (kolommen `id`, `event_type`, `payload_json`, `event_status`, `retry_count`, `created_at`; index op `event_status`) — `v_0_1_0.php:18-38`;
  - voegt de basisinstellingen toe (`acme_aisearch_enabled`, `_base_url`, `_client_id`, `_shared_secret`, `_timeout_ms`, `_top_k`) — `v_0_1_0.php:47-55`;
  - maakt de ACP-module aan onder "Extensions" — `v_0_1_0.php:56-68`.
- **`migrations/v_0_1_1.php`**: `acme_aisearch_cron_last_run` en `acme_aisearch_batch_size` (25).
- **`migrations/v_0_2_0.php`**: `search_mode` (`lexical`/`hybrid`), `semantic_enabled`, `hybrid_alpha` (0.35), `semantic_top_k` (50).
- **`migrations/v_0_3_0.php`**: `semantic_strategy` (`proxy`/`embedding`), `embedding_query_enabled`, `embedding_index_enabled`.

`effectively_installed()` in elke migratie voorkomt dat dezelfde stap twee keer draait.

### Dependency injection

`config/services.yml` koppelt alles aan elkaar. Bijvoorbeeld de cron-taak (`services.yml:38-50`) krijgt `config`, de database (`dbal.conn`), de `index_client` en de tabelnamen mee; de tag `cron.task` laat phpBB hem automatisch oppakken. De listener (`services.yml:51-60`) heeft de tag `event.listener`.

---

## 4. Het schrijfpad: van post naar index

### 4.1 Events opvangen — `event/main_listener.php`

`getSubscribedEvents()` (`main_listener.php:28-36`) meldt vier events aan:

| phpBB-event | Methode | Doel |
|---|---|---|
| `core.user_setup` | `load_language_on_setup` | taalbestand van de extensie laden |
| `core.page_header_after` | `add_header_link` | `U_AISEARCH` voor de menulink vullen |
| `core.submit_post_end` | `queue_post_upsert` | post is geplaatst of bewerkt |
| `core.delete_posts_in_transaction` | `queue_post_delete` | post(s) verwijderd |

`queue_post_upsert` (`main_listener.php:52-62`) bewaart alleen de **ID's** (`post_id`, `topic_id`, `forum_id`, `user_id`), niet de tekst. `queue_post_delete` (`:63-67`) bewaart de lijst `post_ids`.

`enqueue_event` (`:68-79`) schrijft een rij in `aisearch_queue` met `event_status = 'NEW'` en `retry_count = 0`.

> De tekst van de post wordt dus pas opgehaald op het moment van verwerken. Zo wordt altijd de actuele tekst geïndexeerd.

### 4.2 De wachtrij leegmaken — `cron/task/queue_worker.php`

De klasse draait als phpBB-cron-taak. Constanten (`queue_worker.php:23-29`): maximaal **1 run per 60 seconden**, **3 pogingen** per item, opruimen na **7 dagen**.

| Methode | Wat het doet |
|---|---|
| `is_runnable()` (`:74`) | Draait alleen als de extensie aanstaat en er een service-URL is ingesteld. |
| `should_run()` (`:83`) | Draait als de laatste run langer dan 60 s geleden is (`acme_aisearch_cron_last_run`). |
| `run()` (`:91`) | Verwerkt één batch (`acme_aisearch_batch_size`, standaard 25) en onthoudt het tijdstip. |
| `flush()` (`:107`) | Verwerkt in een lus tot de wachtrij leeg is of de tijd (600 s) op is. Wordt gebruikt door de ACP-knop "Process queue now". |
| `do_process()` (`:136`) | De kern, zie hieronder. |

**Stappen in `do_process()`:**

1. Haal tot `batch_size` rijen op met status `NEW` of `FAILED` en `retry_count < 3` (`:138-151`).
2. Zet ze op `PROCESSING` (`:158-163`), zodat een tweede cron-run ze niet nog eens pakt.
3. Splits in `UPSERT`- en `DELETE`-rijen (`:165-183`).
4. `process_upserts()` (`:206`): leest alle bijbehorende posts in **één** JOIN-query met `topics` (`:233-238`), bouwt per post een document en stuurt alles in **één** HTTP-aanroep.
5. `process_deletes()` (`:302`): verzamelt de ID's tot `post:<id>` en stuurt één delete-aanroep.
6. `cleanup_old_rows()` (`:375`): verwijdert oude `DONE`-rijen en definitief mislukte rijen.

**Het document dat naar de index gaat** (`queue_worker.php:250-265`):

```php
'documentId'      => 'post:' . $post_id,
'sourceType'      => 'phpbb_post',
'forumId'         => (int) $post['forum_id'],
'title'           => $post['topic_title'],
'content'         => $this->strip_bbcode($post['post_text']),
'url'             => $this->build_post_url(...),   // /viewtopic.php?p=..&t=..#p..
'visibility'      => 'approved',
'permissionScope' => ['forumIds' => [forum_id]],
'updatedAt'       => ...,                          // ISO-8601, UTC
'contentHash'     => md5($content),
```

Let op:
- `strip_bbcode()` (`:401-408`) haalt `[tag]`-opmaak weg, decodeert HTML-entiteiten en comprimeert witruimte.
- `build_post_url()` (`:388-395`) bewaart de URL **zonder host/poort**, zodat links blijven werken als het forum op een ander adres draait.
- Is een post al verwijderd voordat de cron draait, dan wordt de rij als `DONE` gemarkeerd (`:269-275`).

**Foutafhandeling:** lukt de API-aanroep, dan `mark_done()` (`:345`). Mislukt hij (`\RuntimeException`), dan `mark_failed()` (`:360`): status `FAILED` en `retry_count + 1`. Na 3 mislukkingen blijft de rij `FAILED` staan en wordt hij niet meer opgepakt.

### 4.3 Het versturen — `service/index_client.php`

Drie publieke methoden, allemaal via `signed_post()` (`index_client.php:74-126`):

| Methode | Endpoint op de Java-service |
|---|---|
| `upsert(array $documents)` (`:31`) | `POST /v1/index/upsert` |
| `delete_by_ids(array $ids)` (`:46`) | `POST /v1/index/delete` |
| `purge_all()` (`:62`) | `POST /v1/index/purge` |

`signed_post()` controleert eerst of URL, client-id en secret zijn ingesteld, maakt de JSON-body, **ondertekent** die (zie hoofdstuk 6) en doet de aanroep met `file_get_contents` en een stream-context. Bij een niet-2xx-antwoord wordt `LOG_AISEARCH_REMOTE_ERROR` gelogd en een `RuntimeException` gegooid (`:121-125`).

---

## 5. Het leespad: zoeken

### 5.1 Menulink en route

- `config/routing.yml`: `/ai-search` → `acme.aisearch.controller.main:handle`.
- `event/main_listener.php:46-51` zet de URL in `U_AISEARCH`; `styles/all/template/event/overall_header_navigation_prepend.html` toont daarmee de menulink.

### 5.2 De controller — `controller/main_controller.php`

`handle()` (`:38-77`):

1. Leest de zoekterm uit `?q=` (`:41`).
2. Controleert of de extensie aanstaat (`acme_aisearch_enabled`, `:44`). Zo niet: foutmelding `AISEARCH_DISABLED` (`:65-68`).
3. **Rechten bepalen** (`:47-55`): `$this->auth->acl_getf('f_read', true)` geeft de forums waarin de huidige gebruiker mag lezen. Daar wordt een lijst `allowed_forum_ids` van gemaakt.
4. Roept `search_client->search($query, $user_id, $allowed_forum_ids)` aan (`:58`).
5. Geeft resultaten en eventuele fout door aan de template `aisearch_results.html` (`:69-76`).

De template (`styles/all/template/aisearch_results.html`) toont een zoekformulier, een foutblok en per resultaat titel (link), snippet en score.

> Het filteren op forum gebeurt dus **in phpBB** (welke forums mag deze gebruiker lezen) en wordt als filter meegestuurd. De Java-service zelf kent geen gebruikers of rechten.

### 5.3 De zoek-client — `service/search_client.php`

`search()` (`:17-166`):

- Bouwt de basis-payload (`:33-45`): `traceId`, `query`, `topK`, `filters.forumIds`, `filters.visibility = ['approved']`, `userContext`.
- Als semantisch/hybride zoeken aanstaat, worden extra velden toegevoegd (`:60-71`): `mode`, `hybrid.alpha`, `semantic.enabled`, `semantic.topK`. Waarden worden begrensd (alpha 0–1, topK 1–200).
- Ondertekent en verstuurt de aanvraag naar `/v1/search` (`:85-108`).
- **Terugval op "legacy":** geeft de server een 4xx terwijl er extra velden zijn meegestuurd, dan probeert de client het nog eens met alleen de basis-payload (`:111-143`). Zo blijft een oudere service werken.
- Zet het JSON-antwoord om naar rijen `TITLE`, `SNIPPET`, `URL`, `SCORE` (`:155-165`).
- `localize_url()` (`:213-238`) maakt van de opgeslagen relatieve URL een volledige URL met `generate_board_url()`.

`health_check()` (`:168-207`) doet een (niet-ondertekende) `GET /v1/health` en geeft status en versie terug; wordt gebruikt in het ACP.

---

## 6. Beveiliging: HMAC-handtekening

Elke POST naar de Java-service is ondertekend met een gedeeld geheim (`acme_aisearch_shared_secret`). Zo kan niet iedereen de index vullen of doorzoeken.

**Aan de PHP-kant** (`search_client.php:85-90`, `index_client.php:93-97`):

```php
$timestamp = (string) time();
$nonce     = bin2hex(random_bytes(16));
$body_hash = hash('sha256', $body);
$canonical = implode("\n", ['POST', $path, $timestamp, $nonce, $body_hash]);
$signature = hash_hmac('sha256', $canonical, $secret);
```

Deze waarden gaan mee als headers: `X-Client-Id`, `X-Timestamp`, `X-Nonce`, `X-Body-Sha256`, `X-Signature`.

**Aan de Java-kant** — `ai-search/src/main/java/acme/aisearch/service/security/HmacAuthFilter.java`, een JAX-RS-filter (`@Provider`, prioriteit `AUTHENTICATION`):

1. Slaat controle over voor paden buiten `/v1/`, voor `GET`, en als HMAC uitstaat (`:31-34`).
2. Weigert (401) bij ontbrekende headers (`:42-46`).
3. Controleert dat de timestamp binnen het toegestane tijdverschil valt (`:59-64`).
4. Controleert het client-id (`:66-70`).
5. Leest de body, berekent de SHA-256 en vergelijkt met `X-Body-Sha256` (`:72-80`).
6. Bouwt dezelfde `canonical`-string, berekent de HMAC en vergelijkt (`:82-95`).
7. Alle vergelijkingen via `MessageDigest.isEqual` (constante tijd, `:112-122`), tegen timing-aanvallen.

---

## 7. De Java-service (`ai-search/`)

Een klein JAX-RS-project (Jakarta EE, bedoeld voor bijvoorbeeld GlassFish — zie `WEB-INF/glassfish-web.xml`).

| Klasse | Rol |
|---|---|
| `AiSearchJaxRsApplication` | Zet de applicatie op `/` en registreert resource en filter (`:11-21`). |
| `controller/AiSearchResource` | De endpoints (hieronder). |
| `security/HmacAuthFilter` | Authenticatie, zie hoofdstuk 6. |
| `config/AiSearchProperties` | Instellingen uit omgevingsvariabelen of system properties. |
| `core/IndexStoreService` | De index en het zoekalgoritme. |
| `core/IndexedDocument` | Wat per document bewaard wordt: id, forum, titel, tekst, url. |
| `model/*` | Request- en response-objecten (JSON). |

### 7.1 Endpoints — `AiSearchResource.java`

| Endpoint | Regels | Doet |
|---|---|---|
| `GET /v1/health` | `:32-42` | status, versie, tijd, of HMAC verplicht is |
| `POST /v1/search` | `:44-55` | zoeken; `topK` uit het verzoek of de standaardwaarde |
| `POST /v1/index/upsert` | `:57-64` | documenten toevoegen/overschrijven |
| `POST /v1/index/delete` | `:66-73` | verwijderen op `documentId` |
| `POST /v1/index/purge` | `:75-82` | de hele index leegmaken |

De index is een **`static` instantie** (`:29`), dus gedeeld door alle requests.

### 7.2 Instellingen — `AiSearchProperties.java`

`fromEnvironment()` (`:50-61`) leest: `APP_CLIENT_ID`, `APP_SHARED_SECRET`, `APP_REQUIRE_HMAC`, `APP_ACCEPTED_TIMESTAMP_SKEW_SECONDS`, `APP_DEFAULT_TOP_K`. Client-id en secret moeten overeenkomen met wat in het ACP is ingesteld.

### 7.3 Index en scoring — `IndexStoreService.java`

- **Opslag** (`:20`): `ConcurrentHashMap<String, IndexedDocument>`, sleutel = `documentId` (bv. `post:42`). `upsert()` (`:22-45`) overschrijft een bestaand document met hetzelfde id; dat maakt bewerkte posts eenvoudig.
- **`search()`** (`:70-111`):
  1. Zoekterm opsplitsen in woorden (`tokenize`, `:160-173`): kleine letters, leestekens weg, woorden van 1 teken genegeerd.
  2. Forum-filter toepassen (`:82-84`): documenten uit niet-toegestane forums worden overgeslagen.
  3. **Lexicale score** (`lexicalScore`, `:131-142`): per zoekwoord telt een treffer in de **titel 4×** en in de **tekst 1×**. Score 0 = niet in resultaat.
  4. Bij `mode = hybrid` wordt een tweede score gemengd (`:91-92`):
     `eindscore = (1 − α) · lexicaal + α · semantisch`
  5. Sorteren op score, de eerste `topK` teruggeven, met een **snippet** (`buildSnippet`, `:183-215`): ± 220 tekens rond het eerste zoekwoord.
- **"Semantische" score** (`semanticLikeScore`, `:144-158`): geen echt taalmodel, maar de **overlap van woordverzamelingen** (Jaccard: gedeelde woorden / alle woorden).

---

## 8. Het beheerscherm (ACP)

`acp/main_info.php` en `acp/main_module.php` registreren de pagina; `main_module::main()` roept `acp_controller::display_options()` aan (`acp_controller.php:54`). Template: `adm/style/acp_aisearch_body.html`. Elke actie is beveiligd met een formulier-sleutel (`check_form_key`) en wordt gelogd.

| Knop (POST-veld) | Regel | Wat het doet |
|---|---|---|
| `submit` | `:63` | Slaat alle instellingen op (met validatie van mode, alpha, topK). |
| `health_check` | `:108` | Roept `search_client->health_check()` aan. |
| `test_search` | `:138` | Proefzoekopdracht **zonder forum-filter** (`[]`), dus over de hele index. |
| `purge_index` | `:173` | Leegt de index op de service en zet `DONE`-rijen terug op `NEW`. |
| `queue_reindex` | `:198` | Verwijdert openstaande rijen en zet **alle** zichtbare posts in de wachtrij (`bulk_queue_all_posts`, `:330-372`, in blokken van 500). |
| `flush_queue` | `:218` | Verwerkt de wachtrij direct via `queue_worker->flush()`. |
| `stop_queue` | `:233` | Zet `PROCESSING`-rijen terug op `NEW`. |

Onderaan toont het scherm statistieken: totaal aantal posts en het aantal wachtrij-items per status (`NEW`, `PROCESSING`, `DONE`, `FAILED`).

---

## 9. Voorbeeld: de hele levenscyclus

**Een post plaatsen en terugvinden**

1. Een gebruiker plaatst een post. phpBB vuurt `core.submit_post_end`.
2. `main_listener::queue_post_upsert` zet een rij `UPSERT` / `NEW` in `aisearch_queue`.
3. Binnen een minuut draait `queue_worker::run()`: rij → `PROCESSING` → post en topic uit de database → document bouwen → `index_client::upsert()`.
4. De Java-service controleert de HMAC (`HmacAuthFilter`) en bewaart het document in `IndexStoreService.documents`. De rij wordt `DONE`.
5. Een andere gebruiker zoekt op `/ai-search?q=fietsroute`. `main_controller` bepaalt de leesbare forums en roept `search_client::search()` aan.
6. De service scoort alle documenten uit die forums, geeft de beste `topK` terug; `localize_url()` maakt er echte links van; de template toont ze.

**Eerste keer / index kwijt:** ACP → "Queue reindex" → "Process queue now".

---

## 10. Aandachtspunten (uit de code gehaald)

Dit zijn geen verwijten maar dingen die je moet weten bij beheer of doorontwikkeling.

1. **De index staat alleen in het geheugen** (`IndexStoreService.java:20`). Na een herstart van de Java-service is alles weg. Herstel: ACP → reindex + queue verwerken. De wachtrij zelf kent die situatie niet: `DONE`-rijen worden niet vanzelf opnieuw verstuurd.
2. **"Semantisch" is nu woordoverlap**, geen embeddings. De instellingen `semantic_strategy = embedding`, `embedding_query_enabled` en `embedding_index_enabled` worden wel opgeslagen (`acp_controller.php:99-101`), maar in de verzendcode (`search_client.php`, `index_client.php`) en in de Java-service wordt er niets mee gedaan.
   **Ongebruikte AI-bibliotheek:** `ai-search/pom.xml:27-36` bevat de afhankelijkheden `dev.langchain4j:langchain4j` en `langchain4j-open-ai` (versie 1.23.0, `pom.xml:17`). Geen enkele Java-klasse importeert ze; ze worden alleen mee ingepakt. Er wordt dus nergens een AI-model aangeroepen en er gaat geen tekst naar OpenAI of een andere externe dienst. De naam "AI Search" beschrijft de bedoelde richting (voorbereid op semantisch zoeken met embeddings), niet de huidige werking. Voor echte AI-zoekresultaten moet de Java-service nog: (a) bij `upsert` per post een embedding maken en opslaan, (b) bij `search` ook de zoekvraag embedden en op vectorgelijkenis rangschikken, (c) de instellingen uit de ACP daadwerkelijk lezen. Het payload-formaat (`mode`, `hybrid`, `semantic`) is er al op voorbereid, dus de PHP-kant hoeft daarvoor nauwelijks te veranderen.
3. **Ook hybride zoeken vereist een lexicale treffer**: documenten met lexicale score 0 worden overgeslagen vóór de semantische score wordt berekend (`IndexStoreService.java:86-89`). Hybride zoeken herrangschikt dus alleen; het vindt geen extra documenten.
4. **Alleen het forum-filter wordt toegepast.** `visibility` en `permissionScope` worden wel verstuurd en door de Java-klasse ingelezen (`IndexUpsertRequest.java:38-39`), maar nergens gebruikt bij het zoeken. De worker zet `visibility` altijd op `approved` (`queue_worker.php:260`), ook voor posts die (nog) niet zijn goedgekeurd. De bron-query in `process_upserts` filtert niet op `post_visibility`.
5. **Geen bescherming tegen herhaling (replay).** De `nonce` wordt meegestuurd en meeondertekend, maar de Java-kant onthoudt hem niet; een onderschepte aanvraag werkt dus tot het tijdverschil verloopt.
6. **De health check is niet ondertekend** (`GET` wordt door het filter overgeslagen, `HmacAuthFilter.java:31`).
7. **Taal is vast `en`** in `userContext` (`search_client.php:43`).
8. **Standaard-HMAC-instellingen in de Java-service** staan in `AiSearchProperties`; controleer dat in productie een eigen secret is gezet en `APP_REQUIRE_HMAC` aanstaat.

---

## 11. Waar begin ik bij een probleem?

| Symptoom | Kijk naar |
|---|---|
| Zoekpagina zegt "disabled" | ACP-instelling `acme_aisearch_enabled`. |
| "service is unavailable" | ACP → Health check; `acme_aisearch_base_url`; admin-log `LOG_AISEARCH_REMOTE_ERROR`. |
| HTTP 401 | Client-id en secret in ACP ≠ Java-instellingen, of de klokken van de twee servers lopen te ver uiteen. |
| Nieuwe post niet vindbaar | Staat er een rij in `aisearch_queue`? Is de cron actief? Status `FAILED` na 3 pogingen? |
| Alles weg na herstart service | Reindex en queue verwerken (hoofdstuk 8). |
| Link in resultaat klopt niet | `search_client::localize_url()` en `build_post_url()`. |
