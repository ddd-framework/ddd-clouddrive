# Knowledge check 0.12.2

Version: 0.12.2
Since: v0.12.1

## Changelog entries

- **Fixed (security): the default call context provider no longer gives every admin role every drive** (`DriveCallContextProviderService::isAdminAccount()` asks `Account::isAdminWithAccessToAllResources()`, SUPERADMIN or ADMIN, instead of `roles->isAdmin()`; `maySeeServiceInternals()` follows) — README.md "What the client is" (the default provider; internals only to an administrator, by default SUPERADMIN or ADMIN); SKILL.md host duty 3 "Rights" (incl. the `isAdminAccount()` override for hosts whose administrators carry another role) and troubleshooting row "an admin sees only its own drive (from 0.12.2)"; references/external-drives-and-search.md traps; docblocks of `DriveCallContextProvider` and `DriveCallContextProviderService`
- **Fixed: a space created through the agent part gets its limits in the same call** (`AgentDriveServiceCallsService::buildSpaceEnsureBody()` sends `quotaBytes`, `maxFileSizeBytes`, `isAudienceWriteLocked` of the template; an existing space keeps its own) — SKILL.md "Call contexts: SYSTEM vs USER" (create or find a space by `spaceKey`)

## New symbols

| Symbol | Where its knowledge lives |
|---|---|
| none (the change alters the behaviour of `isAdminAccount()` and `buildSpaceEnsureBody()`, both documented above) | — |

## Knowledge pass (a fresh session, not the one that built the change)

- Skills new or updated, their `description` triggers: `ddd-module-clouddrive-specialist` — description unchanged ("granting a team or partner access", "a drive call answers 4xx" already route the symptom); host duty 3 names the default provider's administrator rule and the `isAdminAccount()` override; new troubleshooting row "an admin sees only its own drive (from 0.12.2)"; "Call contexts" names the limits sent with a created space
- References and READMEs updated: README.md "What the client is" (the default provider: `Account::isAdminWithAccessToAllResources()`; error-answer internals by default only for SUPERADMIN or ADMIN); references/external-drives-and-search.md traps ("a caller with unrestricted rights", not "a host whose admin role sees every space"); `web/README.md` carries no admin rule (checked, unchanged)
- Stale knowledge removed (renamed or removed symbols, contradictions, packages that link here): the docblock of `DriveCallContextProvider` said "an admin holds every right" and now names SUPERADMIN or ADMIN and the tenant's own admin role; the contract test case `DriveCallContextProviderContractTestCase` states no admin rule (checked, unchanged); no doc still names `roles->isAdmin()` as the default's rule (only the changelog and the docblock that explains why it is not used)
- Trigger questions (1–2 per feature, a fresh session picks the right skill):
  - "After the drive update our agency admins see only their own drive, the other teams' spaces are gone" picks `ddd-module-clouddrive-specialist`
  - "A space the agent creates from a template ignores the quota and the maximum file size until a second call" picks `ddd-module-clouddrive-specialist`

## Open points

- `isAdminAccount()` checks `isset($authAccount->roles)`; `Account::$roles` is `#[LazyLoad]`, and `isset()` never triggers the load. An ADMIN whose roles were not loaded yet gets the own-drive context (fails closed). The previous `roles?->isAdmin()` read loaded them. Code question for the maintainer, not a docs change.
- The ensure call sends the limits on every call; the service is said to apply them only to a space it creates (K1) — checked in the client only, not against the server.
