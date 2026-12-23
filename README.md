# Nikba · Laravel 999.md

[Română](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.md) · [Русский](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.ru.md) · [English](https://github.com/Nikba-Creative-Studio/laravel-999/blob/main/README.en.md)

Pachet Composer pentru publicarea anunțurilor dintr-o aplicație Laravel prin [Partners API](https://partners-api.999.md/api/documentation). Include client HTTP, mapare din Eloquent sau array, validare după catalog și sincronizare cu o evidență locală. Interfața de administrare și autorizarea operatorilor rămân în aplicația clientului.

Compatibil cu Laravel 12 și 13. Versiunea minimă este Laravel 12 cu PHP 8.2. Laravel 13 necesită PHP 8.3 sau mai nou. Ambele versiuni au fost testate cu PHP 8.5 și SQLite.

## Instalare prin Composer

```bash
composer require nikba/laravel-999:^1.3.0
php artisan vendor:publish --tag=nine-config
php artisan vendor:publish --tag=nine-migrations
php artisan migrate
```

Providerul se înregistrează automat. Migrările sunt necesare pentru publicare cu evidență locală, import, sincronizare și istoric.

Pentru instalare direct din GitHub, înainte de `composer require`, rulează

```bash
composer config repositories.nine vcs https://github.com/Nikba-Creative-Studio/laravel-999.git
```

## Actualizare la 1.3.0

Oprește temporar sincronizările. Rulează comenzile de instalare de mai sus, inclusiv publicarea migrărilor fără `--force`. Verifică migrările în așteptare înainte de `php artisan migrate`. Migrarea 000003 păstrează asocierile, adaugă două coloane și creează `nine_inventory` și `nine_history`. La prima sincronizare a unei asocieri vechi, modulul trimite din nou datele, deoarece încă nu are amprenta ultimei versiuni. Reîncarcă configurația și repornește workerii după migrare. Dacă vii de la o versiune anterioară 1.1.1, verifică și duplicatele înainte de migrare.

### Import și asociere

```bash
php artisan nine:import --page=1 --size=30
php artisan nine:import --all --state=public --state=hidden
```

Importul citește paginile prin GET și inserează sau actualizează un rezumat per cont și ID cu titlu, preț, stare, catalog și expirare. Inventarul este o fotografie la momentul importului. Nu șterge înregistrări lipsă, nu creează produse și nu asociază automat după titlu. La 429 reia importul de la pagina indicată, cu aceleași filtre. Înlocuiește ID-urile din exemple cu cele verificate în cont.

```bash
php artisan nine:import --source=product:42 --id=123456789
```

Ultima comandă verifică anunțul prin GET și îl leagă local de `product:42`. Nu publică. Repetarea aceleiași asocieri este permisă. Conflictele și rezervările în așteptare trebuie verificate separat. Pentru un POST incert folosește `reconcile()`. În PHP ai `Importer::page()`, `link()` și `inventory()` pe instanța din container.

### Sincronizare automată

Adaptează [exemplul de adaptor](examples/ProductAdapter.php) în `app/Nine/ProductAdapter.php`. Folosește atributele și permisiunile site-ului. Exemplul presupune un ID numeric, opțiuni 999.md ca șiruri, preț întreg în MDL și o listă de imagini deja încărcate. Pentru mai mulți clienți include identificatorul clientului în sursă și izolează contul, cheia și workerii. Configurează în `.env` clasa care implementează `SyncAdapter` sau înregistreaz-o în container.

```dotenv
NINE_ADAPTER=App\Nine\ProductAdapter
NINE_AUTO_SYNC=false
NINE_QUEUE=nine
```

`sources()` furnizează chei stabile. `resolve()` recitește produsul la execuție și întoarce `Advert` pentru sincronizare, `SyncAction::Skip` pentru a nu interveni sau `SyncAction::Hide` pentru stoc epuizat. Nu publica și nu încărca imagini în adaptor. Modulul ascunde doar anunțuri publice și restabilește vizibilitatea numai dacă el a confirmat ascunderea. Omiterea unui câmp îl păstrează pe 999.md.

Pentru actualizare la salvare, adaugă în model metodele din exemplu și setează `NINE_AUTO_SYNC=true` după verificarea asocierilor. Jobul pornește după confirmarea tranzacției. Ștergerile și actualizările SQL în masă nu declanșează evenimentul `saved`. Pentru verificări periodice poți înregistra separat exemplul din `routes/console.php` și activa schedulerul Laravel.

```php
// App\Models\Product
class Product extends \Illuminate\Database\Eloquent\Model
{
    use \Nikba\Nine\SyncsWithNine;

    public function nineSource(): string
    {
        return 'product:'.$this->getKey();
    }
}
```

```php
// routes/console.php
\Illuminate\Support\Facades\Schedule::command('nine:sync --all --queue')
    ->hourly()->withoutOverlapping();
```

### Loturi și istoric

```bash
php artisan nine:sync product:42 product:57
php artisan nine:sync --all --queue
php artisan queue:work --queue=nine
php artisan nine:history --source=product:42
php artisan nine:history --batch=YOUR_BATCH_UUID --limit=50
```

Fără `--create`, sursele neasociate sunt ignorate, chiar dacă operațiunile taxabile sunt permise. Crearea prin `nine:sync` necesită atât `--create`, cât și `NINE_ALLOW_PAID=true`. Verifică înainte anunțurile existente. `Publisher::sync()` păstrează comportamentul explicit de creare sau actualizare. Managerul compară datele cu ultima trimitere reușită, fără să detecteze editările manuale de pe platformă. Folosește `--force` pentru a retrimite datele.

Folosește o conexiune de coadă asincronă și un cache partajat cu blocări atomice. Driverul `sync` execută imediat. Fiecare sursă primește un job separat. `dispatched` numără joburile expediate, nu actualizările confirmate. La 429, joburile fără creare pot fi amânate până la 10 încercări. Joburile cu creare au o singură încercare. Pentru import și loturi, modulul poate aștepta o dată până la 30 de secunde înaintea unei cereri limitate local. Dimensionează timpul de execuție al workerului și `retry_after` în consecință.

```php
$manager = app(\Nikba\Nine\SyncManager::class);
$batch = $manager->bulk(['product:42', 'product:57'], queue: true);
$history = app(\Nikba\Nine\History::class)->entries(batch: $batch['batch'])->limit(50)->get();
$inventory = app(\Nikba\Nine\Importer::class)->inventory()->paginate(30);
```

Istoricul include operațiunile de import, asociere, sincronizare și reconciliere, cu starea, sursa, ID-ul, lotul și codul de eroare când există. Apelurile directe pe `Client` nu sunt jurnalizate. Nu folosi date personale în cheile sursă. Stabilește perioada de păstrare în aplicație. La creare, starea `uncertain` impune verificarea contului înainte de orice reîncercare.

## Actualizare la 1.1.1

Dacă folosești `Publisher`, oprește temporar sincronizările și rulează din nou comenzile de instalare de mai sus. Publicarea migrărilor adaugă un index unic pe `(account, advert_id)` după `php artisan migrate`. Poți avea mai multe rezervări cu ID nul. Verifică eventualele conflicte înainte de migrare.

```sql
SELECT account, advert_id, COUNT(*) AS links
FROM nine_publications
WHERE advert_id IS NOT NULL
GROUP BY account, advert_id
HAVING COUNT(*) > 1
```

Dacă apar rezultate, migrarea se oprește fără să șteargă date. Verifică manual produsul asociat fiecărui anunț, rezolvă conflictele și reia migrarea. Nu șterge automat legături. Pentru o sursă fără legătură, `sync()` poate crea un anunț taxabil chiar dacă produsul a fost publicat manual. `reconcile()` acceptă doar rezervări în așteptare și refuză anunțurile deja asociate în același cont.

După upgrade, compară skillul instalat cu cel din pachet și actualizează copia locală. Adaugă `--force` la comanda de instalare a skillului numai dacă poți suprascrie varianta existentă.

## Editare și validare

La creare, citește `features_groups[].features[]`. La editare, folosește `featuresGroups[].feature[]`. Pachetul acceptă ID-uri de câmp întregi sau șiruri numerice și le trimite ca șiruri. Trimite doar câmpurile modificate. Exemplul de mai jos pregătește traducerile fără să publice.

```php
$changes = \Nikba\Nine\Advert::normalize([
    ['id' => 1336, 'value' => 'Велосипед'],
    ['id' => 1337, 'value' => 'Bicicletă'],
], patch: true);
```

Poți folosi direct 12 pentru titlu și 13 pentru descriere cu valori `ro` și `ru`. Pachetul convertește 1336/1337 în titlu RU/RO și 1338/1339 în descriere RU/RO. Nu combina cele două forme pentru același câmp.

- Folosește URL-uri video HTTP(S), telefoane cu 7–15 cifre și prefix `+` opțional, latitudine între −90 și 90 și longitudine între −180 și 180. Verifică separat numerele în cont.
- O listă goală validă primită cu `--fresh` înlocuiește lista precedentă. Datele fără structura minimă așteptată declanșează `ApiException` cu motivul `invalid_response`, inclusiv la HTTP 200. Aceste răspunsuri nu intră în cache.

## Integrare cu agenți AI

Din rădăcina aplicației Laravel, rulează comanda pentru agentul ales. Skillul este opțional și nu necesită o cheie API pentru instalare.

| Agent | Artisan | Skill |
| --- | --- | --- |
| [Codex](https://developers.openai.com/codex/skills/) | `php artisan vendor:publish --tag=nine-skill-codex` | `$laravel-999` |
| [Claude Code](https://code.claude.com/docs/en/skills) | `php artisan vendor:publish --tag=nine-skill-claude` | `/laravel-999` |

> Integrează modelul Product cu 999.md, pregătește maparea și testează previzualizarea cu răspunsuri simulate, fără publicare.

Pentru alți agenți compatibili, copiază directorul `vendor/nikba/laravel-999/skills/laravel-999` în directorul lor de skilluri. Pentru un asistent fără suport nativ, atașează `SKILL.md` ca instrucțiuni. După upgrade, verifică diferențele înainte de a înlocui o copie personalizată.

## Configurare

În fișierul `.env` al serverului setează

```dotenv
NINE_API_KEY=
NINE_ACCOUNT=client-01
NINE_LANG=ro
NINE_ALLOW_PAID=false
NINE_CATALOG_TTL=3600
NINE_RATE_LIMIT=5
NINE_RATE_WINDOW=10
```

Completează cheia cu cea a clientului. Păstrează același identificator local de cont când rotești cheia. Folosește un identificator diferit când schimbi contul 999.md. Opțiunile de limbă sunt `ro` și `ru`. Reîncarcă configurația și workerii după modificări. Nu trimite cheia în browser sau în loguri.

## Cache și limitarea cererilor

Pentru autentificare este suficientă cheia API. `NINE_ACCOUNT` identifică local contul și trebuie să fie stabil pentru toți workerii. Modulul folosește implicit cache-ul aplicației. Pentru mai multe instanțe, setează `NINE_CACHE_STORE` la un store comun cu blocări atomice, de exemplu `redis`, cu același prefix. Driverul `array` păstrează datele doar în procesul curent.

- `NINE_CATALOG_TTL=3600` păstrează o oră categoriile, subcategoriile, tipurile de ofertă, schemele și opțiunile dependente. Contul, cheia, limba și parametrii separă intrările. Valoarea `0` dezactivează cache-ul catalogului. Soldul, telefoanele, anunțurile și erorile se citesc mereu de la API.
- `NINE_RATE_LIMIT=5` și `NINE_RATE_WINDOW=10` permit local până la 5 cereri într-o fereastră mobilă de 10 secunde pe cont. Am ales această valoare după un răspuns 429. Cota reală poate diferi. Citirile din cache nu consumă cereri. Limita include scrierile și imaginile. Valoarea `NINE_RATE_LIMIT=0` dezactivează doar limita locală.
- La depășire, `ApiException` are `status=429` și `retryAfter` în secunde. Motivul `local_rate_limit` indică o cerere blocată local. După un 429 de la API, modulul suspendă cererile conform `Retry-After` sau pentru durata ferestrei dacă antetul lipsește. În acest interval motivul este `cooldown`. Reprogramează citirile după pauză. Modulul nu repetă automat cererile.
- Pentru actualizare imediată folosește `php artisan nine:catalog 2 19 776 --fresh` sau `$api->freshCatalog()->features(2, 19, 776)`. Acestea actualizează intrarea la succes. La upgrade, Laravel completează setările lipsă din configurația pachetului. Rulează `php artisan config:cache` și repornește workerii dacă folosești configurația în cache.

În schema verificată pentru `2 / 19 / 776`, câmpurile obligatorii sunt regiunea (7), prețul (2), tipul (686), titlul (12) și imaginile (14). Pentru servicii, `270 / 1401` a returnat `18979` pentru „Ofer servicii” și `18976` pentru „Caut servicii”. La 404, reîncarcă tipurile de ofertă cu `php artisan nine:catalog 270 1401 --fresh` și verifică ID-urile.

## Alegerea câmpurilor

Explorează catalogul cu cereri GET. Înlocuiește ID-urile de exemplu cu cele ale clientului.

```bash
php artisan nine:catalog
php artisan nine:catalog 2
php artisan nine:catalog 2 19
php artisan nine:catalog 2 19 776
```

Comenzile afișează pe rând categoriile, subcategoriile, tipurile de ofertă și schema câmpurilor. În PHP folosește `categories()`, `subcategories(2)`, `offerTypes(2, 19)` și `features(2, 19, 776)` pe `Client`. Pentru o selecție dependentă, `dependentOptions($subcategoryId, $parentFeatureId, $optionId)` primește subcategoria, ID-ul câmpului părinte și opțiunea selectată.

## Maparea unui produs

Exemplul presupune că aplicația păstrează prețul în euro întregi, ID-urile opțiunilor 999.md ca șiruri și ID-urile imaginilor într-un array. Adaptează maparea la schema obținută mai sus și la atributele produsului. Definește regulile pe server. Folosește doar câmpuri autorizate pentru publicare.

```php
use Nikba\Nine\Client;
use Nikba\Nine\FeatureMap;
use Nikba\Nine\Publisher;

$api = app(Client::class);
$map = new FeatureMap(2, 19, 776, [
    2  => ['from' => 'price_eur', 'unit' => 'eur'],
    7  => 'marketplace.region_id',
    686 => 'marketplace.type_id',
    12 => fn ($p) => ['ro' => $p->title_ro, 'ru' => $p->title_ru],
    13 => 'description',
    14 => 'nine_image_ids',
    16 => fn ($p) => [$p->seller->verified_phone],
]);

$draft = $map->map($product);
$payload = $api->preview($draft);
```

`preview()` citește schema și opțiunile dependente, verifică structura, câmpurile obligatorii, tipurile uzuale și unitățile. Returnează datele pregătite pentru publicare. Nu creează un anunț. Regulile speciale, moderarea, soldul și validarea finală aparțin platformei. Pentru a construi manual datele poți folosi `new Advert(2, 19, 776, $features)` din namespace-ul `Nikba\Nine`, unde fiecare element are forma `['id' => '2', 'value' => 100, 'unit' => 'eur']`.

### Imagini și contacte

Încarcă imaginile noi o singură dată. Salvează ID-ul complet, inclusiv metadatele, în ordinea dorită. Limita documentată este de 1.200 de încărcări pe zi pentru fiecare cont.

```php
$stream = \Illuminate\Support\Facades\Storage::disk('public')->readStream($photo->path);
if (!is_resource($stream)) {
    throw new RuntimeException('Imagine indisponibilă');
}
try {
    $imageId = $api->upload($stream, basename($photo->path));
} finally {
    if (is_resource($stream)) {
        fclose($stream);
    }
}
```

Folosește `$api->phoneNumbers()` pentru numerele verificate. Lista goală la câmpul 16 ascunde telefonul. Verifică soldul în MDL cu `$api->cash()`.

## Publicare și actualizare

**Crearea și republicarea sunt taxate de 999.md.** Activează `NINE_ALLOW_PAID=true` numai după verificarea mapării și aprobarea costurilor. Apelează sincronizarea dintr-o acțiune autorizată, după confirmarea tranzacției locale.

```php
$source = 'product:'.$product->getKey();
$id = app(Publisher::class)->sync($source, $draft);
```

Prima sincronizare creează anunțul și reține ID-ul în `nine_publications`. Următoarele apeluri cu același cont și aceeași sursă trimit PATCH. Câmpurile omise rămân neschimbate. Categoria și tipul ofertei rămân fixe. Păstrează cheia sursei stabilă și unică, inclusiv pentru tenant dacă este cazul. Workerii trebuie să folosească aceeași bază de date. La două creări simultane, cheia unică poate produce o excepție SQL pentru al doilea worker.

```php
$api->update($id, [['id' => '2', 'value' => 125, 'unit' => 'eur']]);
$api->visibility($id, false); // ascunde
$api->visibility($id, true);  // afișează
$details = $api->advert($id);
$fields = $api->advertFeatures($id);
$page = $api->adverts(1, 30, ['public', 'hidden']);
```

`update()` face verificări de structură pentru modificări parțiale. Doar câmpul 1640 acceptă null la actualizare pentru eliminarea prețului vechi. `$api->republish($id)` este o acțiune separată, taxabilă. Apelul direct `$api->create($draft)` ocolește evidența locală și poate crea duplicate. Dezactivarea operațiunilor taxabile permite în continuare modificări, încărcări și schimbarea vizibilității.

### Promovarea anunțurilor

Citește setările și prețurile înainte de activare. Fiecare metodă din exemplu face o cerere separată. Metodele comentate modifică date sau pot genera costuri. Folosește doar acțiunea aprobată de operator.

```php
$api = app(\Nikba\Nine\Client::class);
$schedule = $api->autorepublisher($id);
$labels = $api->label($id);
$booster = $api->boosterSettings($id);

$week = ['monday' => ['enabled' => true, 'times' => ['09:00', '15:30']]];
// $api->setAutorepublisher($id, true, $week);
// $api->setAutorepublisher($id, false);
// $api->applyLabel($id, $labelId, 3);
// $api->removeLabel($id);
// $api->setBoosterSettings($id, clickPrice: 150, dailyLimit: 2000, period: 7);
// $api->pauseBooster($id);
// $api->startPackage($id, 'lite', autoRenew: false);
```

- `setAutorepublisher` acceptă zilele săptămânii în engleză cu litere mici, de la `monday` până la `sunday`. Activează cel puțin o zi cu o oră în format HH:MM sau HH:MM:SS. Verifică fusul orar al contului. Fiecare republicare programată se taxează.
- Alege ID-ul etichetei din `available_options.label`. Durata poate fi 1, 3 sau 7 zile, implicit 3. Un anunț are cel mult o etichetă activă.
- Booster necesită un anunț public fără pachet activ. Sumele sunt numere întregi în **bani**. 100 de bani înseamnă 1 MDL. Costul pe clic este 100–700, iar limita zilnică trebuie să fie cel puțin 1000 și să acopere un clic. Perioade acceptate în zile — 1, 3, 7, 14, 21, 30, 45, 60, 999. Retrimiterea setărilor după pauză reactivează promovarea. La HTTP 500, verifică starea în cont înainte de orice modificare.
- Pachetele sunt `lite`, `plus` și `turbo`. Reînnoirea automată este oprită implicit. Folosește explicit `true` numai pentru reînnoire autorizată.
- `NINE_ALLOW_PAID=true` permite activările taxabile. Cu valoarea `false` poți opri programarea, elimina eticheta și suspenda Booster. Schimbarea setării locale nu oprește serviciile deja active pe 999.md.

### Mesaje și webhook CRM

Metodele CRM folosesc contul business și sunt independente de `NINE_ALLOW_PAID`. Autorizează fiecare acțiune în aplicația ta. Nu înregistra în loguri URL-ul webhook-ului, credențialele sau conversațiile.

```php
$api = app(\Nikba\Nine\Client::class);
$events = ['chat', 'event'];
// $api->createCrmWebhook('generic', $events, $hookUrl, $secret);
// $current = $api->crmWebhook();
// $api->updateCrmWebhook($current['crm_type'], $events, $current['hook_url'], $current['credentials']);
// $api->deleteCrmWebhook();
// $receipt = $api->sendCrmMessage($channelId, $senderUserId, $text);
```

- Există cel mult un webhook pe cont. `crmWebhook()` poate arunca `ApiException` cu status 404 dacă nu există. Pentru creare, folosește HTTPS și unul dintre tipurile `generic`, `bitrix24`, `pipedrive`, `amocrm`, `zoho`. Selectează cel puțin unul dintre evenimentele `chat` și `event`.
- `updateCrmWebhook()` înlocuiește configurația completă. Trimite exact valoarea mascată din GET pentru a păstra secretul, un secret nou pentru înlocuire sau `''` pentru eliminare. Ștergerea reușită întoarce HTTP 204 și metoda nu returnează date.
- Aplicația ta implementează endpointul care primește POST cu `event_type`, `user_id`, `timestamp` și `data`. Pentru chat, folosește `data.channel_id` și ID-ul expeditorului autorizat din contul CRM. Pentru evenimentele de cont, `data.ad_id` poate lipsi.
- `sendCrmMessage()` returnează `msg_id` și `sent_at`. Nu retrimite automat mesajele. La 403 verifică permisiunile, la 409 verifică duplicatul, iar la 429 respectă `retryAfter`.

## Erori și recuperare

- `InvalidArgumentException` indică date locale nevalide. `Nikba\Nine\ApiException` expune `status`, `reason`, `errors` și mesajul API. O problemă de transport poate genera `Illuminate\Http\Client\ConnectionException`.
- La un refuz HTTP 4xx, cu excepția 408, sincronizarea eliberează rezervarea. Corectează cauza înainte de următoarea încercare.
- Dacă rezultatul creării este incert, rândul cu `advert_id` nul blochează altă creare. După ce workerul s-a oprit, verifică anunțurile din cont. Dacă identifici anunțul corect, rulează `app(Publisher::class)->reconcile($source, $id)`. Metoda verifică ID-ul și catalogul prin GET. Operatorul verifică identitatea produsului.
- Dacă platforma confirmă că anunțul nu a fost creat, elimină doar rezervarea nulă pentru contul și sursa respective înainte de o nouă încercare. Nu programa reîncercări automate pentru republicare.

## Teste

Rulează `composer install` și `composer test` în directorul pachetului. Testele folosesc Testbench, SQLite și HTTP simulat. [Specificația API utilizată](https://partners-api.999.md/api/scalar/spec).
