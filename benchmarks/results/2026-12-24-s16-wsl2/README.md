# S16: worker memory over 1,000,000 deliveries (2026-12-24)

One worker, batches of 50, resident memory read every 10 seconds. S16 asks for less than 5% growth.

| Engine | Delivered | Memory at 10% | Memory at the end | Growth |
|---|---:|---:|---:|---:|
| PostgreSQL 18.7 | 1,000,000 | 72,736 KiB | 72,736 KiB | 0% |
| MySQL 8.4.13 | 1,000,000 | 75,352 KiB | 38,748 KiB | none, see [the run of 2026-12-26](../2026-12-26-s16-linux-i5-4210u/README.md) |

All 1,319 PostgreSQL samples are the same. MySQL was run on another machine.

- PHP 8.6.0 on the git SHA in `environment-pgsql18.json`. `git_dirty` is true only because this directory was not committed yet.
- `data_directory` in that file is wrong for this run: the database kept its data on disk, in a throwaway container, not
  on tmpfs. The durability settings are the production defaults.
- The laptop was suspended five times, about 1 hour 50 minutes in all. These are the gaps in `pgsql18-memory-series.csv`.
  The worker was the same process throughout. Do not read a throughput from the elapsed time.
