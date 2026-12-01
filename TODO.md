# TODO

## Resolved: Memcached + LiteSpeed Object Cache staleness (2026-01-27 observation)
The stale frontend HTML was reproduced in `tests/` and traced to three plugin bugs; see "LiteSpeed Cache Note" in the README. All are covered by tests in all three object-cache modes (none, Redis, Memcached).

## Possible future work (from performance review, not yet needed)
- Process very large scopes (10k+ products) in resumable cron batches instead of one request. Today a single start/end run writes only changed products and switches to one full page-cache purge above 300 products, but it still runs in one PHP request.
- Show a "applying in background" notice instead of doing heavy work inside the settings-save request.
- Immediate Actions: show an error when nothing is ticked (it currently falls back to the saved categories), and redirect after POST.
