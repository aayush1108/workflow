# ProcessFlow – Service Catalog Process Workflows for GLPI

SolarWinds-style processes for GLPI service catalog items: when a request is created
for a category / form, run a process of **condition sets**, **approvals**,
**assignments**, **checklist tasks**, **notifications** and **resolve / close**.

| | |
|---|---|
| GLPI | 10.0.x, 11.0.x, 12.0.x — end-to-end tested on 10.0.21, 11.0.13, 12.0.2 |
| PHP | whatever your GLPI version supports |
| Forms | GLPI forms (11/12) and Formcreator (10), detected automatically |
| Database | only its own `glpi_plugin_processflow_*` tables (5) |

## Install / upgrade
1. Copy the `processflow` folder into `glpi/plugins/` (replace the old folder when upgrading).
2. **Setup › Plugins** → Install (or Update) → Enable.
3. Make sure the GLPI cron runs (approval time-outs and form detection use the
   *processflow* automatic action; e-mails use the normal GLPI mail queue).
4. Setup › General › **GLPI URL** must be set, so ticket links in e-mails are complete.

Menu: **Setup › Process workflows**. Rights: Administration › Profiles › *ProcessFlow*.

## Build a process
1. **Add** a workflow: name, *Active*, trigger (*Ticket is created* / *created from a form* /
   *updated* / *started manually*), ticket type, **category**, optional **form**.
2. In **Workflow designer** pick step types from the toolbar:

| Step | Does |
|---|---|
| Condition set | checks request inputs (form questions) or ticket fields → ON TRUE / ON FALSE |
| Approval | asks the requester's manager, a user, a group or group managers; waits → ON APPROVED / ON REFUSED (optional time-out) |
| Assign | assigns / re-assigns the ticket (user, group, supplier, requester's manager, round robin, least loaded, category's tech/group) |
| Checklist task | creates a GLPI task for the *Incident Assignee*, a group or a person; the process waits until it is ticked |
| Send notification | e-mail to requester, technicians, groups, managers or addresses, with placeholders |
| Resolve / close | adds the solution, optionally closes |

3. Use **Routing** in a step to jump (e.g. condition set ON FALSE → "Send notification: information missing").

Technicians tick checklist items in the ticket's **Process workflow** tab (or set the GLPI task to *Done*).

Placeholders: `{ticket.id} {ticket.title} {ticket.url} {requester.name} {requester.email}
{requester.login} {ticket.category} {form.name} {approval.comment} {step.comment}
{answer:Question label} {today}`.

Templates (Setup › Process workflows › *Create from template*, or
`php bin/console plugins:processflow:create-samples`): Student device request,
Device transfer, Device return / collection, VPN install. Created inactive.

## Database & upgrades
* Never changes GLPI tables. While running it creates normal GLPI records (tasks,
  approvals, assignments, solutions, queued e-mails) through GLPI's own APIs.
* Uninstall removes its tables, right and automatic action (ticket history stays).
* After a GLPI upgrade, re-enable plugins in Setup › Plugins.
* If a ProcessFlow screen fails, it now shows the real error (to administrators)
  instead of GLPI's generic message — send that text to the maintainer.
