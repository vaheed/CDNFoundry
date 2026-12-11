---
title: Security and access screens
description: Users, Platform rulesets, Security updates, API tokens, and Audit logs in the admin panel.
pageClass: cdnf-wide
---

# Security and access screens

The **Security and access** group of the admin menu: who can sign in, rules
that apply across domains, security component updates, your tokens, and the
record of every change.

## Users

**Where:** **Security and access → Users**, at `/admin/users`.
**Who:** administrators.

<Screenshot name="admin-users" alt="The Users list with name, email, type, state, and created date, and the Login as action on domain users." caption="Users. Administrators and domain users are listed together; the type column tells them apart." />

The list shows each account's name, email, type (**Admin** or **User**), and
**State** (*Active* or *Disabled*). **Login as** on a domain user's row opens the
domain panel as that user; see
[See what a domain user sees](domains.md#see-what-a-domain-user-sees).

**Create an account:**

<Screenshot name="admin-user-create" alt="The Create user form with name, email, type, and password fields." caption="Create user. The type decides which panel the account signs in to." />

1. Choose **New user**.
2. Enter the name and email address, pick the type, and set a password of at
   least 12 characters with upper-case and lower-case letters and a number.
3. Choose **Create**. Give the person the address of their panel: `/app` for a
   user, `/admin` for an administrator.
4. For a domain user, assign domains from each domain's
   [Users tab](domains.md#assign-users-to-a-domain).

**Disable an account:** open it and choose **Disable access**. The person cannot
sign in, every API token is revoked, and any open session stops working at its
next request. **Enable access** lets them back in; their old tokens stay revoked.
Details: [Users and access](../../guides/users-and-access.md).

## Platform rulesets

**Where:** **Security and access → Platform rulesets**, at
`/admin/platform-rulesets`.
**Who:** administrators.

<Screenshot name="admin-platform-rulesets" alt="The Platform rulesets list with each ruleset's name, the domains it applies to, its rollout stage, rule count, and state." caption="Platform rulesets. Their rules run before each domain's own firewall rules." />

A platform ruleset is a named set of firewall and rate-limit rules that applies
to every domain or to chosen domains, and runs before the domains' own rules.

1. Choose **New ruleset**, name it, and pick where it applies.
2. Pick the **Rollout**: *Shadow* (blocking and challenge rules only record what
   they would do), *Chosen domains* (they act on the domains you list and record
   on the rest), or *All*.
3. Save, then add rules on the ruleset's page with **Add rule**.

Each change starts an operation that rebuilds the edge configuration of every
domain it reaches, in batches on the bulk lane. Watch it under **Operations**,
and the effect on the domains' **Security events**. Domain owners see the names
of the rulesets that apply to them. Details:
[Platform rulesets](../../guides/security.md#platform-rulesets).

## Security updates

**Where:** **Security and access → Security updates**, at
`/admin/security-updates`.
**Who:** administrators.

<Screenshot name="admin-security-updates" alt="The Security updates page with Running now, Newest upstream releases, and the list of update requests." caption="Security updates. The panel records a request; an operator deploys it with Fleet." />

Use it to ask for an update of the managed WAF rules or the upload scanner.

1. Read **Running now**: what the fleet reports for the WAF rules, the scanner,
   and the virus signatures.
2. Read **Newest upstream releases**, as Fleet last found them.
3. Choose **Request update**, pick the component, and add a note for the
   operator.
4. The operator deploys it with Fleet. The request's **Status** and **Outcome**
   change when Fleet reports back.

The panel never deploys anything: it has no access to hosts, containers, or
signing keys. A waiting request can be cancelled. Details:
[Security updates](../../operations/security-updates.md).

## API tokens

**Where:** **Security and access → API tokens**, at `/admin/tokens`.
**Who:** administrators, for their own tokens.

<Screenshot name="admin-api-tokens" alt="The administrator API tokens page with the token form and the list of the administrator's tokens." caption="An administrator's API tokens. The value is shown once." />

The page works like the [domain user's](../domain-user/account.md#api-tokens).
An administrator's full-access token can call the administrator API
(`/api/admin/...`). A token limited to some domains cannot, even for an
administrator. Tokens last 90 days by default and at most 365; give each
integration its own token with the narrowest access that works. Details: [API tokens](../../guides/users-and-access.md#api-tokens).
**API reference**, at the top of the page, opens the
[API reference](../../reference/api/explorer.md), where the administrator
operations are grouped under **Administrator**.

## Audit logs

**Where:** **Security and access → Audit logs**, at `/admin/audit-logs`.
**Who:** administrators.

<Screenshot name="admin-audit-logs" alt="The Audit logs list with time, actor, action, subject, and IP address." caption="Audit logs. Every sign-in, change, and administrator action, newest first." />

Each row records the **Time**, the **Actor**, the **Action** (such as
`domain.created` or `user.impersonation_started`), the **Subject** it concerns,
and the **IP address**. Search by actor or action to answer "who changed
this, and when?". Changes made while logged in as another user carry the administrator's
ID. The audit log is read-only. Grafana's
[Access and audit](../../reference/grafana/access-audit.md) dashboard charts the
same records over time.
