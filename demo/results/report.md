# Baseline vs ML-derived SQL predicates: experiment results

Run 2026-12-02T15:11:01+00:00 to 2026-12-02T16:54:37+00:00. Predicates: atomic. Warm cache: 5 warm-up + 30 measured executions per configuration. Cold cache: 30 measured executions per configuration, each after a MySQL restart. Order of the configurations alternated.

Statistics: Wilcoxon signed-rank test on the paired executions, exact p up to 50 non-zero differences and the normal approximation beyond. Every p in this report is Holm-adjusted across all 396 tests of the run (every condition, query and metric), and a difference is called significant when the adjusted p is below 0.05. The unadjusted p values are in summary.csv.

## Environment (III.F)

| item | value |
| --- | --- |
| MySQL | 8.4.13 (MySQL Community Server - GPL), Linux x86_64, container OS Oracle Linux Server 9.9 |
| InnoDB | buffer pool 128 MB, flush method O_DIRECT |
| Host | Linux 6.18.58.1-microsoft-standard-WSL2 x86_64; AMD Ryzen 7 6800HS with Radeon Graphics, 16 logical CPUs, 15.2 GB memory |
| Application | PHP 8.3.30, PDO MySQL (mysqlnd 8.3.30), server-side prepared statements |

## Dataset (III.B)

| table | records |
| --- | --- |
| items | 3000 |
| projects | 3 |
| stages | 13 |
| products | 14 |
| reservations | 0 |
| allocations | 0 |
| contract_upgrades | 0 |
| extras | 0 |

| project | type | levels | items |
| --- | --- | --- | --- |
| elm-street-village | townhouse | 4 | 1000 |
| harbourline-residences | apartment | 24 | 1000 |
| riverbend-estate | land | 1 | 1000 |

## Model and generated predicates (III.E)

Decision tree, target class 1, depth 4, 6 leaves, features price, level_order, total_area, price_m2, aspect_order.

```
if price <= 1200000
    if level_order <= 15
        if total_area <= 60
            if price_m2 <= 11000
                class 1  <- target
            else (price_m2 > 11000)
                class 0
        else (total_area > 60)
            if aspect_order <= 5
                class 1  <- target
            else (aspect_order > 5)
                class 0
    else (level_order > 15)
        class 0
else (price > 1200000)
    class 0
```

Step 1, root-to-leaf paths that end in the target class:

- P1: price <= 1200000 AND level_order <= 15 AND total_area <= 60 AND price_m2 <= 11000
- P2: price <= 1200000 AND level_order <= 15 AND total_area > 60 AND aspect_order <= 5

Step 2, range permitted for each feature across all target paths (a bound is kept only when every path has it):

- price: no lower bound, <= 1200000
- level_order: no lower bound, <= 15

Step 3, the predicate added to the units query (atomic):

```sql
units.price <= :ml0 AND units.level_order <= :ml1
```

Parameters: `{":ml0":1200000,":ml1":15}`

Validity over the full dataset: 3000 records, 1294 in the target class, the predicate allows 2052, wrongly excluded 0.

## Query workload (III.C)

Selectivity is the share of the candidate records (those the baseline query returns) that the model accepts, taken from an untimed reference run that applies the model to every candidate; the proposed result must equal that reference: low below 33.3%, high above 66.7%.

| query | description | project | request | viewer | candidates | accepted by model | selectivity | group | pass the predicate | filtered out |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | Apartment tower, full matrix | harbourline-residences | `isMatrix=true` | admin | 1000 | 279 | 27.9% | low | 423 | 57.7% |
| Q2 | Apartment tower, available stock | harbourline-residences | `filters=1&statusName=available` | admin | 573 | 170 | 29.7% | low | 242 | 57.8% |
| Q3 | Townhouses, larger bed configurations | elm-street-village | `filters=1&bedConfig=3 Bed + Study\|4 Bed Townhouse` | admin | 508 | 83 | 16.3% | low | 137 | 73.0% |
| Q4 | Townhouses, available stock, agent viewer | elm-street-village | `filters=1&statusName=available` | agent AG1 | 536 | 210 | 39.2% | medium | 334 | 37.7% |
| Q5 | Apartment tower, north to east aspects | harbourline-residences | `filters=1&aspect=N,NE,E` | admin | 388 | 179 | 46.1% | medium | 179 | 53.9% |
| Q6 | Land estate, full matrix | riverbend-estate | `isMatrix=true` | admin | 1000 | 612 | 61.2% | medium | 1000 | 0.0% |
| Q7 | Townhouses, smaller bed configurations, north to south aspects | elm-street-village | `filters=1&bedConfig=2 Bed Terrace\|3 Bed Townhouse&aspect=N,NE,E,SE,S` | admin | 320 | 320 | 100.0% | high | 320 | 0.0% |
| Q8 | Land estate, north to south aspects | riverbend-estate | `filters=1&aspect=N,NE,E,SE,S` | admin | 612 | 612 | 100.0% | high | 612 | 0.0% |
| Q9 | Apartment tower, compact apartments 50 to 90 m2, north to south aspects | harbourline-residences | `filters=1&unitTotalAreaList=50-90&aspect=N,NE,E,SE,S` | admin | 173 | 121 | 69.9% | high | 121 | 30.1% |

## Warm cache, endpoint path

Total processing time covers the units query, data transfer and hydration, ML scoring (proposed only), response building and JSON encoding. The baseline uses nothing from the model, so it returns every unit matching the request; the proposed configuration returns only the units the model accepts. n = 30 pairs per query; b = baseline, p = proposed; r = |z|/sqrt(n).

### Execution time

| query | group | query ms median b / p | change | p, effect size | query ms p95 b / p | total ms median b / p | change  | p, effect size  | total ms p95 b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | low | 11.252 / 6.168 | -45.2% | <0.001, r=0.87 | 12.980 / 6.816 | 27.974 / 15.323 | -45.2% | <0.001, r=0.87 | 31.525 / 16.327 |
| Q2 | low | 7.227 / 4.644 | -35.7% | <0.001, r=0.87 | 8.840 / 5.350 | 18.068 / 11.149 | -38.3% | <0.001, r=0.87 | 22.048 / 12.435 |
| Q3 | low | 5.211 / 4.573 | -12.2% | <0.001, r=0.86 | 5.848 / 5.024 | 15.303 / 9.634 | -37.0% | <0.001, r=0.87 | 16.635 / 10.754 |
| Q4 | medium | 7.035 / 5.484 | -22.0% | <0.001, r=0.87 | 8.230 / 6.804 | 17.788 / 13.163 | -26.0% | <0.001, r=0.87 | 20.861 / 15.353 |
| Q5 | medium | 6.070 / 4.576 | -24.6% | <0.001, r=0.87 | 7.194 / 5.280 | 14.691 / 10.535 | -28.3% | <0.001, r=0.87 | 18.057 / 12.190 |
| Q6 | medium | 11.276 / 11.070 | -1.8% | 1.000, r=0.00 | 13.068 / 13.378 | 28.419 / 27.672 | -2.6% | 1.000, r=0.20 | 32.416 / 32.062 |
| Q7 | high | 5.762 / 5.435 | -5.7% | 0.119, r=0.59 | 6.613 / 6.256 | 13.347 / 13.269 | -0.6% | 1.000, r=0.11 | 14.406 / 15.345 |
| Q8 | high | 7.689 / 7.697 | +0.1% | 1.000, r=0.16 | 9.649 / 9.269 | 19.380 / 19.283 | -0.5% | 1.000, r=0.11 | 23.377 / 22.598 |
| Q9 | high | 4.276 / 3.672 | -14.1% | <0.001, r=0.87 | 5.051 / 4.362 | 10.002 / 8.763 | -12.4% | <0.001, r=0.87 | 11.172 / 10.292 |

### Records processed and result correctness

| query | rows examined b / p | change | rows returned b / p | change  | records scored b / p | elements returned b / p | proposed matches reference |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 3000 / 1846 | -38.5% | 1000 / 423 | -57.7% | 0 / 423 | 1000 / 279 | yes |
| Q2 | 2146 / 1484 | -30.8% | 573 / 242 | -57.8% | 0 / 242 | 573 / 170 | yes |
| Q3 | 1030 / 1766 | +71.5% | 508 / 137 | -73.0% | 0 / 137 | 508 / 83 | yes |
| Q4 | 2072 / 1668 | -19.5% | 536 / 334 | -37.7% | 0 / 334 | 536 / 210 | yes |
| Q5 | 1776 / 1358 | -23.5% | 388 / 179 | -53.9% | 0 / 179 | 388 / 179 | yes |
| Q6 | 3000 / 3000 | +0.0% | 1000 / 1000 | +0.0% | 0 / 1000 | 1000 / 612 | yes |
| Q7 | 1963 / 1723 | -12.2% | 320 / 320 | +0.0% | 0 / 320 | 320 / 320 | yes |
| Q8 | 2224 / 2224 | +0.0% | 612 / 612 | +0.0% | 0 / 612 | 612 / 612 | yes |
| Q9 | 1346 / 1242 | -7.7% | 173 / 121 | -30.1% | 0 / 121 | 173 / 121 | yes |

### CPU

Statement CPU is the CPU time MySQL attributes to the units query; server CPU is everything the MySQL server consumed during the request; utilisation is CPU time as a share of the request's elapsed time (one core = 100%).

| query | statement CPU ms b / p | change | server CPU ms b / p | change  | p, effect size | server utilisation % b / p | application CPU ms b / p | change   | p, effect size  | application utilisation % b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 12.477 / 6.839 | -45.2% | 15.782 / 10.134 | -35.8% | <0.001, r=0.87 | 59.5 / 66.4 | 15.566 / 6.867 | -55.9% | <0.001, r=0.87 | 56.2 / 45.5 |
| Q2 | 8.014 / 5.149 | -35.8% | 11.236 / 8.172 | -27.3% | <0.001, r=0.87 | 62.1 / 73.9 | 9.014 / 4.104 | -54.5% | <0.001, r=0.87 | 50.1 / 37.0 |
| Q3 | 5.778 / 5.070 | -12.2% | 8.892 / 8.014 | -9.9% | <0.001, r=0.87 | 58.5 / 82.8 | 8.076 / 2.685 | -66.8% | <0.001, r=0.87 | 53.3 / 27.3 |
| Q4 | 7.800 / 6.080 | -22.1% | 11.137 / 9.114 | -18.2% | <0.001, r=0.86 | 61.9 / 69.6 | 8.924 / 5.596 | -37.3% | <0.001, r=0.87 | 50.1 / 41.8 |
| Q5 | 6.730 / 5.073 | -24.6% | 9.983 / 8.200 | -17.9% | <0.001, r=0.87 | 72.6 / 77.7 | 6.423 / 3.569 | -44.4% | <0.001, r=0.87 | 43.9 / 33.0 |
| Q6 | 12.504 / 12.276 | -1.8% | 16.079 / 15.796 | -1.8% | 1.000, r=0.06 | 56.1 / 57.2 | 16.172 / 15.544 | -3.9% | 1.000, r=0.40 | 56.7 / 55.6 |
| Q7 | 6.389 / 6.026 | -5.7% | 9.541 / 9.224 | -3.3% | 1.000, r=0.44 | 71.5 / 69.5 | 5.341 / 5.575 | +4.4% | 1.000, r=0.47 | 40.0 / 41.9 |
| Q8 | 8.527 / 8.535 | +0.1% | 12.009 / 11.876 | -1.1% | 1.000, r=0.06 | 62.1 / 65.9 | 9.750 / 9.890 | +1.4% | 1.000, r=0.39 | 50.1 / 51.3 |
| Q9 | 4.741 / 4.072 | -14.1% | 7.837 / 6.980 | -10.9% | <0.001, r=0.87 | 78.6 / 80.9 | 3.252 / 2.530 | -22.2% | <0.001, r=0.87 | 31.9 / 29.3 |

### Memory and disk I/O

Memory: peak memory of the units query inside MySQL, resident memory of the MySQL server process (average / peak over the runs) and PHP memory per request (average / peak). Disk I/O: InnoDB data read and written and pages read from disk, average per execution.

| query | statement memory kB b / p | change | server memory MB avg, peak b / p | application memory MB avg, peak b / p | change  | InnoDB read kB b / p | pages read from disk b / p | InnoDB written kB b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 6568 / 4516 | -31.2% | 479.4, 479.5 / 479.4, 479.5 | 5.81, 5.81 / 2.29, 2.29 | -60.6% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 21.3 |
| Q2 | 6565 / 2997 | -54.4% | 479.5, 479.5 / 479.5, 479.5 | 3.36, 3.36 / 1.35, 1.35 | -59.8% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q3 | 4517 / 3551 | -21.4% | 479.5, 479.5 / 479.5, 479.5 | 2.96, 2.96 / 0.81, 0.81 | -72.7% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q4 | 6565 / 4022 | -38.7% | 479.5, 479.5 / 479.5, 479.5 | 3.14, 3.14 / 1.80, 1.80 | -42.8% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q5 | 4516 / 3551 | -21.4% | 479.5, 479.5 / 479.5, 479.5 | 2.29, 2.29 / 1.09, 1.09 | -52.4% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q6 | 6568 / 6568 | +0.0% | 479.6, 479.6 / 479.6, 479.6 | 5.80, 5.81 / 5.28, 5.28 | -9.0% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q7 | 4576 / 4083 | -10.8% | 479.6, 479.6 / 479.6, 479.6 | 1.88, 1.88 / 1.89, 1.89 | +0.2% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q8 | 6566 / 6627 | +0.9% | 479.6, 479.6 / 479.6, 479.6 | 3.58, 3.58 / 3.59, 3.59 | +0.1% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q9 | 3551 / 2721 | -23.4% | 479.6, 479.6 / 479.6, 479.6 | 1.06, 1.06 / 0.75, 0.75 | -28.7% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |

### By ML predicate selectivity group

Median percentage change across the queries of each group, and how many queries changed significantly in total time.

| group | queries | query ms | total ms | rows examined | rows returned | statement CPU | server CPU | application CPU | faster / slower / no difference |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| low | Q1, Q2, Q3 | -35.7% | -38.3% | -30.8% | -57.8% | -35.8% | -27.3% | -55.9% | 3 / 0 / 0 |
| medium | Q4, Q5, Q6 | -22.0% | -26.0% | -19.5% | -37.7% | -22.1% | -17.9% | -37.3% | 2 / 0 / 1 |
| high | Q7, Q8, Q9 | -5.7% | -0.6% | -7.7% | +0.0% | -5.7% | -3.3% | +1.4% | 1 / 0 / 2 |

## Warm cache, direct SQL path

The captured units query executed and fetched on its own: total time is execute plus fetch, with no hydration or scoring. n = 30 pairs per query; b = baseline, p = proposed; r = |z|/sqrt(n).

### Execution time

| query | group | query ms median b / p | change | p, effect size | query ms p95 b / p | total ms median b / p | change  | p, effect size  | total ms p95 b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | low | 10.692 / 6.135 | -42.6% | <0.001, r=0.87 | 12.198 / 7.117 | 14.542 / 8.033 | -44.8% | <0.001, r=0.87 | 16.466 / 9.114 |
| Q2 | low | 7.291 / 4.690 | -35.7% | <0.001, r=0.87 | 9.457 / 6.137 | 9.762 / 6.105 | -37.5% | <0.001, r=0.87 | 11.952 / 7.646 |
| Q3 | low | 5.138 / 4.580 | -10.9% | <0.001, r=0.85 | 6.327 / 5.278 | 7.281 / 5.572 | -23.5% | <0.001, r=0.87 | 8.385 / 6.402 |
| Q4 | medium | 6.870 / 5.318 | -22.6% | <0.001, r=0.87 | 8.260 / 5.979 | 9.112 / 7.109 | -22.0% | <0.001, r=0.87 | 10.825 / 7.755 |
| Q5 | medium | 6.171 / 4.647 | -24.7% | <0.001, r=0.87 | 6.960 / 4.927 | 8.110 / 5.960 | -26.5% | <0.001, r=0.87 | 8.889 / 6.325 |
| Q6 | medium | 11.121 / 10.956 | -1.5% | 1.000, r=0.22 | 13.289 / 12.485 | 14.882 / 14.727 | -1.0% | 1.000, r=0.10 | 17.955 / 16.426 |
| Q7 | high | 6.179 / 5.664 | -8.3% | <0.001, r=0.85 | 6.521 / 6.295 | 7.887 / 7.390 | -6.3% | <0.001, r=0.78 | 8.338 / 8.232 |
| Q8 | high | 7.579 / 7.522 | -0.7% | 1.000, r=0.04 | 8.671 / 9.039 | 10.038 / 9.931 | -1.1% | 1.000, r=0.04 | 11.170 / 11.617 |
| Q9 | high | 4.368 / 3.672 | -15.9% | <0.001, r=0.87 | 5.592 / 4.834 | 5.557 / 4.747 | -14.6% | <0.001, r=0.87 | 7.279 / 6.155 |

### Records processed

| query | rows examined b / p | change | rows returned b / p | change  |
| --- | --- | --- | --- | --- |
| Q1 | 3000 / 1846 | -38.5% | 1000 / 423 | -57.7% |
| Q2 | 2146 / 1484 | -30.8% | 573 / 242 | -57.8% |
| Q3 | 1030 / 1766 | +71.5% | 508 / 137 | -73.0% |
| Q4 | 2072 / 1668 | -19.5% | 536 / 334 | -37.7% |
| Q5 | 1776 / 1358 | -23.5% | 388 / 179 | -53.9% |
| Q6 | 3000 / 3000 | +0.0% | 1000 / 1000 | +0.0% |
| Q7 | 1963 / 1723 | -12.2% | 320 / 320 | +0.0% |
| Q8 | 2224 / 2224 | +0.0% | 612 / 612 | +0.0% |
| Q9 | 1346 / 1242 | -7.7% | 173 / 121 | -30.1% |

### CPU

Statement CPU is the CPU time MySQL attributes to the units query; server CPU is everything the MySQL server consumed during the request; utilisation is CPU time as a share of the request's elapsed time (one core = 100%).

| query | statement CPU ms b / p | change | server CPU ms b / p | change  | p, effect size | server utilisation % b / p | application CPU ms b / p | change   | p, effect size  | application utilisation % b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 11.856 / 6.803 | -42.6% | 12.322 / 7.278 | -40.9% | <0.001, r=0.87 | 86.1 / 90.4 | 4.201 / 1.980 | -52.9% | <0.001, r=0.87 | 29.1 / 24.1 |
| Q2 | 8.083 / 5.199 | -35.7% | 8.530 / 5.606 | -34.3% | <0.001, r=0.87 | 88.5 / 93.0 | 2.607 / 1.308 | -49.8% | <0.001, r=0.87 | 26.4 / 20.6 |
| Q3 | 5.697 / 5.004 | -12.2% | 6.127 / 5.405 | -11.8% | <0.001, r=0.87 | 84.5 / 97.3 | 2.231 / 0.854 | -61.7% | <0.001, r=0.87 | 30.3 / 15.0 |
| Q4 | 7.618 / 5.897 | -22.6% | 8.097 / 6.323 | -21.9% | <0.001, r=0.77 | 91.1 / 95.5 | 2.475 / 1.718 | -30.6% | <0.001, r=0.87 | 26.4 / 23.8 |
| Q5 | 6.843 / 5.152 | -24.7% | 7.293 / 5.562 | -23.7% | <0.001, r=0.87 | 90.0 / 95.0 | 1.948 / 1.082 | -44.4% | <0.001, r=0.87 | 24.0 / 18.1 |
| Q6 | 12.332 / 12.149 | -1.5% | 12.852 / 12.617 | -1.8% | 1.000, r=0.14 | 86.3 / 85.9 | 4.300 / 4.369 | +1.6% | 1.000, r=0.05 | 29.2 / 29.6 |
| Q7 | 6.851 / 6.275 | -8.4% | 7.324 / 6.748 | -7.9% | <0.001, r=0.82 | 92.7 / 91.2 | 1.672 / 1.736 | +3.8% | 1.000, r=0.30 | 21.3 / 23.3 |
| Q8 | 8.404 / 8.342 | -0.7% | 8.845 / 8.766 | -0.9% | 1.000, r=0.01 | 88.8 / 88.6 | 2.639 / 2.623 | -0.6% | 1.000, r=0.00 | 26.2 / 26.5 |
| Q9 | 4.842 / 4.071 | -15.9% | 5.251 / 4.513 | -14.1% | <0.001, r=0.87 | 103.9 / 97.0 | 1.034 / 0.829 | -19.8% | <0.001, r=0.84 | 18.3 / 17.1 |

### Memory and disk I/O

Memory: peak memory of the units query inside MySQL, resident memory of the MySQL server process (average / peak over the runs) and PHP memory per request (average / peak). Disk I/O: InnoDB data read and written and pages read from disk, average per execution.

| query | statement memory kB b / p | change | server memory MB avg, peak b / p | application memory MB avg, peak b / p | change  | InnoDB read kB b / p | pages read from disk b / p | InnoDB written kB b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 6589 / 4536 | -31.2% | 479.6, 479.6 / 479.6, 479.6 | 3.72, 3.72 / 1.64, 1.64 | -55.8% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q2 | 6585 / 3017 | -54.2% | 479.6, 479.6 / 479.6, 479.6 | 2.20, 2.20 / 0.98, 0.98 | -55.3% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q3 | 4537 / 3571 | -21.3% | 479.6, 479.6 / 479.6, 479.6 | 1.94, 1.94 / 0.60, 0.60 | -69.1% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q4 | 6585 / 4042 | -38.6% | 479.6, 479.6 / 479.6, 479.6 | 2.06, 2.06 / 1.31, 1.31 | -36.2% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q5 | 4536 / 3571 | -21.3% | 479.6, 479.6 / 479.6, 479.6 | 1.52, 1.52 / 0.75, 0.75 | -50.6% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q6 | 6589 / 6589 | +0.0% | 479.6, 479.6 / 479.6, 479.6 | 3.77, 3.77 / 3.77, 3.77 | +0.0% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q7 | 4596 / 4103 | -10.7% | 479.6, 479.6 / 479.6, 479.6 | 1.27, 1.27 / 1.27, 1.27 | +0.0% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q8 | 6586 / 6647 | +0.9% | 479.6, 479.6 / 479.6, 479.6 | 2.35, 2.35 / 2.35, 2.35 | +0.0% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |
| Q9 | 3571 / 2717 | -23.9% | 479.6, 479.6 / 479.6, 479.6 | 0.73, 0.73 / 0.54, 0.54 | -25.7% | 0.0 / 0.0 | 0.0 / 0.0 | 0.0 / 0.0 |

### By ML predicate selectivity group

Median percentage change across the queries of each group, and how many queries changed significantly in total time.

| group | queries | query ms | total ms | rows examined | rows returned | statement CPU | server CPU | application CPU | faster / slower / no difference |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| low | Q1, Q2, Q3 | -35.7% | -37.5% | -30.8% | -57.8% | -35.7% | -34.3% | -52.9% | 3 / 0 / 0 |
| medium | Q4, Q5, Q6 | -22.6% | -22.0% | -19.5% | -37.7% | -22.6% | -21.9% | -30.6% | 2 / 0 / 1 |
| high | Q7, Q8, Q9 | -8.3% | -6.3% | -7.7% | +0.0% | -8.4% | -7.9% | -0.6% | 2 / 0 / 1 |

## Cold cache, endpoint path

Total processing time covers the units query, data transfer and hydration, ML scoring (proposed only), response building and JSON encoding. The baseline uses nothing from the model, so it returns every unit matching the request; the proposed configuration returns only the units the model accepts. Each execution is the first statement after a MySQL restart with an empty buffer pool, so it includes opening the tables and reading their pages from disk, and the server CPU figure includes MySQL's own start-up work. n = 30 pairs per query; b = baseline, p = proposed; r = |z|/sqrt(n).

### Execution time

| query | group | query ms median b / p | change | p, effect size | query ms p95 b / p | total ms median b / p | change  | p, effect size  | total ms p95 b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | low | 37.145 / 30.852 | -16.9% | <0.001, r=0.86 | 44.869 / 38.956 | 76.152 / 58.912 | -22.6% | <0.001, r=0.87 | 91.680 / 74.712 |
| Q2 | low | 30.885 / 27.196 | -11.9% | <0.001, r=0.86 | 38.842 / 31.404 | 59.780 / 51.032 | -14.6% | <0.001, r=0.87 | 77.537 / 57.660 |
| Q3 | low | 30.649 / 27.882 | -9.0% | 0.668, r=0.51 | 39.726 / 37.286 | 59.164 / 51.130 | -13.6% | 0.109, r=0.60 | 81.004 / 68.103 |
| Q4 | medium | 30.073 / 28.128 | -6.5% | 0.233, r=0.56 | 35.211 / 32.808 | 58.137 / 53.209 | -8.5% | 0.341, r=0.54 | 66.141 / 63.036 |
| Q5 | medium | 28.922 / 27.730 | -4.1% | 1.000, r=0.43 | 33.433 / 32.593 | 54.487 / 51.587 | -5.3% | 0.047, r=0.63 | 63.447 / 58.693 |
| Q6 | medium | 36.276 / 36.510 | +0.6% | 1.000, r=0.02 | 45.286 / 42.406 | 72.727 / 70.370 | -3.2% | 1.000, r=0.12 | 85.940 / 83.126 |
| Q7 | high | 29.597 / 28.414 | -4.0% | 1.000, r=0.30 | 32.626 / 32.304 | 55.463 / 53.605 | -3.3% | 1.000, r=0.26 | 61.119 / 61.071 |
| Q8 | high | 31.384 / 30.147 | -3.9% | 1.000, r=0.21 | 35.396 / 37.106 | 60.268 / 59.596 | -1.1% | 1.000, r=0.01 | 67.014 / 73.165 |
| Q9 | high | 26.686 / 24.463 | -8.3% | <0.001, r=0.76 | 30.840 / 27.391 | 51.852 / 46.273 | -10.8% | 0.008, r=0.69 | 58.726 / 53.497 |

### Records processed and result correctness

| query | rows examined b / p | change | rows returned b / p | change  | records scored b / p | elements returned b / p | proposed matches reference |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 5000 / 3846 | -23.1% | 1000 / 423 | -57.7% | 0 / 423 | 1000 / 279 | yes |
| Q2 | 4146 / 3484 | -16.0% | 573 / 242 | -57.8% | 0 / 242 | 573 / 170 | yes |
| Q3 | 3522 / 3151 | -10.5% | 508 / 137 | -73.0% | 0 / 137 | 508 / 83 | yes |
| Q4 | 4072 / 3668 | -9.9% | 536 / 334 | -37.7% | 0 / 334 | 536 / 210 | yes |
| Q5 | 3776 / 3358 | -11.1% | 388 / 179 | -53.9% | 0 / 179 | 388 / 179 | yes |
| Q6 | 5000 / 5000 | +0.0% | 1000 / 1000 | +0.0% | 0 / 1000 | 1000 / 612 | yes |
| Q7 | 3334 / 3723 | +11.7% | 320 / 320 | +0.0% | 0 / 320 | 320 / 320 | yes |
| Q8 | 4224 / 4224 | +0.0% | 612 / 612 | +0.0% | 0 / 612 | 612 / 612 | yes |
| Q9 | 3346 / 3242 | -3.1% | 173 / 121 | -30.1% | 0 / 121 | 173 / 121 | yes |

### CPU

Statement CPU is the CPU time MySQL attributes to the units query; server CPU is everything the MySQL server consumed during the request; utilisation is CPU time as a share of the request's elapsed time (one core = 100%).

| query | statement CPU ms b / p | change | server CPU ms b / p | change  | p, effect size | server utilisation % b / p | application CPU ms b / p | change   | p, effect size  | application utilisation % b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 21.243 / 14.354 | -32.4% | 46.237 / 37.490 | -18.9% | <0.001, r=0.85 | 61.0 / 63.3 | 17.221 / 7.343 | -57.4% | <0.001, r=0.87 | 22.9 / 12.6 |
| Q2 | 14.972 / 10.863 | -27.4% | 36.094 / 31.863 | -11.7% | <0.001, r=0.80 | 61.0 / 62.5 | 9.508 / 4.325 | -54.5% | <0.001, r=0.87 | 16.0 / 8.5 |
| Q3 | 14.854 / 11.105 | -25.2% | 36.768 / 32.903 | -10.5% | 0.216, r=0.57 | 62.9 / 64.1 | 8.477 / 2.966 | -65.0% | <0.001, r=0.87 | 14.7 / 5.6 |
| Q4 | 14.514 / 12.170 | -16.2% | 35.922 / 33.261 | -7.4% | 1.000, r=0.33 | 61.2 / 63.2 | 9.104 / 5.877 | -35.4% | <0.001, r=0.87 | 15.9 / 11.0 |
| Q5 | 13.199 / 10.891 | -17.5% | 34.428 / 32.960 | -4.3% | 1.000, r=0.47 | 63.1 / 64.0 | 6.574 / 3.702 | -43.7% | <0.001, r=0.87 | 11.8 / 7.2 |
| Q6 | 20.868 / 20.769 | -0.5% | 44.382 / 42.666 | -3.9% | 1.000, r=0.04 | 60.6 / 61.1 | 16.064 / 15.614 | -2.8% | 1.000, r=0.11 | 22.6 / 22.5 |
| Q7 | 13.195 / 12.335 | -6.5% | 35.356 / 32.686 | -7.6% | 1.000, r=0.48 | 63.4 / 61.7 | 5.659 / 5.793 | +2.4% | 1.000, r=0.29 | 10.3 / 10.8 |
| Q8 | 16.161 / 15.191 | -6.0% | 37.790 / 36.249 | -4.1% | 1.000, r=0.15 | 61.9 / 60.7 | 9.942 / 10.666 | +7.3% | 1.000, r=0.45 | 16.6 / 17.5 |
| Q9 | 10.707 / 8.623 | -19.5% | 32.038 / 29.331 | -8.4% | 0.019, r=0.66 | 63.6 / 63.1 | 3.349 / 2.702 | -19.3% | <0.001, r=0.87 | 6.8 / 5.8 |

### Memory and disk I/O

Memory: peak memory of the units query inside MySQL, resident memory of the MySQL server process (average / peak over the runs) and PHP memory per request (average / peak). Disk I/O: InnoDB data read and written and pages read from disk, average per execution.

| query | statement memory kB b / p | change | server memory MB avg, peak b / p | application memory MB avg, peak b / p | change  | InnoDB read kB b / p | pages read from disk b / p | InnoDB written kB b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 6290 / 4237 | -32.6% | 473.0, 473.3 / 471.0, 471.9 | 5.81, 5.81 / 2.29, 2.29 | -60.6% | 1820.8 / 1824.0 | 113.8 / 114.0 | 0.4 / 0.3 |
| Q2 | 6287 / 2718 | -56.8% | 471.5, 471.7 / 469.8, 470.0 | 3.36, 3.36 / 1.35, 1.35 | -59.8% | 1820.3 / 1817.1 | 113.8 / 113.6 | 0.3 / 0.3 |
| Q3 | 4564 / 3598 | -21.2% | 471.5, 471.8 / 470.2, 470.8 | 2.96, 2.96 / 0.81, 0.81 | -72.7% | 1789.9 / 1791.5 | 111.9 / 112.0 | 0.3 / 0.3 |
| Q4 | 6286 / 3743 | -40.5% | 471.4, 471.6 / 470.2, 470.3 | 3.14, 3.14 / 1.80, 1.80 | -42.8% | 1789.9 / 1790.4 | 111.9 / 111.9 | 0.3 / 0.3 |
| Q5 | 4237 / 3273 | -22.8% | 470.9, 471.1 / 470.2, 470.4 | 2.29, 2.29 / 1.09, 1.09 | -52.4% | 1823.5 / 1820.8 | 114.0 / 113.8 | 0.2 / 0.2 |
| Q6 | 6290 / 6290 | +0.0% | 473.1, 473.3 / 473.1, 473.3 | 5.80, 5.81 / 5.28, 5.28 | -9.0% | 1787.7 / 1787.7 | 111.7 / 111.7 | 0.3 / 0.2 |
| Q7 | 4623 / 3804 | -17.7% | 471.0, 471.1 / 470.2, 470.3 | 1.88, 1.89 / 1.89, 1.89 | +0.2% | 1790.4 / 1790.4 | 111.9 / 111.9 | 0.3 / 0.2 |
| Q8 | 6287 / 6348 | +1.0% | 471.6, 471.8 / 471.8, 471.9 | 3.58, 3.58 / 3.59, 3.59 | +0.1% | 1788.8 / 1790.9 | 111.8 / 111.9 | 0.3 / 0.3 |
| Q9 | 3273 / 1383 | -57.7% | 470.2, 470.4 / 468.8, 469.0 | 1.06, 1.06 / 0.75, 0.75 | -28.7% | 1821.3 / 1820.8 | 113.8 / 113.8 | 0.3 / 0.3 |

### By ML predicate selectivity group

Median percentage change across the queries of each group, and how many queries changed significantly in total time.

| group | queries | query ms | total ms | rows examined | rows returned | statement CPU | server CPU | application CPU | faster / slower / no difference |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| low | Q1, Q2, Q3 | -11.9% | -14.6% | -16.0% | -57.8% | -27.4% | -11.7% | -57.4% | 2 / 0 / 1 |
| medium | Q4, Q5, Q6 | -4.1% | -5.3% | -9.9% | -37.7% | -16.2% | -4.3% | -35.4% | 1 / 0 / 2 |
| high | Q7, Q8, Q9 | -4.0% | -3.3% | +0.0% | +0.0% | -6.5% | -7.6% | +2.4% | 1 / 0 / 2 |

## Cold cache, direct SQL path

The captured units query executed and fetched on its own: total time is execute plus fetch, with no hydration or scoring. Each execution is the first statement after a MySQL restart with an empty buffer pool, so it includes opening the tables and reading their pages from disk, and the server CPU figure includes MySQL's own start-up work. n = 30 pairs per query; b = baseline, p = proposed; r = |z|/sqrt(n).

### Execution time

| query | group | query ms median b / p | change | p, effect size | query ms p95 b / p | total ms median b / p | change  | p, effect size  | total ms p95 b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | low | 35.583 / 29.480 | -17.2% | <0.001, r=0.87 | 39.802 / 31.976 | 57.395 / 47.823 | -16.7% | <0.001, r=0.87 | 64.035 / 52.041 |
| Q2 | low | 30.528 / 27.316 | -10.5% | <0.001, r=0.85 | 32.695 / 30.098 | 50.242 / 45.440 | -9.6% | 0.004, r=0.72 | 55.743 / 50.335 |
| Q3 | low | 30.535 / 27.423 | -10.2% | 0.017, r=0.67 | 38.993 / 33.672 | 51.576 / 46.629 | -9.6% | 0.252, r=0.56 | 63.783 / 57.144 |
| Q4 | medium | 29.996 / 28.236 | -5.9% | 1.000, r=0.42 | 36.358 / 32.412 | 50.045 / 47.682 | -4.7% | 1.000, r=0.34 | 58.472 / 54.870 |
| Q5 | medium | 28.362 / 26.288 | -7.3% | 0.272, r=0.55 | 31.385 / 45.053 | 46.906 / 44.203 | -5.8% | 1.000, r=0.41 | 50.601 / 55.086 |
| Q6 | medium | 34.911 / 34.161 | -2.1% | 1.000, r=0.22 | 40.309 / 39.314 | 54.997 / 54.780 | -0.4% | 1.000, r=0.08 | 64.200 / 61.144 |
| Q7 | high | 28.134 / 27.609 | -1.9% | 1.000, r=0.24 | 35.120 / 33.471 | 46.906 / 46.858 | -0.1% | 1.000, r=0.04 | 55.520 / 58.356 |
| Q8 | high | 30.466 / 30.664 | +0.7% | 1.000, r=0.02 | 35.639 / 33.317 | 50.620 / 49.986 | -1.3% | 1.000, r=0.14 | 56.405 / 56.128 |
| Q9 | high | 26.223 / 24.596 | -6.2% | 0.031, r=0.64 | 31.549 / 27.656 | 44.007 / 42.429 | -3.6% | 1.000, r=0.42 | 52.612 / 48.317 |

### Records processed

| query | rows examined b / p | change | rows returned b / p | change  |
| --- | --- | --- | --- | --- |
| Q1 | 5000 / 3846 | -23.1% | 1000 / 423 | -57.7% |
| Q2 | 4146 / 3484 | -16.0% | 573 / 242 | -57.8% |
| Q3 | 3522 / 3151 | -10.5% | 508 / 137 | -73.0% |
| Q4 | 4072 / 3668 | -9.9% | 536 / 334 | -37.7% |
| Q5 | 3776 / 3358 | -11.1% | 388 / 179 | -53.9% |
| Q6 | 5000 / 5000 | +0.0% | 1000 / 1000 | +0.0% |
| Q7 | 3334 / 3723 | +11.7% | 320 / 320 | +0.0% |
| Q8 | 4224 / 4224 | +0.0% | 612 / 612 | +0.0% |
| Q9 | 3346 / 3242 | -3.1% | 173 / 121 | -30.1% |

### CPU

Statement CPU is the CPU time MySQL attributes to the units query; server CPU is everything the MySQL server consumed during the request; utilisation is CPU time as a share of the request's elapsed time (one core = 100%).

| query | statement CPU ms b / p | change | server CPU ms b / p | change  | p, effect size | server utilisation % b / p | application CPU ms b / p | change   | p, effect size  | application utilisation % b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 20.903 / 13.220 | -36.8% | 40.311 / 30.878 | -23.4% | <0.001, r=0.87 | 68.9 / 65.1 | 4.456 / 2.121 | -52.4% | <0.001, r=0.87 | 7.8 / 4.5 |
| Q2 | 14.825 / 10.937 | -26.2% | 32.957 / 28.769 | -12.7% | <0.001, r=0.79 | 65.9 / 63.9 | 2.750 / 1.471 | -46.5% | <0.001, r=0.87 | 5.5 / 3.3 |
| Q3 | 15.154 / 11.232 | -25.9% | 34.468 / 29.901 | -13.3% | 0.005, r=0.71 | 67.6 / 63.9 | 2.543 / 1.087 | -57.3% | <0.001, r=0.87 | 5.0 / 2.2 |
| Q4 | 14.435 / 12.260 | -15.1% | 32.669 / 31.063 | -4.9% | 1.000, r=0.31 | 66.4 / 65.3 | 2.623 / 1.907 | -27.3% | <0.001, r=0.87 | 5.3 / 4.1 |
| Q5 | 12.463 / 10.620 | -14.8% | 30.224 / 28.404 | -6.0% | 1.000, r=0.48 | 65.1 / 63.7 | 2.037 / 1.228 | -39.7% | <0.001, r=0.87 | 4.4 / 2.7 |
| Q6 | 19.741 / 19.204 | -2.7% | 37.300 / 37.139 | -0.4% | 1.000, r=0.13 | 68.3 / 68.1 | 4.386 / 4.293 | -2.1% | 1.000, r=0.25 | 8.0 / 7.9 |
| Q7 | 12.493 / 11.811 | -5.5% | 30.566 / 29.762 | -2.6% | 1.000, r=0.25 | 65.1 / 62.7 | 1.795 / 1.774 | -1.2% | 1.000, r=0.12 | 3.8 / 3.7 |
| Q8 | 15.233 / 15.170 | -0.4% | 33.371 / 33.157 | -0.6% | 1.000, r=0.16 | 66.7 / 66.6 | 2.905 / 2.923 | +0.7% | 1.000, r=0.14 | 5.7 / 5.9 |
| Q9 | 10.264 / 8.238 | -19.7% | 27.676 / 26.050 | -5.9% | <0.001, r=0.81 | 62.7 / 60.4 | 1.177 / 1.014 | -13.9% | <0.001, r=0.80 | 2.7 / 2.4 |

### Memory and disk I/O

Memory: peak memory of the units query inside MySQL, resident memory of the MySQL server process (average / peak over the runs) and PHP memory per request (average / peak). Disk I/O: InnoDB data read and written and pages read from disk, average per execution.

| query | statement memory kB b / p | change | server memory MB avg, peak b / p | application memory MB avg, peak b / p | change  | InnoDB read kB b / p | pages read from disk b / p | InnoDB written kB b / p |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Q1 | 6290 / 4237 | -32.6% | 473.0, 473.2 / 470.8, 471.0 | 3.72, 3.72 / 1.64, 1.64 | -55.8% | 1821.3 / 1820.3 | 113.8 / 113.8 | 0.4 / 0.3 |
| Q2 | 6287 / 2718 | -56.8% | 471.4, 471.5 / 469.7, 469.8 | 2.20, 2.20 / 0.98, 0.98 | -55.3% | 1819.7 / 1819.7 | 113.7 / 113.7 | 0.3 / 0.3 |
| Q3 | 4564 / 3598 | -21.2% | 471.4, 471.6 / 470.1, 470.3 | 1.94, 1.94 / 0.60, 0.60 | -69.1% | 1787.7 / 1788.3 | 111.7 / 111.8 | 0.3 / 0.3 |
| Q4 | 6286 / 3743 | -40.5% | 471.2, 471.4 / 470.0, 470.2 | 2.06, 2.06 / 1.31, 1.31 | -36.2% | 1792.0 / 1788.3 | 112.0 / 111.8 | 0.2 / 0.3 |
| Q5 | 4237 / 3273 | -22.8% | 470.8, 470.9 / 470.0, 470.2 | 1.52, 1.52 / 0.75, 0.75 | -50.6% | 1819.2 / 1822.4 | 113.7 / 113.9 | 0.3 / 0.3 |
| Q6 | 6290 / 6290 | +0.0% | 473.0, 473.1 / 472.9, 473.1 | 3.77, 3.77 / 3.77, 3.77 | +0.0% | 1787.7 / 1786.7 | 111.7 / 111.7 | 0.3 / 0.3 |
| Q7 | 4623 / 3804 | -17.7% | 470.8, 471.0 / 470.1, 470.2 | 1.27, 1.27 / 1.27, 1.27 | +0.0% | 1790.4 / 1786.7 | 111.9 / 111.7 | 0.3 / 0.3 |
| Q8 | 6287 / 6348 | +1.0% | 471.6, 471.8 / 471.6, 471.8 | 2.35, 2.35 / 2.35, 2.35 | +0.0% | 1788.8 / 1785.1 | 111.8 / 111.6 | 0.3 / 0.2 |
| Q9 | 3273 / 1383 | -57.7% | 470.1, 470.2 / 468.7, 468.9 | 0.73, 0.73 / 0.54, 0.54 | -25.7% | 1820.3 / 1820.3 | 113.8 / 113.8 | 0.2 / 0.3 |

### By ML predicate selectivity group

Median percentage change across the queries of each group, and how many queries changed significantly in total time.

| group | queries | query ms | total ms | rows examined | rows returned | statement CPU | server CPU | application CPU | faster / slower / no difference |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| low | Q1, Q2, Q3 | -10.5% | -9.6% | -16.0% | -57.8% | -26.2% | -13.3% | -52.4% | 2 / 0 / 1 |
| medium | Q4, Q5, Q6 | -5.9% | -4.7% | -9.9% | -37.7% | -14.8% | -4.9% | -27.3% | 0 / 0 / 3 |
| high | Q7, Q8, Q9 | -1.9% | -1.3% | +0.0% | +0.0% | -5.5% | -2.6% | -1.2% | 0 / 0 / 3 |

## Cost of predicate generation against the per-query saving (III.I)

One-off cost per trained model: loading the model 0.009 ms + generating the predicates 0.003 ms = 0.013 ms. The validity check over the full dataset adds 46.7 ms (46.8 ms in total). The saving is the difference in median total processing time (warm cache, endpoint path).

| query | saving per execution ms | significant | executions to repay generation | including the validity check |
| --- | --- | --- | --- | --- |
| Q1 | 12.651 | yes | 1 | 4 |
| Q2 | 6.919 | yes | 1 | 7 |
| Q3 | 5.669 | yes | 1 | 9 |
| Q4 | 4.625 | yes | 1 | 11 |
| Q5 | 4.156 | yes | 1 | 12 |
| Q6 | 0.747 | no | never | never |
| Q7 | 0.078 | no | never | never |
| Q8 | 0.097 | no | never | never |
| Q9 | 1.239 | yes | 1 | 38 |

## Integration effort (III.G)

| item | value |
| --- | --- |
| Schema and index changes | 0 (20 tables, 393 columns, 79 indexes; definitions identical before and after the run) |
| MySQL optimizer changes | 0 |
| Model evaluation | 18 lines in demo/test/ml.php (mlModel 6, mlPredict 8, mlAccepts 4) |
| Predicate generator | 64 lines in demo/test/ml.php (mlTargetPaths 10, mlAtomicBounds 24, mlPredicates 30) |
| Endpoint query path | 10 code lines in demo/test/matrix-endpoint.php refer to the model or its predicates (lines 36, 180, 181, 183, 194, 197, 277, 314, 315, 316) |
| Files touched | 2 |

## Units query of Q1 under each configuration

Baseline:

```sql
SELECT units.*, reservations.*, allocations.*, product.*, extras.*
  FROM items units
  LEFT JOIN contract_upgrades contract_upgrade ON units.id = contract_upgrade.item_id
  LEFT JOIN reservations reservations          ON units.id = reservations.item_id
  LEFT JOIN allocations allocations            ON units.id = allocations.item_id
  LEFT JOIN products product                   ON units.product_id = product.id
  LEFT JOIN extras extras                      ON units.id = extras.item_id
  WHERE units.project_id = :project
    AND units.discr IN ('unit')
  ORDER BY units.stock_id_order ASC
```

Proposed:

```sql
SELECT units.*, reservations.*, allocations.*, product.*, extras.*
  FROM items units
  LEFT JOIN contract_upgrades contract_upgrade ON units.id = contract_upgrade.item_id
  LEFT JOIN reservations reservations          ON units.id = reservations.item_id
  LEFT JOIN allocations allocations            ON units.id = allocations.item_id
  LEFT JOIN products product                   ON units.product_id = product.id
  LEFT JOIN extras extras                      ON units.id = extras.item_id
  WHERE units.project_id = :project
    AND units.discr IN ('unit')
    AND units.price <= :ml0 AND units.level_order <= :ml1
  ORDER BY units.stock_id_order ASC
```

Parameters: `{":project":"12b73074-e3a6-5c1b-89e4-ad53e47c944b",":ml0":1200000,":ml1":15}`
