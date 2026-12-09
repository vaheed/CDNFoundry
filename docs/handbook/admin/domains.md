---
title: Domains for administrators
description: The admin Domains list, the domain page as an administrator sees it, admin-only actions, assigning users to a domain, and acting as a domain user.
pageClass: cdnf-wide
---

# Domains for administrators

**Where:** menu **Domains**, at `/admin/domains`.
**Who:** administrators. You see every domain of every account.

Administrators use the same domain page as domain users, with extra rows,
actions, and a **Users** tab. Everything a domain user can do is described in
the [Domain User handbook](../domain-user/domain-page.md); this page covers only
what differs.

<Screenshot name="admin-domains" alt="The administrator Domains list across accounts, with an Owner column, captured with generated test domains." caption="The admin Domains list. The Owner column shows who each domain is assigned to." />

## The list

The columns are those of the [domain user's list](../domain-user/domains.md#read-the-list)
with one more: **Owner**, the email addresses of the users assigned to the
domain, or *No owner*. A domain an administrator added has no owner until you
assign one.

**Add domain** works as for a domain user, except that an administrator's claim
is not assigned to anyone and has no limit of 20 pending claims.

## What an administrator sees on a domain page

- **Latest change** names the edges that have not acknowledged the change, and
  whether each is *rejected* or *not reporting*.
- **Delivery** shows the service **Pool**, the **Cells** the domain is placed on,
  a move in progress (**Moving to**, **Target cells**), the **DNS target**, and
  the full placement error. Domain users see a plain message instead.
- **More actions** has more entries, below.

<Screenshot name="admin-domain-more-actions" alt="The More actions menu on a domain page as an administrator sees it, with Force verify, Move service pool, Quarantine, and the domain-wide actions." caption="More actions as an administrator. Entries appear only when they apply to the domain's state." />

| Action | Shown | Does |
| --- | --- | --- |
| **Force verify (local test)** | While the domain is unverified | Marks the nameservers verified without checking public DNS. For local test stacks only: it does not prove the delegation. The audit log records it |
| **Move service pool** | When the domain has a proxied record | Moves the domain to another pool. The new pool starts serving first; the old one stops only after the new one is ready |
| **Quarantine domain** | When the domain has a proxied record and is not quarantined | Sets the security state to *quarantined* and moves the domain to the quarantine pool, which starts serving before the shared pool lets go |
| **Return to normal** | While *restricted* or *quarantined* | Sets the state to *recovering* and moves the domain back to a shared pool |

The procedures: [Multi-cell pools](../../operations/multi-cell-pools.md) for
moving pools, and [Security state](../../guides/security.md#security-state) for
quarantine.

## Assign users to a domain

<Screenshot name="admin-domain-users" alt="The Users tab of a domain page, listing the assigned users with name, email, and state, and an Attach button." caption="The Users tab, shown to administrators only." />

1. Open the domain and choose the **Users** tab.
2. Choose **Attach**, pick the user, and confirm. The user sees the domain at
   their next page load.
3. To remove access, choose **Detach** on the user's row.

Only domain users can be attached. A disabled user keeps the assignment but
cannot sign in. Create users under [Users](security-and-access.md#users).

## See what a domain user sees

To answer a support question, open the domain panel as the user:

1. Open **Security and access → Users**.
2. Choose **Login as** on the user's row and confirm.
3. The domain panel opens as that user. A banner on every page names the
   account; choose **Return to admin** to end it.

Everything you change meanwhile is recorded as theirs, made by you, and the
start and end are in the audit log. You cannot create tokens or change their
profile or password while acting as them. It is offered only for active domain
users. See [Login as a domain user](../../guides/users-and-access.md#login-as-a-domain-user).
