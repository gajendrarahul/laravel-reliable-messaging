# S16: worker memory over 1,000,000 deliveries, MySQL 8.4 (2026-12-26)

One worker, batches of 50, memory read every 10 seconds. S16 asks for less than 5% growth. The PostgreSQL run is in
[2026-12-24-s16-wsl2](../2026-12-24-s16-wsl2/README.md).

| Engine | Delivered | Memory at 10% | Highest after 10% | Memory at the end | Growth |
|---|---:|---:|---:|---:|---:|
| MySQL 8.4.13 | 1,000,000 | 75,352 KiB | 75,352 KiB | 38,748 KiB | -48.6% |

**The drop is not the worker freeing memory.** The laptop was short of memory and used swap during the run, and resident
memory leaves out swapped pages, so the fall is most likely swapping (swap per process was not recorded). Resident memory
alone could then hide growth. The virtual size is not affected by swap, and it is 335,124 KiB in all 2,249 samples: the
worker never mapped more memory. That, and resident memory never passing its first value, is why S16 counts as met.

- PHP 8.4.20 on `026622b`, native Linux, i5-4210U, 7.2 GB of memory, SATA SSD. The deliveries took 6 hours 23 minutes, with
  no gap in the samples. Other containers were running: do not read a throughput from it.
- `innodb_buffer_pool_size` was raised from 128 MB to 1 GB while the rows were being loaded, before the first delivery,
  because loading was very slow. `environment-mysql84.json` was written earlier and still says 128 MB.
- `MAX_SECONDS` was 43200 instead of the default 28800. The run did not need it.
- `hardware.disk` and `data_directory` in the environment file are wrong for this run: it was not WSL2, and the database
  kept its data on disk, in a throwaway container.
