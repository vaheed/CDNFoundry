<!-- The written guide for the cdnf-waf dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The managed web application firewall in detail: what it matched and did, how long it took, body-limit hits, exclusions in use, the top rules overall and by hostname, the requests behind one rule, and upload scanning verdicts.

## Reader

The SOC, when tuning the WAF or explaining a block to a customer.

## Questions

- How many requests did the WAF inspect and match, and with which action?
- How long does WAF inspection take?
- Which rules match most, and on which hostnames?
- Which requests matched one rule?
- What did upload scanning decide, and why?

## Variables

The extra **WAF rule** variable (`rule_id`) is a text box. Type a rule ID, or select one in **Top rules**, and **Requests for the selected rule** lists its matches. The default `0` matches no rule, so that table starts empty.

## Empty panels

WAF panels read events from ClickHouse. A domain with the WAF off produces no WAF events, so its panels stay empty even under attack. **Exclusions in use** reads the control database. **Upload scanning** is empty unless a domain has upload scanning on and an upload reached a configured path; uploads elsewhere are not inspected and not counted.

## Investigate

**Observation:** a customer reports that a form post returns 403.

1. In **Top rules by domain**, find the customer's hostname and the rule that matches it most.
2. Select the rule in **Top rules**, or type its ID in **WAF rule**. **Requests for the selected rule** lists the requests, with path and client network.
3. If the requests are legitimate, the domain owner (or you, from the domain page) can turn that rule off or set it to log only for the path, in **Web application firewall (WAF) → Adjust managed rules**.
4. Watch **WAF actions** after the change reaches the cells.

**Conclusion it supports:** a rule that matches only one path of one domain with legitimate clients is a false positive best handled by a scoped exclusion; see [Managed WAF](../../guides/managed-waf.md).
