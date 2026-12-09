<!-- The written guide for the cdnf-l7-flood dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Finds request floods: each domain's current request rate against its own baseline, and the networks, ASNs, countries, user agents, and paths that send the most.

## Reader

The SOC and NOC, during a traffic spike.

## Questions

- Which domain is far above its normal request rate?
- Which client networks, ASNs, countries, and user agents send the traffic?
- Which paths are targeted?
- Did cache abuse protection fire?

## Empty panels

**Request rate against baseline** compares the last 10 minutes with the average of the 24 hours before the last hour, whatever range you choose. A domain without traffic in the last 10 minutes is not listed; a domain without a baseline has an empty ratio. The **Top** lists over raw events cover at most 7 days. **Cache abuse events** is empty unless the protection flagged a request.

## Investigate

**Observation:** **Request rate against baseline** shows a domain at ratio 9.

1. Note the domain ID in the first column and set the **Domain** variable to it.
2. In **Top client networks** and **Top ASNs**, see whether a few networks send most of it. In **Top user agents** and **Top paths**, see whether the requests look scripted.
3. In **Requests by PoP**, check whether the flood reaches one PoP or all of them.
4. Ask the domain owner to turn on **Under attack mode**, or add a firewall rule with a rate limit for the path; see [Respond to an incident](../../guides/incident-response.md).

**Conclusion it supports:** a ratio far above 4 from few networks is a flood candidate; the same ratio from many networks and countries may be a legitimate event. Follow the [request flood runbook](../../operations/runbooks.md#request-flood).

## Panel: Request rate against baseline

Ratio: requests per second over the last 10 minutes (from the 1-minute rollup, divided by 600) divided by requests per second over the 24 hours that end one hour ago (from the hourly rollup, divided by 86,400). The panel description calls a ratio above 4 a flood candidate; no alert uses that number.
