#!/usr/bin/env python3
"""Keep swagger.json in sync with swagger.yaml.

swagger.yaml is the human-edited source of truth; the plugin serves the
converted JSON at GET /hbook-ai/v1/openapi.json (no YAML parser in PHP).
Run this after editing swagger.yaml:

    python3 tools/check_swagger_sync.py --write   # regenerate swagger.json
    python3 tools/check_swagger_sync.py           # verify (CI / pre-commit)

Exits 1 when the files drift.
"""

import argparse
import json
import sys
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parent.parent
YAML_PATH = ROOT / "api-for-hbook" / "swagger.yaml"
JSON_PATH = ROOT / "api-for-hbook" / "swagger.json"


def canonical_json(doc: object) -> str:
    return json.dumps(doc, indent=2, ensure_ascii=False) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--write", action="store_true", help="regenerate swagger.json from swagger.yaml"
    )
    args = parser.parse_args()

    with YAML_PATH.open(encoding="utf-8") as handle:
        doc = yaml.safe_load(handle)
    rendered = canonical_json(doc)

    if args.write:
        JSON_PATH.write_text(rendered, encoding="utf-8")
        print(f"wrote {JSON_PATH.relative_to(ROOT)}")
        return 0

    if not JSON_PATH.exists():
        print("swagger.json is missing; run with --write", file=sys.stderr)
        return 1
    if JSON_PATH.read_text(encoding="utf-8") != rendered:
        print(
            "swagger.json is out of date with swagger.yaml; "
            "run tools/check_swagger_sync.py --write",
            file=sys.stderr,
        )
        return 1
    print("swagger.json is in sync with swagger.yaml")
    return 0


if __name__ == "__main__":
    sys.exit(main())
