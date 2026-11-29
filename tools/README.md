# tools

Utilities for maintaining the audit artifacts against the supplied
HBook source (read-only, copyrighted — these tools only *read* it).

## check_field_map.py

Drift checker for the guest-booking `$_POST` field map
(`post-field-map.json`, documented in
`../docs/phase-0/02-post-field-map.md`). It extracts every `$_POST[...]`
access from the three functions of the guest create path —
`hb_create_resa()`, `get_posted_customer_info()`,
`get_posted_additional_booking_info()` — and compares them with the map in
both directions:

- source access not covered by the map → drift;
- map entry no longer present in the source → stale entry;
- the HBook version header is checked against `meta.hbook_version`.

Literal keys match exactly; dynamic keys (e.g.
`hb-option-{id}-multi-accom-{n}`) match by literal fragments with `{...}`
placeholders as wildcards. Variable subscripts are resolved through their
assignments in the same function body. `isset`-guard annotations are
documentation only and are not machine-verified.

### Usage

```sh
python3 tools/check_field_map.py                     # auto-discovers ./hbook.zip or ./hbook/
python3 tools/check_field_map.py --source /path/to/hbook.zip
python3 tools/check_field_map.py --source /path/to/extracted-dir   # contains hbook/ or is hbook/
```

Exit codes: `0` map current, `1` drift, `2` usage/IO error.

### Tests

```sh
python3 -m unittest discover -s tools -v
```

17 unit/integration tests over synthetic PHP fixtures (function extraction,
bracket matching, signature derivation, both drift directions, version
mismatch, zip access). No HBook code is embedded in the tests.

### When to run

- After any HBook upgrade — run against the new source before
  regression-testing the integration.
- In CI alongside the differential harness.
