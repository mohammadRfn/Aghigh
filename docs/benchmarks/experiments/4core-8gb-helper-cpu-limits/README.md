# Per-service CPU limits on a 4-CPU WSL2 (spike scenario at a constant rate)

**This is an experiment, not a baseline.** It is kept out of the `docs/benchmarks/` root on purpose: it is the same laptop
as the official series, but WSL2 was limited to 4 CPUs and 8 GB (`.wslconfig`: `processors=4`, `memory=8GB`), the rates are
far above the ones the `spike` thresholds were calibrated for, and almost every run ends with `verdict.passed=false`. That is
expected, not a malfunction: a stress run is supposed to cross thresholds that describe the baseline load. The verdict of
every run is kept in its file and counted in the table.

## Setup

- Scenario: `k6-spike` with `SPIKE_FACTOR=1`, so the arrival rate is constant for the whole run (warm-up, baseline, spike
  and recovery windows at the same rate). 20 % of the iterations place an order. `MAX_VUS=400`, `USERS=400`, 500 seeded
  users, `make loadtest-reset` before every run, a cooldown of 60 s between runs (90 s in the last configuration).
- k6 ran on the same laptop and shared the 4 CPUs. Its own CPU limit is not recorded in the result files.
- Series were run with `CONTINUE_ON_FAIL=1 make k6-repeat ...` (see `loadtests/README.md`) because the thresholds fail.
- The configurations were applied one after the other and each kept the previous changes: this is a sequence, not a
  controlled A/B of single variables. Their values are read from the result files (`host.compose_limits`,
  `host.versions.octane_workers`) and printed below, in the order they were run.
- In every configuration the sum of the `cpus` limits is larger than the CPUs WSL2 had. A limit is a ceiling, not a
  reservation, so the services compete for CPU.

## Results

The tables are the output of `python3 report.py` (this directory); every value comes from the result files here.

### Configurations (read from `host` of the result files)

| Config | Logical CPUs | Memory seen by WSL2 (GiB) | Octane workers | app CPU | postgres CPU | horizon CPU | redis CPU | traefik CPU | pgbouncer CPU |
|---|---|---|---|---|---|---|---|---|---|
| A | 4 | 7.8 | 2 | 1.25 | 0.75 | 0.5 | 0.25 | 0.25 | 0.25 |
| B | 4 | 7.8 | 3 | 2 | 0.75 | 0.5 | 0.25 | 0.25 | 0.25 |
| C | 4 | 7.8 | 3 | 2 | 1.5 | 1 | 0.25 | 0.25 | 0.25 |
| D | 4 | 7.8 | 3 | 2 | 1.5 | 1 | 1 | 1 | 0.5 |

`redis CPU` is the limit of `redis-queue` (`redis-cache` uses the same variable `REDIS_CPUS`).

### Results per rate and configuration

| Rate (it/s) | Config | Runs | Completed it/s, median (min–max) | Dropped iterations %, median (min–max) | p95 baseline phase (ms) | p95 spike peak window (ms) | 5xx total | Runs where the queue did not drain | Runs with invariant violations | Runs with verdict.passed |
|---|---|---|---|---|---|---|---|---|---|---|
| 50 | B | 2 | 49.9 (49.9–50.0) | 0.1 (0.0–0.2) | 1094 (394–1794) | 695 (87–1304) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 70 | B | 2 | 69.5 (69.4–69.6) | 0.8 (0.6–0.9) | 1454 (1205–1703) | 177 (161–193) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 70 | C | 2 | 69.0 (68.8–69.1) | 1.5 (1.3–1.7) | 3134 (2738–3529) | 1763 (120–3407) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 100 | A | 2 | 98.1 (98.1–98.2) | 1.9 (1.8–1.9) | 2999 (2165–3834) | 4437 (3942–4932) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 100 | B | 2 | 98.7 (98.5–98.9) | 1.3 (1.1–1.5) | 3038 (1711–4364) | 1393 (155–2632) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 100 | C | 2 | 97.4 (96.8–98.1) | 2.5 (1.9–3.2) | 2557 (148–4967) | 3144 (2095–4193) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 100 | D | 3 | 99.9 (99.3–100.0) | 0.1 (0.0–0.7) | 47 (38–106) | 162 (63–2588) | 0 (0/3 runs) | 0/3 | 0/3 | 0/3 |
| 150 | A | 2 | 136.6 (135.1–138.1) | 8.9 (7.9–10.0) | 4607 (2151–7062) | 7950 (5858–10042) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 150 | B | 2 | 142.9 (141.6–144.2) | 4.7 (3.8–5.6) | 4014 (3101–4927) | 3834 (3743–3924) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 150 | C | 2 | 137.7 (136.8–138.6) | 8.2 (7.6–8.8) | 2551 (195–4907) | 9283 (8440–10125) | 550 (1/2 runs) | 0/2 | 0/2 | 0/2 |
| 150 | D | 3 | 148.5 (147.5–149.9) | 1.0 (0.0–1.7) | 531 (90–591) | 163 (112–2282) | 0 (0/3 runs) | 0/3 | 0/3 | 0/3 |
| 200 | A | 2 | 146.7 (143.9–149.5) | 26.7 (25.3–28.1) | 8383 (7769–8997) | 6170 (3280–9060) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 200 | D | 3 | 195.0 (192.3–196.5) | 2.5 (1.8–3.9) | 176 (118–244) | 587 (394–4963) | 677 (1/3 runs) | 1/3 | 0/3 | 0/3 |
| 250 | A | 2 | 142.8 (135.3–150.2) | 42.9 (39.9–45.9) | 4773 (2615–6931) | 10260 (7814–12706) | 0 (0/2 runs) | 0/2 | 0/2 | 0/2 |
| 250 | D | 3 | 195.4 (189.6–215.8) | 21.8 (13.7–24.2) | 2819 (2776–2931) | 3032 (2423–3061) | 1017 (1/3 runs) | 1/3 | 1/3 | 0/3 |

Completed it/s = `metrics.iterations.count` divided by the sum of the phase lengths in `run.params`; an iteration is one HTTP request.

### CPU throttling of each container (`throttling-before-fix.txt`)

| Container | CPU periods | Throttled periods | Share | Time throttled (s) |
|---|---|---|---|---|
| pgbouncer | 107869 | 15027 | 13.9 % | 529.9 |
| redis-queue | 153324 | 21335 | 13.9 % | 2253.2 |
| traefik | 64516 | 7516 | 11.6 % | 777.6 |
| horizon | 33527 | 1544 | 4.6 % | 80.9 |
| redis-cache | 140008 | 3153 | 2.3 % | 158.5 |
| app | 40596 | 169 | 0.4 % | 3.5 |
| postgres | 22105 | 10 | 0.0 % | 0.3 |

## Reading

Compare rows of the same rate across configurations. Ranges are min–max over 2 or 3 runs and they overlap in places, so only
differences that clearly exceed the ranges are claimed.

1. The first, middle and last configurations differ as the legend shows. The middle ones raised the CPU and workers of `app`,
   then the CPU of `postgres` and `horizon`. At the rates where they were run, they moved the completed rate by little at
   most, and the p95 of most runs stayed in the range of seconds.
2. The throttling counters, read before the last change, show `redis-queue`, `pgbouncer` and `traefik` throttled in a large
   share of their CPU periods, and `app` and `postgres` almost never (table above). The last configuration raised exactly the
   limits of redis, traefik and pgbouncer, and it is the one where the completed rate at 200 and 250 it/s is clearly higher
   (the ranges do not overlap with the first configuration) and where the p95 at 100 it/s is low in all three runs. This is
   consistent with the throttled services being the bottleneck. The experiment did not isolate each of the three.
3. At 200 and 250 it/s, some runs of the last configuration show 5xx responses, a queue that did not drain, or invariant
   violations (columns of the table). The source of the 5xx has not been identified: TODO(measure) read the Traefik access
   log right after a run at 250 it/s. The invariant violations of run `20261219T164930Z` were checked while the queue had not
   drained yet, so they may be transient: TODO(measure) re-run `orders:verify-invariants` after the queue has drained, on the
   same data, before drawing a conclusion.
4. Hypothesis, not tested here: when the queue does not drain, the orders queue is limited by the number of Horizon order
   processes times the latency of the fake payment gateway (`HORIZON_ORDERS_MAX_PROCESSES`, `PAYMENT_FAKE_LATENCY_MIN_MS`,
   `PAYMENT_FAKE_LATENCY_MAX_MS`, `PAYMENT_FAKE_TIMEOUT_RATE`), independently of the HTTP side.

Caveats: one laptop, k6 on the same host, large run-to-run variation, 2 or 3 runs per row. The p95 column of the baseline
phase is a short window (`metrics.p95` describes the baseline phase only). Absolute values belong to this machine and are not
comparable with the official series or with another machine.

## Reproduce

```
make loadtest-up
CONTINUE_ON_FAIL=1 make k6-repeat TARGET=k6-spike RUNS=3 COOLDOWN=90 SEED_USERS=500 ARGS="RATE=200 SPIKE_FACTOR=1 MAX_VUS=400 USERS=400"
```

The per-container limits are variables of the local `.env.docker` (`APP_CPUS`, `PG_CPUS`, `HORIZON_CPUS`, `REDIS_CPUS`,
`TRAEFIK_CPUS`, `PGBOUNCER_CPUS`, `OCTANE_WORKERS`); run `make loadtest-up` after changing them.
