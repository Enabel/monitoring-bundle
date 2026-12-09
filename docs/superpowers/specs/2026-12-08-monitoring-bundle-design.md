# enabel/monitoring-bundle : design

> **v0.5.0:** the log context is no longer dropped from `app` channel issues, and `sentry_messages` uses `fillExtraContext: true`. What follows describes v0.1-v0.2.

Date : 2026-12-08. Statut : à valider.

## Intention

Rustrak (https://monitor.enabel.be, compatible Sentry) remplace GlitchTip pour toutes les applications Symfony
d'Enabel. La recette pour brancher une application existe : [guide `brancher-une-application.md`
d'Enabel/upsun-monitor](https://github.com/Enabel/upsun-monitor/blob/main/docs/brancher-une-application.md), appliquée à
EAgle (PR #36). Elle fait environ 80 lignes de YAML, 2 classes et leurs tests, et la revue d'une seule PR y a trouvé
5 défauts subtils (IP dans trois endroits, contexte de log sur l'issue, flush des logs dans les workers…). La copier
dans 7 applications multiplierait chaque correction par 7.

Le bundle porte cette recette : une application l'installe, pose `SENTRY_DSN`, et reçoit erreurs, traces et logs
dans Rustrak avec les données personnelles retirées. Il ajoute ce que la recette n'a pas : les **tâches planifiées
comme crons Rustrak** (check-ins), pour être prévenu quand un job n'a pas tourné ou a échoué.

Applications visées : EAgle (d'abord), Travel, Impala, EIP (Symfony Scheduler + Messenger), OpenEnabel, OWL,
AuthProxy. PHP ≥ 8.4 (matrice de la CI partagée), Symfony 8.

## Objectifs

1. Reprendre à l'identique le comportement d'EAgle (config `sentry` et `monolog`, `SentryBeforeSend`, flush des logs
   par message), sans aucune config Sentry à écrire dans l'application.
2. Exposer seulement ce qui varie d'une application à l'autre (voir « Configuration »).
3. Pont Scheduler → crons Rustrak, **sur demande** par un stamp `MonitoredCron`.
4. Passer EAgle sur le bundle (suppression de sa config et de ses classes), puis mettre le guide à jour.

## Non-objectifs

- Métriques Rustrak (plus tard).
- Moniteurs de disponibilité et règles d'alerte : configurés dans l'UI Rustrak.
- Migration des autres applications : une PR par application, après EAgle.
- Tâches périodiques (`every 1 hour`) et triggers avec jitter : pas de config de moniteur automatique (voir pont).

## Anti-objectifs

- Envoyer une donnée personnelle que la recette retire aujourd'hui (IP, cookies, corps, query string, contexte de log
  du canal `app`). Un test doit le garantir.
- Signaler une erreur deux fois (listeners du SDK + Monolog).
- Un cron qui alerte sans que personne l'ait demandé.
- Un check-in « ok » envoyé par le worker qui ne fait que transmettre le message, et pas par celui qui l'exécute.
- Bloquer une requête web sur Rustrak (pas de seuil de flush des logs).

## Approches retenues

**Livraison de la config** : bundle qui injecte la config (`prependExtension`) plutôt qu'une recette Flex qui copie du
YAML dans l'application (la copie dériverait, c'est le problème de départ). Un seul bundle, pas un second pour le pont.

**Quelles tâches deviennent des crons** (choix du user) : sur demande, par stamp `MonitoredCron('slug')`, plutôt que
toutes automatiquement (une tâche anodine deviendrait un cron qui alerte).

**Planning du moniteur** (choix du user, option A) : relu côté worker depuis la description du trigger que
`ScheduledStamp` transporte (Symfony 8.2, `SerializedTrigger`). Une expression cron à 5 champs devient
`schedule: {type: crontab}` avec le fuseau PHP du worker (voir « Pont ») ; sinon aucune `monitor_config` n'est envoyée et le moniteur se crée à la main dans
Rustrak (le check-in arrive quand même). Écartées : planning répété dans le stamp (deux copies qui divergent) ;
middleware côté scheduler qui lit le vrai trigger (couvre périodique et fuseau, mais pièce de plus, plus dure à
tester ; à reprendre si une tâche périodique doit être surveillée).

## Ce qui est décidé

### Paquet

- `enabel/monitoring-bundle`, namespace `Enabel\Monitoring`, classe `EnabelMonitoringBundle` (`AbstractBundle`).
- Requis : `sentry/sentry-symfony ^5.17`, `symfony/monolog-bundle ^4.0`, `symfony/config`, `dependency-injection`,
  `http-kernel`.
- Suggérés : `symfony/messenger` (flush par message), `symfony/scheduler` (pont). Les services correspondants ne sont
  enregistrés que si les classes existent.
- `conflict: { symfony/scheduler: <8.2 }`, ajouté avec le pont en v0.2 (la v0.1 ne dépend pas du Scheduler) : le pont repose sur la 8.2 (`SerializedTrigger`, `ScheduledStamp` qui
  traverse les transports, option `stamps` de `#[AsCronTask]`). EAgle, Travel, Impala et EIP sont en 8.2.0 (lockfiles
  vérifiés le 2026-12-08). Le reste reste en `^8.0`. Mon choix.
- L'application garde `SentryBundle` et `MonologBundle` dans `bundles.php` pour **tous** les environnements (une
  config injectée pour un bundle absent fait planter le conteneur). Sans `SENTRY_DSN`, rien n'est envoyé.

### Config injectée (identique à EAgle)

`sentry` :
- `dsn: '%env(SENTRY_DSN)%'` ; `register_error_listener: false`, `register_error_handler: false`,
  `messenger.enabled: false` (les erreurs passent par Monolog ; les listeners du SDK les doubleraient).
- `options` : `environment: '%env(SENTRY_ENVIRONMENT)%'`, `release: '%env(default::SENTRY_RELEASE)%'`,
  `traces_sample_rate: '%env(sentry_sample_rate:SENTRY_TRACES_SAMPLE_RATE)%'`, `enable_logs: true`,
  `before_send` et `before_send_transaction` vers le service `BeforeSend` du bundle.
- `data_collection` : `user_info` (réglable), `cookies: off`, `http_headers: allowList` (réglable),
  `http_bodies: []`, `url_query_params: off`, `stack_frame_variables: false`.

`monolog.handlers` :
- `sentry_logs` : service `Sentry\SentryBundle\Monolog\LogsHandler`, `channels: [app]`, niveau réglable.
- `sentry_exceptions` : `Sentry\Monolog\ExceptionToSentryIssueHandler` (hub, ERROR).
- `sentry_messages` : `Sentry\Monolog\LogToSentryIssueHandler` (hub, ERROR, `fillExtraContext: false`).
- `Monolog\Processor\PsrLogMessageProcessor`, une instance par handler : `removeUsedContextFields: false` pour
  `sentry_exceptions` (sinon un message `{exception}` perd son exception après le processor et n'ouvre aucune issue ;
  le SDK retire déjà `exception` du contexte joint), `true` pour `sentry_messages`. Écart volontaire par rapport à
  EAgle, qui a ce défaut.

`framework.exceptions` (log_level des 4xx : 404/405 en info, 400/403 en warning) : injecté **en prod seulement**
(lecture de `kernel.environment` au prepend). Mon choix : il fait partie de la recette pour garder les logs Upsun
propres, et le laisser à chaque application, c'est la copie qu'on veut éviter.

Une valeur que l'application pose elle-même dans `config/packages/sentry.yaml` ou `monolog.yaml` l'emporte (la config
de l'application est fusionnée après le prepend). C'est la porte de sortie documentée, pas le cas normal.

### Configuration exposée

```yaml
enabel_monitoring:
    logs_level: warning          # niveau minimum vers les logs Rustrak (canal app). EAgle : warning. AuthProxy : info.
    user_info: false             # utilisateur connecté et impersonateur sur les événements. EAgle : true.
    http_headers: [user-agent, accept-language, content-type]
    crons:
        environments: [production]   # où le pont envoie des check-ins
```

Valeurs par défaut : les plus protectrices (`user_info: false`) ; EAgle passera `true`.

### Classes

- `Enabel\Monitoring\Sentry\BeforeSend` : reprise de `App\Monitoring\SentryBeforeSend` d'EAgle à l'identique (4xx
  ignorées sur le code de statut ; IP retirée de `user`, `request.env` et `contexts.trace.data['net.peer.ip']` ;
  `monolog.context` retiré des issues du canal `app`). Ses tests suivent.
- `Enabel\Monitoring\Messenger\FlushSentryLogsAfterMessage` : reprise à l'identique (flush sur
  `WorkerMessageHandledEvent` et `WorkerMessageFailedEvent`).
- `Enabel\Monitoring\Scheduler\MonitoredCron` (stamp) : `slug` obligatoire ; options `checkinMargin` et
  `maxRuntime` (minutes) facultatives.
- Le listener du pont (nom au choix du builder).

### Pont Scheduler → crons

**Fuseau** : toutes les applications à Scheduler ont `date.timezone=Europe/Brussels` dans leur `php.ini`, et aucune
tâche ne donne de fuseau : `CronExpressionTrigger` lit donc l'expression dans le fuseau par défaut de PHP. Le pont
envoie ce fuseau (`date_default_timezone_get()`), pas UTC : en UTC, Rustrak attendrait chaque run une à deux heures
trop tard et signalerait des runs manqués. Limite connue : un trigger créé avec un fuseau explicite différent le perd
à la sérialisation ; il faudrait alors le moniteur à la main (ou l'option C). Mon choix.

**Environnements** : option `enabel_monitoring.crons.environments`, défaut `[production]`, comparée à l'option
`environment` du client Sentry (`SENTRY_ENVIRONMENT`, soit le type d'environnement Upsun). Ailleurs, aucun check-in :
une preview en pause ou supprimée ne doit pas lever de run manqué. Mon choix.

Il écoute les événements du worker qui **exécute** le message, quel que soit le transport :

- **Réception** (`WorkerMessageReceivedEvent`) d'une enveloppe avec `MonitoredCron` et `ScheduledStamp`, qui sera
  traitée ici (pas seulement transmise par le worker du scheduler) : check-in `in_progress`, avec la `monitor_config`
  si la description du trigger est une expression cron à 5 champs : `timezone` = `date_default_timezone_get()` du
  worker, plus `checkinMargin`/`maxRuntime` du stamp.
  L'identifiant du check-in est ajouté à l'enveloppe dans un stamp (`addStamps`) : une nouvelle tentative le retrouve
  et ne rouvre pas de check-in.
- **Succès** (`WorkerMessageHandledEvent`, message réellement traité) : check-in `ok` avec la durée.
- **Échec** (`WorkerMessageFailedEvent`) : rien tant que `willRetry()` (le run reste `in_progress`) ; check-in
  `error` à l'échec définitif.

Dans EAgle, le stamp se pose sur les `RecurringMessage` de `MainSchedule` et, pour une commande, par l'option
`stamps` de `#[AsCronTask]` (Symfony 8.2). `RedispatchMessageHandler` est déprécié en 8.2 : EAgle passe à la forme
recommandée au moment d'ajouter les stamps.

### Tests

PHPUnit, sans mock quand c'est évitable : un kernel de test qui charge FrameworkBundle, MonologBundle, SentryBundle et
le bundle ; un transport Sentry en mémoire pour capturer événements, logs et check-ins. À couvrir au minimum :
config compilée (les valeurs ci-dessus, défauts et surcharges), `BeforeSend` (tests d'EAgle portés), une erreur
logguée n'ouvre qu'un événement, le pont (in_progress → ok ; échec avec retry → rien ; échec définitif → error ;
message seulement transmis → aucun check-in ; trigger non cron → check-in sans `monitor_config`).

### Livraison

1. Bundle v0.1 : config, `BeforeSend`, flush, tests. Release taggée.
2. EAgle sur v0.1 : suppression de `config/packages/sentry.yaml` (sauf surcharges), des handlers `sentry_*` de
   `monolog.yaml`, de `App\Monitoring\SentryBeforeSend`, `App\EventSubscriber\FlushSentryLogsAfterMessage` et de
   leurs tests ; `enabel_monitoring: { user_info: true }`. Vérification dans Rustrak (SQL : événements, 0 IP).
3. Bundle v0.2 : pont crons. EAgle : stamps sur ses 4 tâches (`eip-export`, `impala-import`,
   `notifications-reminder`, `employees-sync`), vérification des check-ins dans Rustrak.
4. Guide d'upsun-monitor réécrit autour de `composer require enabel/monitoring-bundle`.

## Laissé au builder

- Noms internes (listener du pont, stamp de l'identifiant de check-in, services).
- Comment reconnaître, dans le worker du scheduler, un message seulement transmis (stamps de 8.2 :
  `RedispatchStamp` / `TransportNamesStamp`, à vérifier dans le code de Symfony 8.2).
- Le transport Sentry de test et la façon d'y lire les check-ins.
- La rédaction du README et du CHANGELOG.
