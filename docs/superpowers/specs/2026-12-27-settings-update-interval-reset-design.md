# Settings Update Interval Reset

## Intent and goals

Automatically restore the Settings Update Interval to 15 minutes when it is
below 15 minutes and no settings have changed for more than 15 days. Keep the
server, lantern, and Settings page in sync by changing the server's stored
value.

## Behavior and constraints

- Start or restart the 15-day period whenever any setting actually changes.
- After strictly more than 15 days below 15 minutes, set the stored interval to
  15 at the lantern's next check-in and increment its settings revision.
- Leave intervals of 15 minutes or longer unchanged.
- Track the last settings change separately from general row updates, because
  check-ins also update the row.
- For existing low intervals, start tracking from the migration time because
  their settings-change history is unknown.

## Approaches

- **Server-side enforcement (chosen):** enforce during check-in and persist the
  reset. This is the source of truth, so the device and Settings page agree.
- **Device-only enforcement (rejected):** the server would send the low value
  again and the Settings page would continue to show it.

## Implementation calls

Add a database timestamp for the last actual settings change, maintain it in
both full settings saves and autosaves, and add a migration for existing
databases. At check-in, reset an expired low interval before forming the
settings response. No background job is needed; the device checks in regularly
while the interval is below 15 minutes.
