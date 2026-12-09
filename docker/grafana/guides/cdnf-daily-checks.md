<!-- The written guide for the cdnf-daily-checks dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

One table of the checks an operator should see pass every day, each with what it checks and what to do when it fails.

## Reader

Platform administrators, once a day.

## Questions

- Which daily checks fail now?
- Which checks are not reported, and why?
- What should I do about each failure?

## Empty panels

Each row is a Prometheus expression that returns 2 when the check passes, 0 when it fails, and 1 when its metric is not reported. **Not reported** is common for parts that are not installed, such as a second control node; it is not a failure, but it is not proof of health either.

## Investigate

**Observation:** **Failing** shows 1.

1. The failing row is at the top of **Daily checks**. Read **What it checks** and **When it fails**.
2. Open the dashboard the row names, for example [Fleet and rollouts](fleet-rollouts.md) for a PoP behind on its artifact.
3. Fix the cause and check that the row returns to passing at the next refresh.

## Panel: Daily checks

The **State** column shows the encoded value: 2 passing, 1 not reported, 0 failing. The table sorts by it, so failures come first.
