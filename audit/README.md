# Audit de compatibilitate · nikba/laravel-999 v1.1.0

Am comparat commitul `9996533` cu [documentația 999.md](https://partners-api.999.md/api/documentation), [specificația Swagger](https://partners-api.999.md/api/scalar/spec), ghidurile RO, RU, EN și skillul inclus. Am verificat cataloagele și forma datelor de editare prin cinci cereri GET. Toate scrierile din teste au folosit HTTP simulat. Am folosit PHP 8.5, Laravel 12 și 13, Testbench și SQLite în memorie.

## Acoperire în v1.2.0

Toate cele 29 de operațiuni din specificația verificată sunt implementate. Testul de contract verifică rutele, metodele, autentificarea, limba și parametrii cu răspunsuri simulate. În testele GET cu un anunț real, programul și etichetele au fost disponibile. Booster a răspuns cu HTTP 500, iar CRM cu 404 la citirea webhook-ului. Nu am testat activări sau mesaje pe contul real pentru acest release.

## Rezolvare în v1.1.1

Acesta este raportul inițial pentru v1.1.0. În v1.1.1 toate cele șase cazuri de mai jos sunt rezolvate. Testele aferente se află în [RegressionTest](../tests/RegressionTest.php) și [UpgradeTest](../tests/UpgradeTest.php). Verificarea opțională Swagger acoperă cele 15 operațiuni implementate și parametrul de limbă. Pentru actualizare urmează [ghidul de migrare](../README.md). Cele 14 operațiuni suplimentare rămân în afara acestei versiuni.

## Rezultate în v1.1.0

Pe fiecare versiune Laravel au trecut cele 22 de teste existente. Dintre cele 9 teste suplimentare au trecut 3 și au eșuat 6. Cele șase cazuri verifică și protecții recomandate, dincolo de cerințele stricte ale API-ului.

- Cele 15 operațiuni implementate folosesc metoda și ruta corecte, Basic Auth și parametrii obligatorii verificați de test. Testul verifică forma de bază a cererilor simulate, fără a demonstra acceptarea tuturor valorilor la publicare.
- Exemplele valide pentru cele zece tipuri de câmpuri, inclusiv false, zero, contacte ascunse și traduceri în obiect, trec de `preview()` pe o schemă sintetică.
- Citirea în rusă și actualizarea după conversia ID-ului la șir funcționează în testele simulate.

## Ce ar trebui corectat

| Prioritate | Reproducere pe v1.1.0 | Impact și remediu |
| --- | --- | --- |
| Ridicată | [Publisher::reconcile](../src/Publisher.php#L13) leagă o rezervare de un anunț deja alocat altui produs din același cont și catalog. | Ambele produse pot trimite PATCH pentru același anunț. Verifică legăturile existente înainte de migrare și impune unicitatea perechii cont–ID de anunț pentru valorile nenule. Păstrează posibilitatea mai multor rezervări în așteptare. |
| Ridicată | [Client::catalog](../src/Client.php#L79) primește o listă goală validă după refresh. Următoarea citire întoarce din nou lista veche. | O opțiune retrasă poate trece de verificare până la expirarea cache-ului. Salvează și lista goală sau invalidează intrarea precedentă la succes. Distinge răspunsurile fără câmpul așteptat. |
| Medie | [Advert::checkStructure](../src/Advert.php#L22) respinge ID-ul numeric primit de la editor. | Citirea reală folosește `featuresGroups[].feature[].id` cu întregi. La trimitere, construiește un câmp nou cu `'id' => (string) $field['id']`. Adaugă un exemplu sau un adaptor. Cerința de șir la trimitere este corectă. |
| Medie | [Advert::validate](../src/Advert.php#L46) respinge formatul alternativ 1336–1339 documentat de 999.md când schema cere 12. | Folosește 12 și 13 cu valori `['ro' => ..., 'ru' => ...]`. Pentru compatibilitate completă, normalizează întâi formatul alternativ. Acceptarea lui de către server nu a fost testată prin POST. |
| Medie | [Advert::validate](../src/Advert.php#L67) acceptă un text fără URL ca video, un telefon format din litere și un marker cu latitudine 120 și longitudine 250. | Întărește validarea locală a formatului și limitelor geografice. Separă verificările de format de verificarea numărului în cont. |
| Medie | [Client::read](../src/Client.php#L49) acceptă HTTP 200 cu JSON fără câmpul `cash`. | Un consumator poate confunda o eroare de format cu un rezultat valid. Verifică forma minimă pentru fiecare citire și păstrează compatibilitatea cu proprietăți noi. |

### Observații despre documentație

- Toate cele trei ghiduri cer `^1.0`, care permite inclusiv 1.0.x. Pentru funcțiile de cache, limitare, `--fresh` și instalarea skillului, specifică `^1.1`. Exemplul cu `Storage` ar trebui să importe explicit `Illuminate\Support\Facades\Storage` în clase cu namespace.
- Toate cele trei ghiduri ar trebui să precizeze diferența dintre schema de creare `features_groups[].features[]` și cea de editare `featuresGroups[].feature[]`. Skillul menționează doar diferența de la primul nivel.
- `NINE_LANG=ru` ajunge la citiri, însă PATCH, PUT pentru vizibilitate și POST pentru republicare omit parametrul opțional `lang`. Cererile rămân valide, dar 999.md poate aplica limba implicită.
- Pentru prima sincronizare a unor produse deja publicate manual, `sync()` fără o legătură locală inițiază crearea unui anunț nou dacă plata este activată. `reconcile()` cere o rezervare existentă. Documentează acest risc și oferă separat asocierea explicită a anunțurilor existente.

## Verificări cu API-ul real

| Categorie / subcategorie / ofertă | Câmpuri | ID-uri obligatorii |
| --- | ---: | --- |
| 2 / 19 / 776 | 12 | 7, 2, 686, 12, 14 |
| 270 / 1401 / 18979 | 17 | 12, 7, 2, 686, 14 |
| 270 / 1401 / 18976 | 17 | 12, 7, 2, 686 |

Exemplul curent al pachetului folosește o combinație validă. Exemplul din descrierea oficială pentru creare combină 270 / 1401 cu oferta 776, care a răspuns cu 404 la verificarea anterioară. Selectează tipul din catalogul subcategoriei. Imaginile sunt opționale în a treia schemă.

## Acoperirea funcțională în v1.1.0 și v1.1.1

Specificația conține 29 de combinații metodă–rută. Cele 15 implementate acoperă catalogul, contul, imaginile și ciclul principal al anunțului. Restul de 14 sunt extensii ale domeniului inițial.

| Rută | Metode lipsă |
| --- | --- |
| `/adverts/{adId}/autorepublisher` | GET, PUT |
| `/adverts/{adId}/label` | GET, POST, DELETE |
| `/adverts/{adId}/booster/pause` | POST |
| `/adverts/{adId}/booster/settings` | GET, POST |
| `/package/start` | POST |
| `/crm/message/` | POST |
| `/crm/webhook/` | GET, PUT, POST, DELETE |

## Reproducere

Din directorul pachetului, cu dependențele de dezvoltare instalate, rulează comenzile de mai jos. Testele de regresie fac parte din suita standard. Verificarea Swagger rulează separat. Nu necesită cheie API. Comanda curl citește doar specificația publică.

```bash
composer test
spec=$(mktemp)
curl -fsSL https://partners-api.999.md/api/scalar/spec -o "$spec"
NINE_SPEC="$spec" vendor/bin/phpunit audit/ContractAuditTest.php
```

SHA-256 al specificației verificate — `2ee6405cb84665204c72e5ec41c2014ad63ad7f76f044ae1ba8d520acfecbc01`.
