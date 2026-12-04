# Changelog

## 2.0.1

- Fixed: "Failed to create ticket" when submitting a GLPI native form. Workflows no longer run inside GLPI's
  ticket-creation transaction; they start right after GLPI has saved the ticket. Every plugin hook is now guarded,
  so a workflow problem can never block a ticket from being created or saved (errors go to the PHP error log
  with a `[processflow]` prefix and to the ticket's execution log).
- Fixed: dropdown, radio and checkbox answers from GLPI native forms are compared by the option text the
  requester picked (e.g. `Device Type is Apple Device (Macbook)`), not by the internal option number.
  GLPI object questions (category, location, …) use the item name.

## 2.0.0 – simplified
- Kept only what the service-catalog processes need: condition sets, approvals,
  assign / re-assign, checklist tasks, notifications, resolve / close.
- Removed: external connections / API calls (PowerSchool, Google), asset check & reservation,
  wait, linked tickets, field updates, follow-ups, extra templates. Upgrading drops the old
  connections table and right.
- Every ProcessFlow screen now shows the actual error (for administrators) instead of
  GLPI's generic "An unexpected error occurred".
- End-to-end tested on GLPI 10.0.21, 11.0.13 and 12.0.2.

## 1.2.2
- GLPI 12 typed-properties compatibility; security hardening (1.2.0); real-GLPI fixes (1.2.1).
