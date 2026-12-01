---
phase: 09-people-assignment-occupancy
plan: 18
subsystem: release
tags: [release, dokploy, peop]
requires: [09-17]
provides:
  - "docs/deploy/dokploy-compose.fork.yml pinned to ghcr.io/untanglesl/solidtime:sha-68adc1d with the Phase 9 header line"
  - "Production time.untangle.es on sha-68adc1d (Phase 9 people assignment & occupancy), checked from outside"
affects: []
requirements-completed: [PEOP-01, PEOP-02, PEOP-03, PEOP-04, PEOP-05, PEOP-06]
status: complete
completed: 2026-12-01
---

# 09-18 Summary: Phase 9 release

Executed by the orchestrator.

## Task 1: release artifact

- R = 68adc1de402d27451c5911b2444c79248369a02f (merge of the 09-17 e2e fixes; includes the Phase 8
  "Add cost" button fix 6fc195cc and the PHPUnit job timeout 10 to 20 minutes, ledgered). Pushed; origin equals HEAD.
- Ten workflows on R: Fork - Build image, NPM Build, NPM Format Check, NPM Lint, NPM Test Unit, NPM Typecheck,
  PHP Linting, PHPUnit Tests, Playwright Tests, Static code analysis (PHPStan): all success. Playwright first failed
  on shards 4 and 5 at "Install Playwright Browsers" (apt network errors, no test ran); the re-run of those shards passed.
- PHPUnit: 2816 passed per Postgres job; Profitability PASS lines 160 (40 classes x 4), Microsoft365 196.
- Image tag `solidtime:sha-68adc1d` present in the Fork - Build image log (14 matches).
- Pin commit 1b0fa6d2 `chore(09-18): pin release image sha-68adc1d`; `validate-docs secrets` OK (2659 checks).

## Task 2: deploy

- Dokploy compose PtyO0frWvgS_QEaN9g1bW updated with the pinned file; deployment AlcT_ZBQZCGK474ZQFIUH
  "Phase 9: people assignment & occupancy (sha-68adc1d)" done 2026-12-01 15:36:37-15:37:56 UTC.
- app, scheduler and queue: running, healthy. database and gotenberg untouched (healthy).
- Migration 2026_12_02_000001: not visible (no log tool); the app started healthy with AUTO_DB_MIGRATE and the new
  routes answer, so it ran. Environment tab not touched.

## Task 3: public checks

- `/health-check/up` 200, `/login` 200.
- Without a session, 401 each: `views/occupancy`, `me/assignments`, `me/days-off`, `settings/calendars`,
  `projects/{id}/assignments`.
- Deployed bundle (169 chunks): all 7 Phase 9 markers present (assignments card, occupancy view, allocation meter,
  holiday calendars card and dialog, days-off dialog, my assignments card).

## Mensaje para la propietaria

Ya está publicada la fase 9 en time.untangle.es. Novedades:
- En cada proyecto, una tarjeta «Team assignments» para asignar horas por persona y mes.
- En Profitability, una pestaña nueva «Occupancy» con la carga de cada persona por mes.
- En Profitability > Settings, calendarios de festivos y los días libres de cada persona.
- En el Dashboard de cada empleado, una tarjeta «My assignments».
Antes de mirar la cargabilidad, en este orden: crea un calendario por sede («Madrid», con los festivos de todos los
años), asígnalo a cada persona y que cada uno marque sus vacaciones pasadas y futuras como días libres.
Desde ahora, el tiempo imputado a Vacaciones/Festivo ya no baja las horas disponibles, así que la cargabilidad de meses
pasados cambiará hasta que estén los calendarios y los días libres.
Asignar a alguien a un proyecto privado no lo hace miembro: hay que añadirlo al proyecto para que pueda imputar.
También va el arreglo del botón «Add cost», que ya no sale gris mientras escribes.

## Comprobaciones de la propietaria

1. Settings: crear el calendario «Madrid» con sus festivos, asignarlo a cada persona en la tabla People y marcar
   vacaciones pasadas como días libres (botón del calendario de cada persona, o desde el Dashboard de cada uno).
2. Pestaña People de un mes con vacaciones y festivos conocidos: horas disponibles = jornada menos festivos y días
   libres; lo imputado a Vacaciones/Festivo ya no las baja.
3. Como project manager de un proyecto real: «Edit assignments», asignar dos personas los próximos meses y probar a
   dar a una más horas de las que tiene libres: aparece «has only … free» y no deja guardar hasta que cabe. La fila
   del plan avisa si no cuadra con el plan del proyecto, pero nunca bloquea.
4. Dos pestañas a la vez: dos project managers (o el mismo en dos pestañas) suben a la misma persona el mismo mes en
   dos proyectos, cerca de su límite, y guardan a la vez: solo uno se guarda y el otro ve el mensaje de horas libres.
5. Marcar un día libre en un mes ya lleno: el diálogo avisa de que el mes queda sobreasignado y mantiene las
   asignaciones; en Occupancy sale en rojo. Probar las excepciones: alguien que trabaja un festivo («Works these
   days») y alguien en el extranjero un mes (festivos de casa como trabajados, los locales como «Extra days off»).
6. Un empleado ve «My assignments» en su Dashboard (asignado, imputado, restante; sin importes) y gestiona sus días
   libres; un project manager ve Occupancy con todas las personas, solo horas; un account manager que no es project
   manager no ve Occupancy.
7. Occupancy y la tarjeta del Dashboard se leen bien en tema claro y oscuro y en el móvil.

Open decisions carried from Phase 8 (not blocking): extending the end date of a one-off contract that already
started is locked; a contract created while its project is archived back-fills its periods on un-archive.
