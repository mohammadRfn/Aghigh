#!/usr/bin/env python3
"""Prints the generated tables of README.md of this experiment.

Everything is read from the files in this directory (result files and throttling-before-fix.txt);
nothing is typed by hand.   Usage: python3 report.py
"""
import glob
import json
import os
import statistics as st

HERE = os.path.dirname(os.path.abspath(__file__))
GIB = 1024 ** 3
PHASES = ("warmup_seconds", "baseline_seconds", "spike_ramp_seconds", "spike_seconds", "spike_drop_seconds", "recovery_seconds")


def stats(values, nd=0):
    values = [v for v in values if v is not None]
    if not values:
        return "n/a"
    f = "{:." + str(nd) + "f}"
    return "{} ({}–{})".format(f.format(st.median(values)), f.format(min(values)), f.format(max(values)))


def md(header, rows):
    out = ["| " + " | ".join(header) + " |", "|" + "---|" * len(header)]
    out += ["| " + " | ".join(str(c) for c in r) + " |" for r in rows]
    return out


def load_runs():
    runs = []
    for path in sorted(glob.glob(os.path.join(HERE, "spike-default-*.json"))):
        with open(path, encoding="utf-8") as fh:
            d = json.load(fh)
        p, h, m = d["run"]["params"], d["host"], d["metrics"]
        lim = h.get("compose_limits") or {}

        def cpus(service):
            return (lim.get(service) or {}).get("cpus")

        cfg = (
            h["cpu"]["logical_cpus"],
            round(h["memory_total_bytes"] / GIB, 1),
            (h.get("versions") or {}).get("octane_workers"),
            cpus("app"), cpus("postgres"), cpus("horizon"),
            cpus("redis-queue"), cpus("traefik"), cpus("pgbouncer"),
        )
        it = m.get("iterations") or {}
        done, dropped = it.get("count"), it.get("dropped") or 0
        seconds = sum(p[k] for k in PHASES)
        inv = d.get("invariants") or {}
        verdict = inv.get("verdict") or {}
        runs.append({
            "id": d["run"]["id"],
            "cfg": cfg,
            "rate": p["peak_rate_per_second"],
            "done_per_s": done / seconds if done is not None else None,
            "dropped_pct": 100.0 * dropped / (done + dropped) if done is not None and (done + dropped) else None,
            "p95_base": m.get("p95"),
            "p95_peak": (m.get("derived") or {}).get("spike_peak_window_p95_ms"),
            "five_xx": (m.get("counters") or {}).get("lt_http_5xx"),
            "violations": (inv.get("orders") or {}).get("violation_count"),
            "no_drain": any("drain" in str(x) for x in (verdict.get("failures") or [])),
            "passed": verdict.get("passed"),
        })
    return runs


def throttling():
    rows, name, cur = [], None, {}
    with open(os.path.join(HERE, "throttling-before-fix.txt"), encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            if line.startswith("== "):
                if name:
                    rows.append((name, cur))
                name, cur = line[3:], {}
            else:
                key, value = line.split()
                cur[key] = int(value)
    if name:
        rows.append((name, cur))
    return rows


def main():
    runs = load_runs()
    letters = {}
    for r in runs:
        letters.setdefault(r["cfg"], chr(ord("A") + len(letters)))

    out = ["### Configurations (read from `host` of the result files)", ""]
    legend = [[letters[c], *c] for c in letters]
    out += md(["Config", "Logical CPUs", "Memory seen by WSL2 (GiB)", "Octane workers", "app CPU", "postgres CPU",
               "horizon CPU", "redis CPU", "traefik CPU", "pgbouncer CPU"], legend)
    out += ["", "`redis CPU` is the limit of `redis-queue` (`redis-cache` uses the same variable `REDIS_CPUS`).", ""]

    groups = {}
    for r in runs:
        groups.setdefault((r["rate"], r["cfg"]), []).append(r)
    ordered = sorted(groups.items(), key=lambda kv: (kv[0][0], kv[1][0]["id"]))

    out += ["### Results per rate and configuration", ""]
    rows = []
    for (rate, cfg), g in ordered:
        xx = [r["five_xx"] for r in g if r["five_xx"] is not None]
        xx_txt = "n/a" if not xx else "{} ({}/{} runs)".format(sum(xx), sum(1 for v in xx if v), len(g))
        rows.append([
            rate, letters[cfg], len(g),
            stats([r["done_per_s"] for r in g], 1),
            stats([r["dropped_pct"] for r in g], 1),
            stats([r["p95_base"] for r in g]),
            stats([r["p95_peak"] for r in g]),
            xx_txt,
            "{}/{}".format(sum(1 for r in g if r["no_drain"]), len(g)),
            "{}/{}".format(sum(1 for r in g if r["violations"]), len(g)),
            "{}/{}".format(sum(1 for r in g if r["passed"]), len(g)),
        ])
    out += md(["Rate (it/s)", "Config", "Runs", "Completed it/s, median (min–max)", "Dropped iterations %, median (min–max)",
               "p95 baseline phase (ms)", "p95 spike peak window (ms)", "5xx total",
               "Runs where the queue did not drain", "Runs with invariant violations", "Runs with verdict.passed"], rows)
    out += ["", "Completed it/s = `metrics.iterations.count` divided by the sum of the phase lengths in `run.params`; an iteration is one HTTP request.", ""]

    out += ["### CPU throttling of each container (`throttling-before-fix.txt`)", ""]
    trows = []
    for name, c in throttling():
        share = 100.0 * c["nr_throttled"] / c["nr_periods"]
        trows.append((share, [name, c["nr_periods"], c["nr_throttled"], "{:.1f} %".format(share), "{:.1f}".format(c["throttled_usec"] / 1e6)]))
    trows.sort(key=lambda x: -x[0])
    out += md(["Container", "CPU periods", "Throttled periods", "Share", "Time throttled (s)"], [t[1] for t in trows])
    print("\n".join(out))


if __name__ == "__main__":
    main()
