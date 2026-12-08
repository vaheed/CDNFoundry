"""Query fragments shared by the dashboard definitions."""
from __future__ import annotations

from dashboard_lib import SeriesSQL, ch, traffic_sql

S = 'region=~"$region",pop=~"$pop",edge=~"$edge"'
SP = 'region=~"$region",pop=~"$pop"'


def req(extra: str = "") -> str:
    return f"cdnf:edge_requests:rate5m{{{S}{extra}}}"


RPS = f"sum({req()})"
BYTES = f"8 * sum(cdnf:edge_bytes_sent:rate5m{{{S}}})"
DNS_QPS = f"sum(cdnf:dns_queries:rate5m{{{SP}}})"
FIRING = 'count(ALERTS{alertstate="firing",alertname!="Watchdog"}) or (0 * max(up))'

# ClickHouse: a share of requests, a quantile, and a rate, over the rollup that fits the selected range. A single share or
# percentile is read here, not from the 5-minute Prometheus rates, which have nothing to divide in a quiet spell.
CH_REQUESTS = "sum(requests)"
CH_ERR_PCT = "100 * sumIf(requests, status >= 500) / nullIf(sum(requests), 0)"
CH_HIT_PCT = "100 * sumIf(requests, cache_status = 'HIT') / nullIf(sum(requests), 0)"
CH_P50 = "quantilesTDigestMerge(0.5, 0.95, 0.99)(edge_latency_q)[1]"
CH_P95 = "quantilesTDigestMerge(0.5, 0.95, 0.99)(edge_latency_q)[2]"
CH_ORIGIN_P95 = "quantilesTDigestMerge(0.5, 0.95, 0.99)(origin_latency_q)[2]"
CH_TTFB_P95 = "quantilesTDigestMerge(0.5, 0.95, 0.99)(ttfb_q)[2]"
CH_BYTES = "sum(bytes_sent)"
CH_ORIGIN_RATIO = f"{CH_ORIGIN_P95} / nullIf({CH_P95}, 0)"
# An origin attempt is a request the edge sent upstream and timed. Requests answered from the cache or refused at the edge have
# no origin timing, so they are neither attempts nor failures.
CH_ORIGIN_FAIL_PCT = "100 * sum(origin_errors) / nullIf(sum(origin_latency_samples), 0)"


def over_range(measure: str) -> dict:
    """One figure for the selected range, for a stat panel."""
    return ch(traffic_sql(f"{measure} AS value"), table=True)


def dns_share(rcode: str) -> dict:
    """The share of DNS answers with one response code. The 1-minute DNS rollup keeps 48 hours."""
    return ch(f"SELECT 100 * sumIf(queries, rcode = '{rcode}') / nullIf(sum(queries), 0) AS value FROM cdnf.dns_traffic_1m "
              "WHERE interval_start >= $__fromTime - INTERVAL 1 MINUTE AND interval_start <= $__toTime "
              "AND $__conditionalAll(region IN (${region:singlequote}), $region) AND $__conditionalAll(pop IN (${pop:singlequote}), $pop)", table=True)


def top(dim: str, measure: str, alias: str, *, limit: int = 10, where: str = "", hostname: bool = False, coarse: bool = False) -> str:
    """The largest values of a dimension over the selected range."""
    return traffic_sql(f"{measure} AS {alias}", dims=dim, where=where, order=f"{alias} DESC", limit=limit, hostname=hostname, coarse=coarse)


def split(dim: str, measure: str, alias: str, *, where: str = "", hostname: bool = False, coarse: bool = False, per_second: bool = False) -> SeriesSQL:
    """One series per value of a dimension with few values (PoP, protocol, IP version, status class)."""
    if " AS " not in dim:
        # Events without the dimension (a request refused before it was parsed) still need a series name.
        dim = f"if({dim} = '', 'not recorded', {dim}) AS {dim}"
    sql = SeriesSQL(traffic_sql(f"{measure} AS {alias}", dims=dim, time=True, where=where, hostname=hostname, coarse=coarse, per_second=per_second))
    sql.label = dim.split(" AS ")[-1]
    return sql


# The standard variables as a ClickHouse filter, for queries written by hand over a rollup's columns.
SCOPE = "$__conditionalAll(region IN (${region:singlequote}), $region) AND $__conditionalAll(pop IN (${pop:singlequote}), $pop) AND $__conditionalAll(edge_id IN (${edge:singlequote}), $edge) AND $__conditionalAll(domain_id IN (${domain:csv}), $domain)"
