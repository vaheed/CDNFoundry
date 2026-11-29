#!/usr/bin/env python3
"""Real development fixture refresh/cleanup, preserving unrelated state and leaving review data enabled."""
import importlib.machinery
import importlib.util
import json
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[2]
loader = importlib.machinery.SourceFileLoader('development_review', str(ROOT / 'scripts/development-review'))
spec = importlib.util.spec_from_loader(loader.name, loader)
review = importlib.util.module_from_spec(spec)
loader.exec_module(review)


def inventory():
    code = "dump(json_encode(['domains' => App\\Models\\Domain::whereNotIn('name', App\\Console\\Commands\\SeedDevelopmentReview::DOMAINS)->count(), 'edges' => App\\Models\\Edge::count(), 'cells' => App\\Models\\EdgeCell::count(), 'certificates' => App\\Models\\TlsCertificate::count()]));"
    # Tinker wraps dump output; compare the full unchanged count record, without exposing rows or credentials.
    return review.run([*review.COMPOSE, 'exec', '-T', 'core', 'php', 'artisan', 'tinker', '--execute='+code])


def main():
    before = inventory()
    rows = review.fixtures()
    review.refresh(rows)
    repeated = review.fixtures()
    assert [r['id'] for r in rows] == [r['id'] for r in repeated], 'refresh must keep persistent IDs'
    review.refresh(repeated)
    for row in rows:
        count = int(review.sql(f"SELECT count() FROM cdnf.edge_events WHERE domain_id = {row['id']}"))
        assert count == (26 if row['name'] == 'review-populated.invalid' else 0), (row['name'], count)
    review.refresh(rows, remove=True)
    review.fixtures('--remove')
    assert review.fixtures('--inspect') == []
    assert inventory() == before, 'unrelated domain and infrastructure inventory must be preserved'
    rows = review.fixtures()
    review.refresh(rows)
    assert inventory() == before
    print('PASS: persistent IDs, bounded synthetic telemetry, empty domain, cleanup, unrelated inventory preservation; review fixtures left enabled')


if __name__ == '__main__':
    main()
