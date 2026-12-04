# ProcessFlow – security notes

## Who can do what
| Actor | Can |
|---|---|
| Requester | fills forms / tickets – everything they type is treated as untrusted text |
| Technician | ticks checklist items, starts manual processes, stops a process – only on tickets they can **update** |
| Workflow designer (right `plugin_processflow_workflow`) | builds processes; given by default only to profiles that can update GLPI's configuration |

The plugin makes **no outbound network calls** and stores **no credentials**.

## Controls
- Every page needs a GLPI session; every action re-checks rights and entities server-side;
  all state changes are POST requests with GLPI's CSRF token.
- Strict validation: step types, triggers, operators, fields, assignee modes and e-mail
  addresses are checked against allow-lists; unknown settings are dropped; numbers are cast
  and bounded; texts length-limited; jump targets must belong to the same workflow.
- SQL: only GLPI's query builder; GLPI 10's pre-escaped data contract and GLPI 11/12's raw
  contract are handled in one place (`PluginProcessflowCompat::toDb/fromDb/fromPost`).
- Output: every dynamic value is HTML-escaped; generated tasks, solutions and e-mails contain
  escaped text; e-mail subjects / names have line breaks removed (header injection).
- Regular expressions in conditions: restricted syntax, compiled at save time, bounded
  backtracking (no ReDoS).
- Robustness: no re-triggering loops, max 200 steps per run, library files refuse direct web access.
- Screens that fail show the error to administrators only (others see a short message);
  the error is written to the PHP log.

## Your responsibilities
- Give the workflow right only to administrators: a process can assign, close and e-mail on the
  organisation's behalf.
- Keep GLPI / PHP patched; back up the database before installing or upgrading.
