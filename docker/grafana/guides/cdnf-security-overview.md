<!-- The written guide for the cdnf-security-overview dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The security picture across every domain: requests blocked and matched by the WAF, emergency modes, security events by reason, the most attacked hostnames, and the state of the application protection features.

## Reader

The SOC. It is the home of the `soc` team.

## Questions

- How many requests did the edge block, and why?
- Is any domain in emergency (under attack) mode?
- Which hostnames are attacked most?
- What do attack scores, challenge outcomes, and firewall rule matches show?
- Are shadow rules, expiring rules, challenge keys, and reputation reporting in the expected state?

## Empty panels

Counts from ClickHouse (**Blocked requests**, **WAF matches**) show their empty text when no event matched in the range, which on a quiet platform is normal. **Challenges solved** is empty when no challenge was shown. The **Protection features** row reads the control database: **Reputation report age** with no value means no cell has ever reported, which is not the same as a healthy fleet. **Not measured yet** lists signals nothing records; no panel draws them from a stand-in.

## Investigate

**Observation:** **Blocked requests** jumps and **Blocks per PoP** rises on every PoP.

1. In **Top attacked domains**, find the hostname. Set **Hostname** or **Domain** to it.
2. In **Security events by reason**, see whether blocks come from the WAF, rate limits, or firewall rules.
3. For WAF blocks, open [WAF](waf.md) to see the rules and the requests behind them. For rate limits, open [L7 attack and flood](l7-flood.md).
4. Check **Emergency modes**: the domain owner may already have turned on **Under attack mode** from the domain page.

**Conclusion it supports:** blocks spread over all PoPs on one hostname are an attack the edge is absorbing; follow the [WAF block spike runbook](../../operations/runbooks.md#waf-block-spike) and confirm no legitimate traffic is blocked before changing rules.

## Panel: Attack score bands

Counts per interval, not per second: each point is the number of scored requests in that interval, so the height depends on the interval Grafana picks for the range.
