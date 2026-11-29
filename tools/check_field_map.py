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

Anything the parser cannot verify (unparseable subscripts, unresolved
variables, functions not found inside their class) is reported as a
problem as well: the checker fails loudly instead of passing silently.

This tool *reads* the (proprietary, read-only) HBook source; it never
modifies it and no HBook code is embedded in this project.

Usage:
    python3 tools/check_field_map.py [--source PATH] [--map PATH]

``PATH`` may point at ``hbook.zip``, at the extracted ``hbook/`` directory,
or at the directory containing ``hbook/``.

Exit codes: 0 = map is current, 1 = drift/unverifiable, 2 = usage/IO error.

Note: ``isset``-guard annotations in the map are documentation only; they
are not verified automatically (that would require data-flow analysis).
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import zipfile
from collections.abc import Iterator
from pathlib import Path

DEFAULT_MAP = Path(__file__).resolve().parent / "post-field-map.json"
DEFAULT_SOURCE_CANDIDATES = (
    Path("hbook.zip"),
    Path("hbook"),
    Path(__file__).resolve().parent.parent / "hbook.zip",
    Path(__file__).resolve().parent.parent / "hbook",
)

_LITERAL_RE = re.compile(r"'((?:[^'\\]|\\.)*)'|\"((?:[^\"\\]|\\.)*)\"")
_HEREDOC_OPEN_RE = re.compile(r"<<<[ \t]*(['\"]?)([A-Za-z_]\w*)\1")
_VALID_KINDS = {"literal", "dynamic"}


def _unescape(raw: str) -> str:
    """Unescape a PHP single- or double-quoted literal body (single pass)."""
    out: list[str] = []
    i = 0
    while i < len(raw):
        if raw[i] == "\\" and i + 1 < len(raw):
            out.append(raw[i + 1])
            i += 2
        else:
            out.append(raw[i])
            i += 1
    return "".join(out)


def _iter_noncode(text: str) -> Iterator[tuple[str, int, int]]:
    """Yield ``(kind, start, end)`` spans of strings, heredocs and comments.

    Kinds: ``string``, ``heredoc``, ``comment``. Scanning is quote- and
    escape-aware; heredoc/nowdoc blocks are recognized. Used to build a
    code-only view of PHP text before any structural analysis.
    """
    i = 0
    n = len(text)
    while i < n:
        char = text[i]
        if char in "'\"":
            j = _scan_string(text, i)
            yield ("string", i, j)
            i = j
        elif char == "#" or text.startswith("//", i):
            j = text.find("\n", i)
            j = n if j == -1 else j
            yield ("comment", i, j)
            i = j
        elif text.startswith("/*", i):
            j = text.find("*/", i + 2)
            j = n if j == -1 else j + 2
            yield ("comment", i, j)
            i = j
        elif text.startswith("<<<", i):
            match = _HEREDOC_OPEN_RE.match(text, i)
            if not match:
                i += 3
                continue
            body_start = text.find("\n", i)
            body_start = n if body_start == -1 else body_start + 1
            terminator = re.search(
                rf"(?m)^[ \t]*{re.escape(match.group(2))}\b", text[body_start:]
            )
            j = body_start + terminator.end() if terminator else n
            yield ("heredoc", i, j)
            i = j
        else:
            i += 1


def _scan_string(text: str, start: int) -> int:
    """Return the index just past the quoted string starting at ``start``."""
    quote = text[start]
    i = start + 1
    while i < len(text):
        if text[i] == "\\":
            i += 2
            continue
        if text[i] == quote:
            return i + 1
        i += 1
    return i


def mask_code(text: str) -> str:
    """Length-preserving copy of ``text`` with strings/comments blanked out.

    All structural analysis (function/bracket/assignment scanning) runs on
    this masked view so that ``$_POST`` mentions in comments or strings,
    braces inside literals, and semicolons inside literals cannot corrupt
    parsing.
    """
    parts: list[str] = []
    last = 0
    for _kind, start, end in _iter_noncode(text):
        parts.append(text[last:start])
        parts.append(" " * (end - start))
        last = end
    parts.append(text[last:])
    return "".join(parts)


def load_member(source: Path, rel_path: str) -> str:
    """Return the text of one source file from a zip archive or directory."""
    candidates = [rel_path]
    if rel_path.startswith("hbook/"):
        candidates.append(rel_path[len("hbook/") :])

    if zipfile.is_zipfile(source):
        with zipfile.ZipFile(source) as zf:
            for name in zf.namelist():
                normalized = name.replace("\\", "/")
                if normalized in candidates:
                    return zf.read(name).decode("utf-8", errors="replace")
        raise FileNotFoundError(f"{rel_path} not found in {source}")

    for candidate in candidates:
        path = source / candidate
        if path.is_file():
            return path.read_text(encoding="utf-8", errors="replace")
    raise FileNotFoundError(f"{rel_path} not found under {source}")


def _match_bracket(masked: str, open_index: int) -> int:
    """Index of the bracket matching ``masked[open_index]`` (code-only text)."""
    pairs = {"(": ")", "[": "]", "{": "}"}
    closer = pairs[masked[open_index]]
    depth = 0
    for i in range(open_index, len(masked)):
        if masked[i] == masked[open_index]:
            depth += 1
        elif masked[i] == closer:
            depth -= 1
            if depth == 0:
                return i
    raise ValueError(f"unbalanced '{masked[open_index]}' in source")


def extract_function(source: str, name: str, class_name: str | None = None) -> str:
    """Return the body of PHP function ``name`` (optionally inside a class).

    The body spans from the opening brace after the parameter list to its
    matching close. Structure is located on the code-only view, so braces in
    default parameter values, strings or comments cannot derail parsing.
    """
    masked = mask_code(source)
    lo, hi = 0, len(masked)

    if class_name is not None:
        class_match = re.search(rf"\bclass\s+{re.escape(class_name)}\b", masked)
        if not class_match:
            raise ValueError(f"class {class_name} not found in source")
        class_open = masked.find("{", class_match.end())
        if class_open == -1:
            raise ValueError(f"class {class_name} has no body")
        hi = _match_bracket(masked, class_open)
        lo = class_open

    function_match = re.search(
        rf"\bfunction\s+&?\s*{re.escape(name)}\s*\(", masked[lo:hi]
    )
    if not function_match:
        scope = f" in class {class_name}" if class_name else ""
        raise ValueError(f"function {name}() not found{scope} in source")

    paren_open = lo + function_match.end() - 1
    paren_close = _match_bracket(masked, paren_open)
    body_open = masked.find("{", paren_close + 1)
    if body_open == -1 or body_open > hi:
        raise ValueError(f"function {name}() has no body")
    body_close = _match_bracket(masked, body_open)
    return source[body_open : body_close + 1]


def find_post_expressions(body: str) -> list[str]:
    """Return every expression used as a ``$_POST[ ... ]`` subscript.

    Raises ``ValueError`` on a subscript whose brackets cannot be matched:
    unverifiable input must fail loudly, never silently pass.
    """
    masked = mask_code(body)
    expressions: list[str] = []
    for match in re.finditer(r"\$_POST\s*\[", masked):
        depth = 1
        start = match.end()
        i = start
        closed = False
        while i < len(masked) and depth > 0:
            char = masked[i]
            if char == "[":
                depth += 1
            elif char == "]":
                depth -= 1
                if depth == 0:
                    expressions.append(body[start:i].strip())
                    closed = True
                    break
            i += 1
        if not closed:
            raise ValueError(
                f"unbalanced $_POST subscript near: {body[match.start() : match.start() + 40]!r}"
            )
    return expressions


def _literal_fragments(text: str) -> tuple[str, ...]:
    """Ordered string-literal fragments of an expression.

    Array-key literals (``$var['key']``) are not part of a subscript key and
    are dropped. Empty literal fragments are dropped for symmetry with
    ``map_signature``.
    """
    fragments: list[str] = []
    for match in _LITERAL_RE.finditer(text):
        start, end = match.span()
        before = text[:start].rstrip()
        after = text[end:].lstrip()
        if before.endswith("[") and after.startswith("]"):
            continue  # array key, not part of the key name
        fragments.append(_unescape(match.group(1) or match.group(2) or ""))
    return tuple(fragment for fragment in fragments if fragment)


def _statement_end(masked: str, start: int) -> int:
    """Index of the ``;`` terminating the statement starting at ``start``.

    Bracket-aware so semicolons and closing brackets inside ``array(...)``
    or nested subscripts cannot truncate the capture (strings are already
    masked away).
    """
    depth = 0
    for i in range(start, len(masked)):
        char = masked[i]
        if char in "([{":
            depth += 1
        elif char in ")]}":
            if depth > 0:
                depth -= 1
        elif char == ";" and depth == 0:
            return i
    return len(masked)


def _resolve_variable(variable: str, body: str) -> set[tuple[str, ...]]:
    """Signatures for a bare ``$variable`` subscript via its assignments.

    Every assignment in the same function body contributes one signature
    (e.g. one per markup-id construction branch). Assignments inside
    comments/strings and comparison/array-key uses are excluded by scanning
    the code-only view.
    """
    masked = mask_code(body)
    signatures: set[tuple[str, ...]] = set()
    assignment_re = re.compile(rf"{re.escape(variable)}(?!\w)\s*=(?!=|>)")
    for match in assignment_re.finditer(masked):
        rhs_end = _statement_end(masked, match.end())
        fragments = _literal_fragments(body[match.end() : rhs_end])
        if fragments:
            signatures.add(fragments)
    if not signatures:
        raise ValueError(
            f"cannot resolve subscript variable {variable} to literal key fragments"
        )
    return signatures


def expression_signatures(expression: str, body: str) -> set[tuple[str, ...]]:
    """Signatures for one ``$_POST`` subscript expression.

    A bare ``$variable`` resolves through its assignments in ``body``; other
    expressions contribute their literal fragments with runtime-computed
    gaps as wildcards. Raises ``ValueError`` when an expression yields no
    fragments: unverifiable input is drift, not a pass.
    """
    expression = expression.strip()
    if re.fullmatch(r"\$[A-Za-z_]\w*", expression):
        return _resolve_variable(expression, body)
    fragments = _literal_fragments(expression)
    if not fragments:
        raise ValueError(f"cannot parse $_POST subscript: {expression!r}")
    return {fragments}


def map_signature(pattern: str, kind: str) -> tuple[str, ...]:
    """Signature for a map entry: literal keys verbatim, ``{placeholder}`` gaps dropped."""
    if kind not in _VALID_KINDS:
        raise ValueError(f"invalid map entry kind: {kind!r} (expected literal|dynamic)")
    if kind == "literal":
        return (pattern,)
    fragments = [part for part in re.split(r"\{[^{}]*\}", pattern) if part]
    return tuple(fragments)


def _check_version(source: Path, version: str) -> list[str]:
    """Verify the plugin header version with exact matching (2.2.1 ≠ 2.2.10)."""
    try:
        main_plugin = load_member(source, "hbook/hbook.php")
    except FileNotFoundError as error:
        return [f"cannot verify HBook version: {error}"]
    pattern = rf"(?m)^\s*\*?\s*Version:\s*{re.escape(version)}\s*$"
    if not re.search(pattern, main_plugin):
        return [
            f"version mismatch: map targets HBook {version} "
            "but the source plugin header does not"
        ]
    return []


def _validate_map(spec: object) -> dict:
    """Validate the map schema; raise ``ValueError`` on malformed entries."""
    if not isinstance(spec, dict):
        raise ValueError("map: top level must be a JSON object")
    for function_name, function_spec in spec.get("functions", {}).items():
        if not isinstance(function_spec, dict) or "file" not in function_spec:
            raise ValueError(
                f"map: functions.{function_name} must be an object with 'file'"
            )
        for index, field in enumerate(function_spec.get("fields", [])):
            context = f"map: functions.{function_name}.fields[{index}]"
            if not isinstance(field, dict) or "key" not in field or "kind" not in field:
                raise ValueError(f"{context} must be an object with 'key' and 'kind'")
            if field["kind"] not in _VALID_KINDS:
                raise ValueError(
                    f"{context} has invalid kind {field['kind']!r} "
                    "(expected literal|dynamic)"
                )
    return spec


def check(source: Path, map_path: Path) -> list[str]:
    """Compare source accesses against the map; return problems (drift)."""
    spec = _validate_map(json.loads(map_path.read_text(encoding="utf-8")))
    problems: list[str] = []

    version = spec.get("meta", {}).get("hbook_version")
    if version:
        problems.extend(_check_version(source, str(version)))

    for function_name, function_spec in spec["functions"].items():
        rel_path = function_spec["file"]
        class_name = function_spec.get("class")
        try:
            member = load_member(source, rel_path)
            body = extract_function(member, function_name, class_name)
        except (FileNotFoundError, ValueError) as error:
            problems.append(f"{function_name}(): {error}")
            continue

        source_signatures: set[tuple[str, ...]] = set()
        try:
            for expression in find_post_expressions(body):
                source_signatures |= expression_signatures(expression, body)
        except ValueError as error:
            problems.append(f"{function_name}(): {error}")
            continue

        map_signatures = {
            map_signature(field["key"], field["kind"])
            for field in function_spec["fields"]
        }

        for signature in sorted(source_signatures - map_signatures):
            problems.append(
                f"{function_name}(): source access not in map: {_render(signature)}"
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
    """Resolve the source path from the CLI argument or well-known defaults."""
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
    """CLI entry point; returns the process exit code."""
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
    except (OSError, ValueError, zipfile.BadZipFile) as error:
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
