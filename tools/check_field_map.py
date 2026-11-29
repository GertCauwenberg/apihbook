#!/usr/bin/env python3
"""Drift checker for the HBook guest-booking $_POST field map.

Verifies that ``tools/post-field-map.json`` still matches the ``$_POST``
accesses performed by the guest booking path of HBook:

* ``HbFrontEndAjaxActions::hb_create_resa()``
* ``HbUtils::get_posted_customer_info()``
* ``HbUtils::get_posted_additional_booking_info()``

The checker reports drift in both directions:

* an access found in the source but not covered by the map, and
* a map entry whose key no longer appears in the source (stale entry).

This tool *reads* the (proprietary, read-only) HBook source; it never
modifies it and no HBook code is embedded in this project.

Usage:
    python3 tools/check_field_map.py [--source PATH] [--map PATH]

``PATH`` may point at ``hbook.zip``, at the extracted ``hbook/`` directory,
or at the directory containing ``hbook/``.

Exit codes: 0 = map is current, 1 = drift detected, 2 = usage/IO error.

Note: ``isset``-guard annotations in the map are documentation only; they
are not verified automatically (that would require data-flow analysis).
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import zipfile
from pathlib import Path

DEFAULT_MAP = Path(__file__).resolve().parent / "post-field-map.json"
DEFAULT_SOURCE_CANDIDATES = (
    Path("hbook.zip"),
    Path("hbook"),
    Path(__file__).resolve().parent.parent / "hbook.zip",
    Path(__file__).resolve().parent.parent / "hbook",
)

# Strip PHP array-key literals such as $option['id'] before collecting
# string literals from an expression: the keys are not part of the key name.
_ARRAY_KEY_RE = re.compile(r"\$[A-Za-z_][A-Za-z0-9_]*\s*\[\s*'(?:[^'\\]|\\.)*'\s*\]")
_LITERAL_RE = re.compile(r"'((?:[^'\\]|\\.)*)'")


def load_member(source: Path, rel_path: str) -> str:
    """Return the text of one source file from a zip archive or directory."""
    candidates = [rel_path]
    if rel_path.startswith("hbook/"):
        candidates.append(rel_path[len("hbook/") :])

    if source.is_file() and source.suffix == ".zip":
        with zipfile.ZipFile(source) as zf:
            for name in zf.namelist():
                if name in candidates or name.rstrip("/") in candidates:
                    return zf.read(name).decode("utf-8", errors="replace")
        raise FileNotFoundError(f"{rel_path} not found in {source}")

    for candidate in candidates:
        path = source / candidate
        if path.is_file():
            return path.read_text(encoding="utf-8", errors="replace")
    raise FileNotFoundError(f"{rel_path} not found under {source}")


def _scan_past_string(text: str, i: int) -> int:
    """Given index of a quote char, return index just after the string literal."""
    quote = text[i]
    i += 1
    while i < len(text):
        if text[i] == "\\":
            i += 2
            continue
        if text[i] == quote:
            return i + 1
        i += 1
    return i


def extract_function(source: str, name: str) -> str:
    """Return the body of a PHP function, from ``function NAME(`` to its end."""
    match = re.search(rf"\bfunction\s+{re.escape(name)}\s*\(", source)
    if not match:
        raise ValueError(f"function {name}() not found in source")
    # Find the opening brace of the body (skip the parameter list).
    i = source.index("{", match.end())
    depth = 0
    start = i
    while i < len(source):
        char = source[i]
        if char in "'\"":
            i = _scan_past_string(source, i)
            continue
        if char == "/" and i + 1 < len(source) and source[i + 1] == "/":
            i = source.find("\n", i)
            if i == -1:
                break
            continue
        if char == "/" and i + 1 < len(source) and source[i + 1] == "*":
            i = source.find("*/", i)
            if i == -1:
                break
            i += 2
            continue
        if char == "{":
            depth += 1
        elif char == "}":
            depth -= 1
            if depth == 0:
                return source[start : i + 1]
        i += 1
    raise ValueError(f"unbalanced braces in function {name}()")


def find_post_expressions(body: str) -> list[str]:
    """Return every expression used as a ``$_POST[ ... ]`` subscript."""
    expressions: list[str] = []
    for match in re.finditer(r"\$_POST\s*\[", body):
        i = match.end()
        depth = 1
        start = i
        while i < len(body) and depth > 0:
            char = body[i]
            if char in "'\"":
                i = _scan_past_string(body, i)
                continue
            if char == "[":
                depth += 1
            elif char == "]":
                depth -= 1
                if depth == 0:
                    expressions.append(body[start:i].strip())
                    break
            i += 1
    return expressions


def _literal_fragments(expression: str) -> tuple[str, ...]:
    """Ordered string-literal fragments of an expression (array keys removed)."""
    cleaned = _ARRAY_KEY_RE.sub("", expression)
    return tuple(fragment.replace("\\'", "'") for fragment in _LITERAL_RE.findall(cleaned))


def expression_signatures(expression: str, body: str) -> set[tuple[str, ...]]:
    """Signatures for one ``$_POST`` subscript expression.

    A bare ``$variable`` resolves to every assignment of that variable in the
    same function body; each assignment contributes one signature. Literal
    fragments are joined into a signature tuple; runtime-computed gaps between
    fragments are wildcards and are not represented.
    """
    if re.fullmatch(r"\$[A-Za-z_][A-Za-z0-9_]*", expression):
        signatures: set[tuple[str, ...]] = set()
        assignment_re = re.compile(
            rf"(?<![=!<>$\w]){re.escape(expression)}\s*=(?!=)\s*([^;]+);", re.DOTALL
        )
        for assignment in assignment_re.finditer(body):
            fragments = _literal_fragments(assignment.group(1))
            if fragments:
                signatures.add(fragments)
        return signatures
    fragments = _literal_fragments(expression)
    return {fragments} if fragments else set()


def map_signature(pattern: str, kind: str) -> tuple[str, ...]:
    """Signature for a map entry: literal keys verbatim, ``{placeholder}`` gaps dropped."""
    if kind == "literal":
        return (pattern,)
    fragments = [part for part in re.split(r"\{[^{}]*\}", pattern) if part]
    return tuple(fragments)


def check(source: Path, map_path: Path) -> list[str]:
    """Compare source accesses against the map; return drift messages."""
    spec = json.loads(map_path.read_text(encoding="utf-8"))
    problems: list[str] = []

    version = spec.get("meta", {}).get("hbook_version")
    if version:
        try:
            main_plugin = load_member(source, "hbook/hbook.php")
        except FileNotFoundError as error:
            problems.append(f"cannot verify HBook version: {error}")
        else:
            if f"Version: {version}" not in main_plugin:
                problems.append(
                    f"version mismatch: map targets HBook {version} "
                    "but the source plugin header does not"
                )

    for function_name, function_spec in spec.get("functions", {}).items():
        rel_path = function_spec["file"]
        try:
            member = load_member(source, rel_path)
            body = extract_function(member, function_name)
        except (FileNotFoundError, ValueError) as error:
            problems.append(f"{function_name}(): {error}")
            continue

        source_signatures: set[tuple[str, ...]] = set()
        for expression in find_post_expressions(body):
            source_signatures |= expression_signatures(expression, body)

        map_signatures = {
            map_signature(field["key"], field["kind"])
            for field in function_spec.get("fields", [])
        }

        for signature in sorted(source_signatures - map_signatures):
            problems.append(
                f"{function_name}(): source access not in map: "
                f"{_render(signature)}"
            )
        for signature in sorted(map_signatures - source_signatures):
            problems.append(
                f"{function_name}(): stale map entry, not found in source: "
                f"{_render(signature)}"
            )

    return problems


def _render(signature: tuple[str, ...]) -> str:
    return "*".join(fragment if fragment else "?" for fragment in signature)


def resolve_source(argument: str | None) -> Path:
    if argument:
        path = Path(argument)
        if not path.exists():
            raise FileNotFoundError(f"source path does not exist: {path}")
        return path
    for candidate in DEFAULT_SOURCE_CANDIDATES:
        if candidate.exists():
            return candidate
    raise FileNotFoundError(
        "no source found; pass --source pointing at hbook.zip or the "
        "extracted hbook/ directory"
    )


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--source", help="hbook.zip or extracted hbook/ directory")
    parser.add_argument("--map", default=str(DEFAULT_MAP), help="field map JSON")
    args = parser.parse_args(argv)

    try:
        source = resolve_source(args.source)
        map_path = Path(args.map)
        if not map_path.is_file():
            raise FileNotFoundError(f"map file does not exist: {map_path}")
        problems = check(source, map_path)
    except (FileNotFoundError, json.JSONDecodeError) as error:
        print(f"error: {error}", file=sys.stderr)
        return 2

    if problems:
        print(f"field map drift detected ({len(problems)} issue(s)):")
        for problem in problems:
            print(f"  - {problem}")
        return 1

    print("field map is current: all $_POST accesses are covered, no stale entries")
    return 0


if __name__ == "__main__":
    sys.exit(main())
