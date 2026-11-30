# Case study schema demo

Local MySQL 8.4 environment for the anonymised `unitledger` schema.

## Start

    docker compose up -d --wait

On first start the demo schema in `demo/unitledger_schema.sql` and the seed
data in `demo/unitledger_seed.sql` are imported automatically into the
`unitledger` database.

| Service  | Address                 | Credentials            |
|----------|-------------------------|------------------------|
| MySQL    | 127.0.0.1:3307          | root / root, demo / demo |
| Adminer  | http://localhost:8080   | server `db`            |
| phpMyAdmin | http://localhost:8081 | auto-login as root     |

Override ports and passwords by copying `.env.example` to `.env`.

## Import a dump

    scripts/import.sh [--fresh] <file.sql> [database]

- `scripts/import.sh --fresh demo/unitledger_schema.sql` reloads the demo schema.
- `scripts/import.sh <private dump> <other_db>` loads any other dump into its own
  database for side-by-side comparison. Keep such dumps out of git (see `.gitignore`).

## Seed data

    scripts/seed.sh [database] [-- seed.py args]

Regenerates `demo/unitledger_seed.sql` with `seed.py` (3 fictional projects,
each with stages, products and 1000 items; deterministic, so re-running yields
the same ids) and loads it. The seed deletes and re-inserts its own projects,
so it is safe to run repeatedly. `scripts/seed.sh -- --items 50` makes a
smaller set.

## Matrix endpoint emulation

    php -S localhost:8089 demo/test/matrix-endpoint.php
    curl 'localhost:8089/ajax/project/harbourline-residences/matrix-advance?isMatrix=true'
    php demo/test/matrix-endpoint.php 'filters=1&statusName=available&_as=agent&_agency=AG1' elm-street-village

`demo/test/matrix-endpoint.php` emulates `GET /ajax/project/{projectUrl}/matrix-advance`
from the original codebase (controller, building provider, filter trait and the
`findUnits` / `searchUnits` / `arrangeFilter` repository queries, quirks included)
against the demo database. The viewer is passed as `_as=admin|agent`,
`_agency=<id>`, `_email=<email>`. Without further parameters the endpoint uses
nothing from the model (the baseline configuration). `_ml=1` applies the
decision tree in `demo/test/model.json` to every returned unit, and
`_predicates=atomic|composite` with it also adds the tree-derived SQL predicates
to the units query (the proposed configuration). Agency names, project access, status
colours and custom labels are not emulated because their tables were pruned.

## Benchmark: baseline vs ML-derived predicates

Two harnesses share `demo/test/benchlib.php` (measurement and statistics). Both
need local PHP 8.3 with pdo_mysql; `--help` on either lists every option.

### One request

    php demo/test/query_items.php --project=harbourline-residences [--request='filters=1&statusName=available'] [--explain] [--json]

Runs the emulated endpoint under the two configurations from the case study.
The baseline is the endpoint as it is, with nothing from the model: MySQL
applies the request's own filters and every returned unit goes into the
response. The proposed configuration adds SQL predicates derived from the
decision tree to the units query and scores what MySQL returns with the tree,
so it returns only the units the model accepts. Correctness is checked against
an untimed reference run (the model applied to every record the baseline query
returns), which the proposed result must equal. Each run builds and encodes the full response and
reports query execution time (Performance Schema), total processing time, CPU
and memory of MySQL and of the PHP process, InnoDB disk I/O, rows examined /
returned / scored, result correctness (hash of the element ids) and a Wilcoxon
signed-rank test with effect size over 5 warm-up + 30 measured runs with
alternating order. `--request` takes the endpoint's own query string; `--as`,
`--agency` and `--email` set the viewer. Other options:
`--predicates=atomic|composite`, `--runs=N`, `--warmup=N`,
`--config=baseline|proposed`.

### The whole experiment (results for the paper)

    php demo/test/run_workload.php [--cache=warm|cold] [--paths=endpoint|direct] [--runs=30] [--cold-runs=30] [--only=Q1,Q4]

Runs every query in `demo/test/workload.json` (nine requests across the three
projects, covering low, medium and high ML predicate selectivity) under both
configurations, on two paths (through the endpoint, and the captured units
query on its own) and under two cache conditions (warm, and cold with MySQL
restarted before every measured execution). It writes to `demo/results/`:

| File | Contents |
|------|----------|
| `report.md` | Tables for Section IV: environment, dataset, model and generated predicates, workload with selectivity groups, then per condition execution time, records processed and correctness, CPU, memory and disk I/O, selectivity-group analysis, break-even of predicate generation, integration effort |
| `summary.csv` | One row per query, condition and metric: medians, p95, percentage change, Wilcoxon W+, z, p (exact up to 50 pairs), Holm-adjusted p and effect size |
| `measurements.csv` | One row per measured execution |
| `results.json` | Everything above plus the captured SQL |

The warm runs take under a minute. The cold runs restart the `case-study-db`
container once per measured execution (1,080 restarts, about 95 minutes, with
the defaults); use `--cache=warm` or a smaller `--cold-runs` for a quick pass.
Significance is decided on p values Holm-adjusted across every test of the run.
The server's CPU time and memory are read inside the container, so they are
reported as n/a when MySQL is not running in Docker (`MYSQL_CONTAINER` names
the container).

## Shell

    scripts/shell.sh [database]

## Regenerate the demo schema

    python3 anonymise.py <source dump> private/mapping.json demo/unitledger_schema.sql

The script strips dump metadata, renames identifiers from the private mapping,
regenerates constraint names and verifies structural counts and a denylist.

## Reset

    docker compose down -v
# case-study-optimizing-db-query-with-ml
